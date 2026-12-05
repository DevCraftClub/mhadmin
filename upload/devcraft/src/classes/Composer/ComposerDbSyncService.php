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

	/** Секунды: не повторять полный sync, если оба маркера не пишутся. */
	private const int SYNC_FAIL_THROTTLE_SEC = 300;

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

		$this->syncFromRuntimeSnapshot();

		return true;
	}

	/**
	 * Выполняет полный ручной sync из composer.json, manifest и composer.lock.
	 */
	public function syncFromRuntimeSnapshot(): void {
		$required     = $this->manifestReader->requiredPackages();
		$installed    = $this->stateReader->installedPackages();
		$composerDeps = $this->readComposerJsonDependencies();
		$allNames     = array_unique(array_merge(array_keys($composerDeps), array_keys($required)));
		sort($allNames);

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

			$plugin     = (string) ($rule['plugin'] ?? 'Admin');
			$appCode    = (string) ($rule['appCode'] ?? 'devcraft');
			$isRequired = (bool) ($rule['isHardRequired'] ?? false);

			$snapshot[] = [
				'name'      => $name,
				'version'   => $version,
				'installed' => $isInstalled,
				'required'  => $isRequired,
				'plugin'    => $plugin,
				'appCode'   => $appCode,
			];
		}

		/** @var ComposerDataRepository $repository */
		$repository = Application::instance()->database()->repository(ComposerData::class);
		$repository->replaceFromSnapshot($snapshot);
		$this->writeMtimeMarker($this->stateReader->lockMtime());
	}

	/**
	 * @return list<string>
	 */
	private function mtimeMarkerPaths(): array {
		$primary = rtrim(Paths::cache(), '/\\') . '/' . self::MTIME_MARKER;
		$fallback = rtrim(sys_get_temp_dir(), '/\\') . '/dc_' . md5(Paths::cache()) . '_' . self::MTIME_MARKER;

		return [$primary, $fallback];
	}

	private function syncFailThrottlePath(): string {
		return rtrim(sys_get_temp_dir(), '/\\') . '/dc_' . md5(Paths::cache()) . '_composer_sync_fail.txt';
	}

	private function readKnownLockMtime(): int {
		foreach($this->mtimeMarkerPaths() as $path) {
			if(!is_file($path)) {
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

		if(!is_file($path)) {
			return false;
		}

		$until = (int) trim((string) @file_get_contents($path));

		return $until > time();
	}

	private function writeMtimeMarker(int $mtime): void {
		$writtenAny = false;

		foreach($this->mtimeMarkerPaths() as $i => $path) {
			$dir = dirname($path);

			if($i === 0 && !is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
				LogGenerator::for('Composer')->log(
					__('Не удалось создать каталог кэша для маркера composer.lock'),
					'warn',
				);

				continue;
			}

			if(@file_put_contents($path, (string) $mtime) !== false) {
				$writtenAny = true;
			}
		}

		if($writtenAny) {
			@unlink($this->syncFailThrottlePath());

			return;
		}

		$until = time() + self::SYNC_FAIL_THROTTLE_SEC;
		@file_put_contents($this->syncFailThrottlePath(), (string) $until);
		LogGenerator::for('Composer')->log(
			__('Не удалось записать маркер mtime composer.lock — повторный sync отложен на {sec} с', [
				'{sec}' => (string) self::SYNC_FAIL_THROTTLE_SEC,
			]),
			'warn',
		);
	}

	/**
	 * Обновляет БД после успешного Composer-действия с повторным чтением lock.
	 */
	public function applySuccessfulAction(string $actionType, string $packageName, ?string $targetVersion = NULL): void {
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
