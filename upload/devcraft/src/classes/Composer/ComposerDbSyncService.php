<?php

declare(strict_types=1);

namespace DevCraft\Core\Composer;

use DevCraft\Core\Application;
use DevCraft\Core\Composer\Models\ComposerData;
use DevCraft\Core\Composer\Repositories\ComposerDataRepository;
use DevCraft\Core\Config\Paths;
use DevCraft\Core\Logging\LogGenerator;

/**
 * Синхронизирует данные Composer между runtime-снимком (json/lock/manifest) и БД.
 *
 * @see ComposerStateReader Статус установки из composer.lock.
 * @see ManifestPackageReader Обязательные пакеты модулей.
 *
 * @example
 *     (new ComposerDbSyncService())->syncFromRuntimeSnapshot();
 *     (new ComposerDbSyncService())->applySuccessfulAction('install', 'vendor/package');
 */
final class ComposerDbSyncService {

	private const string MTIME_MARKER = 'composer_lock_mtime.txt';

	private const string MTIME_MARKER_FALLBACK = 'composer_lock_mtime.fallback.txt';

	private const string SYNC_LOCK_FILE = 'composer_sync.lock';

	private const string SYNC_FAIL_THROTTLE = 'composer_sync_fail.txt';

	/** Секунды: не повторять полный sync, если оба маркера не пишутся. */
	private const int SYNC_FAIL_THROTTLE_SEC = 300;

	/** @var resource|null Текущий lock этого экземпляра (чтобы не брать flock дважды). */
	private $heldSyncLock = null;

	public function __construct(
		private readonly ComposerStateReader   $stateReader = new ComposerStateReader(),
		private readonly ManifestPackageReader $manifestReader = new ManifestPackageReader(),
	) {}

	/**
	 * Sync при смене mtime `composer.lock` или отсутствии маркера.
	 *
	 * @return bool true, если снимок перезаписан
	 */
	public function syncIfLockChanged(): bool {
		$lockMtime = $this->stateReader->lockMtime();
		$known     = $this->readKnownLockMtime();

		if($known === $lockMtime && $known >= 0) {
			return false;
		}

		if($this->isSyncThrottled()) {
			return false;
		}

		$lockHandle = $this->acquireSyncLock(true);

		if($lockHandle === null) {
			return false;
		}

		$this->heldSyncLock = $lockHandle;

		try {
			$known = $this->readKnownLockMtime();

			if($known === $lockMtime && $known >= 0) {
				return false;
			}

			$this->syncFromRuntimeSnapshotUnlocked();

			return true;
		} finally {
			$this->heldSyncLock = null;
			$this->releaseSyncLock($lockHandle);
		}
	}

	/**
	 * Полный sync (блокирующий flock). Безопасно из Table / Sync / Action.
	 */
	public function syncFromRuntimeSnapshot(): void {
		$owned = false;

		if($this->heldSyncLock === null) {
			$lockHandle = $this->acquireSyncLock(false);

			if($lockHandle === null) {
				LogGenerator::for('Composer')->log(
					__('Не удалось взять блокировку Composer sync'),
					'warn',
				);

				return;
			}

			$this->heldSyncLock = $lockHandle;
			$owned              = true;
		}

		try {
			$this->syncFromRuntimeSnapshotUnlocked();
		} finally {
			if($owned && $this->heldSyncLock !== null) {
				$handle             = $this->heldSyncLock;
				$this->heldSyncLock = null;
				$this->releaseSyncLock($handle);
			}
		}
	}

	/**
	 * Тело полного sync без взятия flock (вызывающий уже держит lock).
	 */
	private function syncFromRuntimeSnapshotUnlocked(): void {
		$required     = $this->manifestReader->requiredPackages();
		$installed    = $this->stateReader->installedPackages();
		$composerDeps = $this->readComposerJsonDependencies();
		$allNames     = array_unique(array_merge(array_keys($composerDeps), array_keys($required)));
		sort($allNames);

		/** @var ComposerDataRepository $repository */
		$repository = Application::instance()->database()->repository(ComposerData::class);

		/** @var array<string, ComposerData> $existingByPackage */
		$existingByPackage = [];

		foreach($repository->select()->fetchAll() as $entity) {
			if($entity instanceof ComposerData && $entity->package !== '') {
				$existingByPackage[$entity->package] = $entity;
			}
		}

		$snapshot = [];

		foreach($allNames as $name) {
			$lockEntry   = $installed[$name] ?? NULL;
			$isInstalled = $lockEntry !== NULL && (bool) ($lockEntry['isInstalled'] ?? false);
			$rule        = $required[$name] ?? NULL;

			if($isInstalled) {
				$version = (string) ($lockEntry['installedVersion'] ?? '');
			} elseif(isset($composerDeps[$name])) {
				$version = $composerDeps[$name];
			} else {
				$version = (string) ($rule['minVersion'] ?? '');
			}

			if(is_array($rule)) {
				$plugin     = (string) ($rule['plugin'] ?? 'Admin');
				$appCode    = (string) ($rule['appCode'] ?? 'devcraft');
				$isRequired = (bool) ($rule['isHardRequired'] ?? false);
			} else {
				$existing   = $existingByPackage[$name] ?? null;
				$plugin     = $existing?->plugin ?? 'Admin';
				$appCode    = $existing?->appCode ?? 'devcraft';
				$isRequired = $existing?->required ?? false;
			}

			$snapshot[] = [
				'name'      => $name,
				'version'   => $version,
				'installed' => $isInstalled,
				'required'  => $isRequired,
				'plugin'    => $plugin,
				'appCode'   => $appCode,
			];
		}

		$repository->replaceFromSnapshot($snapshot);
		$this->writeMtimeMarker($this->stateReader->lockMtime());
	}

	/**
	 * @return list<string>
	 */
	private function mtimeMarkerPaths(): array {
		$base = rtrim(Paths::cache(), '/\\');

		return [
			$base . '/' . self::MTIME_MARKER,
			$base . '/' . self::MTIME_MARKER_FALLBACK,
		];
	}

	private function syncFailThrottlePath(): string {
		return rtrim(Paths::cache(), '/\\') . '/' . self::SYNC_FAIL_THROTTLE;
	}

	private function syncLockPath(): string {
		return rtrim(Paths::cache(), '/\\') . '/' . self::SYNC_LOCK_FILE;
	}

	/**
	 * @param   bool  $nonBlocking  true — LOCK_NB (mtime-path); false — ждать LOCK_EX
	 *
	 * @return resource|null
	 */
	private function acquireSyncLock(bool $nonBlocking = false) {
		$dir = Paths::cache();

		if(!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
			return null;
		}

		$path = $this->syncLockPath();

		if(is_link($path)) {
			LogGenerator::for('Composer')->log(
				__('Файл блокировки Composer sync — символическая ссылка, отказ'),
				'warn',
			);

			return null;
		}

		$handle = @fopen($path, 'c+');

		if($handle === false) {
			return null;
		}

		$flags = $nonBlocking? LOCK_EX | LOCK_NB : LOCK_EX;

		if(!flock($handle, $flags)) {
			fclose($handle);

			return null;
		}

		return $handle;
	}

	/**
	 * @param   resource  $handle
	 */
	private function releaseSyncLock($handle): void {
		flock($handle, LOCK_UN);
		fclose($handle);
	}

	private function readKnownLockMtime(): int {
		foreach($this->mtimeMarkerPaths() as $path) {
			if(is_link($path) || !is_file($path)) {
				continue;
			}

			$raw = @file_get_contents($path);

			if($raw === false) {
				continue;
			}

			return (int) trim($raw);
		}

		return -1;
	}

	private function isSyncThrottled(): bool {
		$path = $this->syncFailThrottlePath();

		if(is_link($path) || !is_file($path)) {
			return false;
		}

		$until = (int) trim((string) @file_get_contents($path));

		return $until > time();
	}

	private function writeMtimeMarker(int $mtime): void {
		$dir = Paths::cache();

		if(!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
			LogGenerator::for('Composer')->log(
				__('Не удалось создать каталог кэша для маркера composer.lock'),
				'warn',
			);
			$this->armSyncThrottle();

			return;
		}

		$writtenAny = false;

		foreach($this->mtimeMarkerPaths() as $path) {
			if(is_link($path)) {
				LogGenerator::for('Composer')->log(
					__('Маркер mtime Composer — символическая ссылка, пропуск: {path}', [
						'{path}' => $path,
					]),
					'warn',
				);

				continue;
			}

			if($this->writeAtomicFile($path, (string) $mtime)) {
				$writtenAny = true;
			}
		}

		if($writtenAny) {
			$throttle = $this->syncFailThrottlePath();

			if(!is_link($throttle)) {
				@unlink($throttle);
			}

			return;
		}

		$this->armSyncThrottle();
	}

	private function armSyncThrottle(): void {
		$until = time() + self::SYNC_FAIL_THROTTLE_SEC;
		$path  = $this->syncFailThrottlePath();

		if(!is_link($path)) {
			$this->writeAtomicFile($path, (string) $until);
		}

		LogGenerator::for('Composer')->log(
			__('Не удалось записать маркер mtime composer.lock — повторный sync отложен на {sec} с', [
				'{sec}' => (string) self::SYNC_FAIL_THROTTLE_SEC,
			]),
			'warn',
		);
	}

	private function writeAtomicFile(string $path, string $contents): bool {
		$dir = dirname($path);

		if(!is_dir($dir) || is_link($path)) {
			return false;
		}

		$tmp = @tempnam($dir, 'dc_');

		if($tmp === false) {
			return !is_link($path) && @file_put_contents($path, $contents) !== false;
		}

		if(@file_put_contents($tmp, $contents) === false) {
			@unlink($tmp);

			return false;
		}

		if(!@rename($tmp, $path)) {
			@unlink($tmp);

			return !is_link($path) && @file_put_contents($path, $contents) !== false;
		}

		return true;
	}

	/**
	 * Обновляет БД после успешного Composer-действия с повторным чтением lock.
	 */
	public function applySuccessfulAction(string $actionType, string $packageName, ?string $targetVersion = NULL): void {
		$owned = false;

		if($this->heldSyncLock === null) {
			$lockHandle = $this->acquireSyncLock(false);

			if($lockHandle === null) {
				LogGenerator::for('Composer')->log(
					__('Не удалось взять блокировку Composer sync для точечного обновления'),
					'warn',
				);

				return;
			}

			$this->heldSyncLock = $lockHandle;
			$owned              = true;
		}

		try {
			/** @var ComposerDataRepository $repository */
			$repository = Application::instance()->database()->repository(ComposerData::class);
			$existing   = $repository->findByPackage($packageName);

			$required    = $existing?->required ?? false;
			$appCode     = $existing?->appCode ?? 'devcraft';
			$plugin      = $existing?->plugin ?? 'Admin';
			$installed   = $this->stateReader->installedPackages();
			$lockEntry   = $installed[$packageName] ?? NULL;
			$isInstalled = $lockEntry !== NULL && (bool) ($lockEntry['isInstalled'] ?? false);

			if($isInstalled) {
				$version = (string) ($lockEntry['installedVersion'] ?? ($existing?->version ?? ''));
			} elseif($existing !== NULL) {
				$version = $existing->version;
			} else {
				$version = $targetVersion ?? '';
			}

			if(!$isInstalled) {
				$version = $actionType === 'remove'? '' : $version;
			}

			$repository->upsertByPackage([
				'name'      => $packageName,
				'version'   => $version,
				'installed' => $isInstalled,
				'required'  => $required,
				'appCode'   => $appCode,
				'plugin'    => $plugin,
			]);
		} finally {
			if($owned && $this->heldSyncLock !== null) {
				$handle             = $this->heldSyncLock;
				$this->heldSyncLock = null;
				$this->releaseSyncLock($handle);
			}
		}
	}

	/**
	 * @return array<string, string>
	 */
	private function readComposerJsonDependencies(): array {
		$composerJsonPath = ROOT_DIR . '/devcraft/composer.json';
		if(!is_file($composerJsonPath)) {
			return [];
		}

		$raw = file_get_contents($composerJsonPath);
		if($raw === false || $raw === '') {
			return [];
		}

		$decoded = json_decode($raw, true);
		if(!is_array($decoded)) {
			return [];
		}

		$require = $decoded['require'] ?? [];
		if(!is_array($require)) {
			return [];
		}

		$deps = [];
		foreach($require as $name => $version) {
			$package = (string) $name;
			if(
				$package === ''
				|| $package === 'php'
				|| $package === 'hhvm'
				|| str_starts_with($package, 'ext-')
			) {
				continue;
			}

			$deps[$package] = (string) $version;
		}

		ksort($deps);

		return $deps;
	}

}
