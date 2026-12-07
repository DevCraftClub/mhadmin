<?php
//===============================================================
// Файл: SchemaSyncService.php                                  =
// Путь: devcraft/src/classes/Database/SchemaSyncService.php    =
// Последнее изменение: 2026-10-28 12:00:00                     =
// ==============================================================
// Автор: Maxim Harder <dev@devcraft.club> © 2024 - 2026        =
// Сайт: https://devcraft.club                                  =
// Телеграм: http://t.me/MaHarder                               =
// ==============================================================
// Менять на свой страх и риск!                                 =
// Код распространяется по лицензии MIT                         =
//===============================================================

declare(strict_types=1);

namespace DevCraft\Core\Database;

use Cycle\Annotated;
use Cycle\Migrations;
use Cycle\Migrations\Capsule;
use Cycle\Migrations\Config\MigrationConfig;
use Cycle\Migrations\State;
use Cycle\ORM\SchemaInterface;
use Cycle\Schema\Compiler;
use Cycle\Schema\Generator;
use Cycle\Schema\Generator\SyncTables;
use Cycle\Schema\Registry as SchemaRegistry;
use DevCraft\Core\Config\DevCraftConfig;
use DevCraft\Core\Config\Paths;
use DevCraft\Core\Module\ModulePsr4Registrar;
use DevCraft\Core\Module\Registry;
use DevCraft\Core\Logging\LogGenerator;
use Spiral\Tokenizer\ClassLocator;
use Symfony\Component\Finder\Finder;
use Cycle\Annotated\Locator\TokenizerEmbeddingLocator;
use Cycle\Annotated\Locator\TokenizerEntityLocator;

/**
 * Готовит схему Cycle ORM: ожидающие файлы, затем debug → SyncTables иначе файлы+накат.
 *
 * @package    DevCraft
 * @since      200.4.1
 * @subpackage Core.Database
 */
final class SchemaSyncService {

	/** @var list<string> Файлы миграций, созданные последней компиляцией схемы. */
	private array $lastWritten = [];

	/** @var array<string, bool> Наличие таблиц в рамках одного HTTP-запроса. */
	private static array $tableExistsMemo = [];

	/** Migrator на запрос: без повторного Cycle configure(). */
	private static ?Migrations\Migrator $migratorMemo = null;

	/** `configure()` уже вызывали в этом HTTP-запросе (Cycle final — без subclass). */
	private static bool $migratorConfigured = false;

	/**
	 * @since 200.4.1
	 *
	 * @param   Registry         $registry  Реестр модулей для путей Models.
	 * @param   DatabaseGateway  $gateway   Шлюз: менеджер БД и SQL без ORM.
	 */
	public function __construct(
		private readonly Registry        $registry,
		private readonly DatabaseGateway $gateway,
	) {}

	/**
	 * Сбрасывает запас копии схемы и заново приводит таблицы к моделям.
	 *
	 * @since 200.4.2
	 *
	 * @return array{present: int, missing: list<string>} Сколько таблиц на месте и какие ещё отсутствуют.
	 */
	public function forceEnsure(): array {
		$this->dropCachedSchema();

		$schema  = $this->ensureSchemaReady();
		$missing = $this->missingSchemaTables($schema);
		$present = count($schema) - count($missing);

		if ($missing !== []) {
			LogGenerator::for('SchemaSyncService')->log([
				'error'   => __('Не созданы таблицы: {list}', ['{list}' => implode(', ', $missing)]),
				'schema'  => $schema,
				'missing' => $missing,
				'present' => $present,
			]);
		} else {
			LogGenerator::for('SchemaSyncService')->log(
				[
					'info'   => __('Таблицы на месте: {count}', ['{count}' => $present]),
					'schema' => $schema,
				],
				'debug',
			);
		}

		return [
			'present' => $present,
			'missing' => $missing,
		];
	}

	/**
	 * Создаёт файлы миграций по отличиям моделей от базы (как `makemigrations`), ничего не накатывая.
	 *
	 * @since 200.4.2
	 *
	 * @return list<string> Пути созданных файлов.
	 *
	 * @throws \RuntimeException Если есть ожидающие миграции: сравнение с базой дало бы их копии.
	 */
	public function generateMigrations(): array {
		Paths::register();

		$lock = $this->acquireLock();

		try {
			$this->gateway->databaseManager();
			ModulePsr4Registrar::registerAll();

			$path_resolver = new EntityPathResolver($this->registry);

			foreach ($this->migrator($path_resolver)->getMigrations() as $migration) {
				if ($migration->getState()->getStatus() === State::STATUS_PENDING) {
					LogGenerator::for('SchemaSyncService')->log([
						'error'         => __('Сначала накатите ожидающие миграции'),
						'path_resolver' => $path_resolver,
						'migration'     => $migration,
					]);
					throw new \RuntimeException(__('Сначала накатите ожидающие миграции'));
				}
			}

			$written = (new SchemaMigrationService($this, $this->gateway, $path_resolver))->capture()['written'];
			$this->dropCachedSchema();

			return $written;
		} finally {
			$this->releaseLock($lock);
		}
	}

	/**
	 * Накатывает все ожидающие миграции (уже существующие таблицы помечаются выполненными).
	 *
	 * @since 200.4.2
	 *
	 * @return int Сколько миграций стало выполненными.
	 */
	public function applyPending(): int {
		Paths::register();

		$lock = $this->acquireLock();

		try {
			$migrator = $this->migrator();
			$before   = $this->pendingCount($migrator);
			$this->runPending($migrator);
			$this->dropCachedSchema();

			return $before - $this->pendingCount($migrator);
		} finally {
			$this->releaseLock($lock);
		}
	}

	/**
	 * Помечает миграцию выполненной без запуска SQL.
	 *
	 * @since 200.4.2
	 *
	 * @param   State  $state  Состояние миграции из Migrator.
	 */
	public function markExecuted(State $state): void {
		$this->markMigrationAsExecuted(PREFIX . '_devcraft_migrations', $state);
		$this->dropCachedSchema();
		LogGenerator::for('SchemaSyncService')->log(__('Статус миграции: {state}', ['{state}' => $state]), 'debug');
	}

	/**
	 * Удаляет из учёта записи, для которых нет файла ни в одном каталоге `Migrations`.
	 *
	 * Таблицы данных не трогает. Так убирается учёт удалённых легаси-файлов `database/migrations`.
	 *
	 * @since 200.4.2
	 *
	 * @param   Migrations\Migrator  $migrator  Migrator над текущими каталогами.
	 *
	 * @return int Сколько записей удалено.
	 */
	public function pruneRecordsWithoutFiles(Migrations\Migrator $migrator): int {
		$table = PREFIX . '_devcraft_migrations';

		if (!$this->tableExists($table)) {
			return 0;
		}

		$known = [];

		foreach ($migrator->getMigrations() as $migration) {
			$known[$migration->getState()->getName()] = TRUE;
		}

		$removed = 0;

		foreach ($this->gateway->query("SELECT `id`, `migration` FROM `{$table}`")->fetchAll() as $row) {
			if (isset($known[(string) $row['migration']])) {
				continue;
			}

			$this->gateway->query("DELETE FROM `{$table}` WHERE `id` = :id", ['id' => (int) $row['id']]);
			$removed++;
		}

		LogGenerator::for('SchemaSyncService')->log(__('Записей миграций удалено: {count}', ['{count}' => $removed]), 'debug');

		return $removed;
	}

	/**
	 * Удаляет запас копии скомпилированной схемы.
	 *
	 * @since 200.4.2
	 */
	public function dropCachedSchema(): void {
		$path = rtrim(Paths::cache(), '/\\') . '/cycle_orm_schema.ser';

		if (is_file($path)) {
			LogGenerator::for('SchemaSyncService')->log(__('Кеш скомпелированных схем удалён'), 'debug');
			@unlink($path);
		}
	}

	/**
	 * Файлы миграций, созданные последней сборкой схемы.
	 *
	 * @since 200.4.2
	 *
	 * @return list<string>
	 */
	public function lastWritten(): array {
		return $this->lastWritten;
	}

	/** @internal Для `SchemaMigrationService`. */
	public function pendingCount(Migrations\Migrator $migrator): int {
		$count = 0;

		foreach ($migrator->getMigrations() as $migration) {
			if ($migration->getState()->getStatus() === State::STATUS_PENDING) {
				$count++;
			}
		}

		LogGenerator::for('SchemaSyncService')->log([__('Количество ожидающих миграций: {count}', ['{count}' => $count]), $migrator], 'debug');

		return $count;
	}

	/**
	 * Приводит схему к актуальному виду и возвращает скомпилированный массив схемы.
	 *
	 * @since 200.4.1
	 *
	 * @return array<string, mixed> Схема ORM.
	 *
	 * @throws \RuntimeException Если синхронизация схемы упала неустранимо.
	 */
	public function ensureSchemaReady(): array {
		Paths::register();

		// Быстрый путь без flock и без N× information_schema: доверяем отпечатку кэша.
		$trusted = $this->tryTrustedCachedSchema();
		if($trusted !== NULL) {
			return $trusted;
		}

		$lock = $this->acquireLock();

		try {
			return $this->ensureSchemaReadyLocked();
		} finally {
			$this->releaseLock($lock);
		}
	}

	/**
	 * Кэш схемы по отпечатку моделей + нет ожидающих миграций.
	 * Без проверки каждой таблицы (дорого на публичном hit).
	 *
	 * @return array<string, mixed>|null
	 */
	private function tryTrustedCachedSchema(): ?array {
		try {
			$path_resolver = new EntityPathResolver($this->registry);
			$fingerprint   = $this->quickModelsSignature();
			$cached        = $this->loadCachedSchema($fingerprint);

			if($cached === NULL) {
				return NULL;
			}

			if($this->migrationFilesNeedApply($path_resolver->migrationDirectories())) {
				return NULL;
			}

			return $cached;
		} catch(\Throwable) {
			return NULL;
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function ensureSchemaReadyLocked(): array {
		$this->gateway->databaseManager();
		ModulePsr4Registrar::registerAll();

		$path_resolver = new EntityPathResolver($this->registry);
		$migrationDirs = $path_resolver->migrationDirectories();
		$fingerprint   = $this->quickModelsSignature();
		$bootstrap     = $this->ormSchemaBootstrapNeeded();
		$needPending   = $this->migrationFilesNeedApply($migrationDirs);
		$cached        = $bootstrap ? NULL : $this->loadCachedSchema($fingerprint);

		// Повторная проверка под блокировкой: таблицы не дёргаем — отпечаток уже сверил кэш.
		if ($cached !== NULL && !$needPending && !$bootstrap) {
			return $cached;
		}

		$migrator = $this->migrator($path_resolver);
		$this->pruneRecordsWithoutFiles($migrator);
		$this->runPending($migrator);

		$fingerprint = $this->quickModelsSignature();
		$bootstrap   = $this->ormSchemaBootstrapNeeded();
		$cached      = $bootstrap ? NULL : $this->loadCachedSchema($fingerprint);

		$debug = (bool) DevCraftConfig::get('debug', FALSE);

		if ($cached !== NULL && !$bootstrap && !$debug && $this->schemaTablesExist($cached)) {
			return $cached;
		}

		$model_directories = $path_resolver->entityModelDirectories();

		if ($debug) {
			$registry     = new SchemaRegistry($this->gateway->databaseManager());
			$schema_array = $this->compileSchema($registry, $model_directories, $path_resolver, FALSE, TRUE);
			$this->storeCachedSchema($fingerprint, $schema_array);

			return $schema_array;
		}

		// Отличия моделей от базы — в файлы миграций и накат; совпадает — ни файла, ни запроса.
		$migrations   = new SchemaMigrationService($this, $this->gateway, $path_resolver);
		$schema_array = $migrations->captureAndApply()['schema'];

		// Таблиц нет, а create уже «выполнен» или файл не появился — только миграции, не SyncTables.
		if (!$this->schemaTablesExist($schema_array)) {
			$this->unmarkCreateMigrationsWithAllTablesMissing($migrator);
			$schema_array = $migrations->captureAndApply()['schema'];
		}

		// Файлы миграций не создали таблицы (чистая база или ложная отметка «выполнена»).
		// Один проход «на лету», не на каждый запрос.
		if (!$this->schemaTablesExist($schema_array)) {
			$registry     = new SchemaRegistry($this->gateway->databaseManager());
			$schema_array = $this->compileSchema($registry, $model_directories, $path_resolver, FALSE, TRUE);
		}

		$this->storeCachedSchema($fingerprint, $schema_array);

		return $schema_array;
	}

	/** Блокировка схемы уже взята этим же запросом. */
	private static bool $locked = FALSE;

	/**
	 * Идёт ли сборка схемы в текущем запросе. Пока идёт, ORM недоступен — в базу писать нельзя.
	 *
	 * @since 200.4.2
	 */
	public static function isLocked(): bool {
		return self::$locked;
	}

	/**
	 * @return resource|null
	 *
	 * @throws \RuntimeException Если этот же запрос уже держит блокировку.
	 */
	private function acquireLock() {
		// Второй flock в том же процессе ждал бы сам себя вечно и вешал все остальные запросы.
		if (self::$locked) {
			throw new \RuntimeException(__('Схема уже собирается в этом запросе'));
		}

		$dir = rtrim(Paths::cache(), '/\\');

		if (!is_dir($dir) && !@mkdir($dir, 0775, TRUE) && !is_dir($dir)) {
			return NULL;
		}

		$path = $dir . '/cycle_orm_schema.lock';

		if (is_link($path)) {
			return NULL;
		}

		$handle = @fopen($path, 'c');

		if ($handle === FALSE) {
			return NULL;
		}

		flock($handle, LOCK_EX);
		self::$locked = TRUE;

		return $handle;
	}

	/**
	 * @param   resource|null  $handle
	 */
	private function releaseLock(mixed $handle): void {
		if (!is_resource($handle)) {
			return;
		}

		self::$locked = FALSE;
		flock($handle, LOCK_UN);
		fclose($handle);
	}

	/** @internal Для `SchemaMigrationService`; вызывать под блокировкой схемы. */
	public function runPending(Migrations\Migrator $migrator): void {
		$capsule = new Capsule($this->gateway->databaseManager()->database());
		$this->ensureMigratorConfigured($migrator);
		$this->skipCreateMigrationsForExistingTables($migrator);
		// Создание недостающих таблиц — раньше старых change: иначе change падает и очередь стоит.
		$this->runMissingTableCreates($migrator, $capsule);

		$guard = 0;

		while ($guard < 30) {
			$guard++;

			try {
				while ($migrator->run($capsule) !== NULL) {
					$this->skipCreateMigrationsForExistingTables($migrator);
				}

				return;
			} catch (\Throwable $e) {
				$this->skipCreateMigrationsForExistingTables($migrator);

				if (!$this->markAlreadyAppliedMigrationExecuted($migrator, $e)) {
					LogGenerator::for('SchemaSyncService')->log($e->getMessage());

					return;
				}
			}
		}
	}

	/**
	 * Накатывает create, у которых в БД ещё нет ни одной таблицы, не дожидаясь более старых change.
	 */
	private function runMissingTableCreates(Migrations\Migrator $migrator, Capsule $capsule): void {
		foreach ($migrator->getMigrations() as $migration) {
			if ($migration->getState()->getStatus() !== State::STATUS_PENDING) {
				continue;
			}

			$tables = $this->createTableNamesFromMigration($migration->getState()->getName());

			if ($tables === []) {
				continue;
			}

			foreach ($tables as $tableName) {
				if ($this->tableExists($tableName)) {
					continue 2;
				}
			}

			try {
				$capsule->getDatabase()->transaction(
					static function () use ($migration, $capsule): void {
						$migration->withCapsule($capsule)->up();
					},
				);
			} catch (\Throwable $e) {
				if (!$this->migrationFailureAlreadyApplied($e)) {
					LogGenerator::for('SchemaSyncService')->log($e->getMessage());

					continue;
				}
			}

			$this->markMigrationAsExecuted(
				PREFIX . '_devcraft_migrations',
				$migration->getState(),
			);
		}
	}

	/**
	 * Снимает с очереди миграцию, которая упала потому что таблица или колонка уже есть.
	 */
	private function markAlreadyAppliedMigrationExecuted(Migrations\Migrator $migrator, \Throwable $e): bool {
		if (!$this->migrationFailureAlreadyApplied($e)) {
			return FALSE;
		}

		foreach ($migrator->getMigrations() as $migration) {
			if ($migration->getState()->getStatus() !== State::STATUS_PENDING) {
				continue;
			}

			$this->markMigrationAsExecuted(
				PREFIX . '_devcraft_migrations',
				$migration->getState(),
			);

			return TRUE;
		}

		return FALSE;
	}

	private function migrationFailureAlreadyApplied(\Throwable $e): bool {
		$current = $e;

		while ($current !== NULL) {
			$message = $current->getMessage();

			if (
				str_contains($message, '42S01')
				|| str_contains($message, '42S21')
				|| str_contains($message, '1050')
				|| str_contains($message, '1060')
				|| str_contains($message, 'already exists')
			) {
				return TRUE;
			}

			$current = $current->getPrevious();
		}

		return FALSE;
	}

	private function ormSchemaBootstrapNeeded(): bool {
		foreach (['devcraft_migrations', 'devcraft_logs', 'devcraft_composer_data', 'dc_public_headers', 'dc_public_assets'] as $suffix) {
			if (!$this->tableExists(PREFIX . '_' . $suffix)) {
				return TRUE;
			}
		}

		return FALSE;
	}

	private function quickModelsSignature(): string {
		$parts   = [];
		$modules = Paths::src() . '/modules';

		foreach (glob($modules . '/*/Models') ? : [] as $dir) {
			$parts[] = $dir . ':' . (@filemtime($dir) ? : 0);

			foreach (glob($dir . '/*.php') ? : [] as $file) {
				$parts[] = $file . ':' . (@filemtime($file) ? : 0);
			}
		}

		$composerModels = Paths::src() . '/classes/Composer/Models';

		if (is_dir($composerModels)) {
			$parts[] = $composerModels . ':' . (@filemtime($composerModels) ? : 0);

			foreach (glob($composerModels . '/*.php') ? : [] as $file) {
				$parts[] = $file . ':' . (@filemtime($file) ? : 0);
			}
		}

		// Патчи сателлитов: кэш схемы сбрасывает сам плагин (unlink cycle_orm_schema.ser).
		// В отпечаток каталог engine/cache/system/plugins не входит — иначе пересборка на каждый запрос.

		sort($parts);

		return hash('sha256', implode('|', $parts));
	}

	/**
	 * @param   list<string>  $migrationDirs
	 */
	private function migrationFilesNeedApply(array $migrationDirs): bool {
		$fileCount = count($this->migrationPhpFiles($migrationDirs));

		if ($fileCount === 0) {
			return FALSE;
		}

		$migrationTable = PREFIX . '_devcraft_migrations';

		if (!$this->tableExists($migrationTable)) {
			return TRUE;
		}

		$result   = $this->gateway->query("SELECT COUNT(*) AS total FROM `{$migrationTable}`")->fetchAll();
		$executed = isset($result[0]['total']) ? (int) $result[0]['total'] : 0;

		return $fileCount > $executed;
	}

	/**
	 * @param   list<string>  $migrationDirs
	 *
	 * @return list<string>
	 */
	private function migrationPhpFiles(array $migrationDirs): array {
		$files = [];

		foreach ($migrationDirs as $dir) {
			array_push($files, ...(glob($dir . '/*.php') ? : []));
		}

		sort($files);

		return $files;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function loadCachedSchema(string $fingerprint): ?array {
		$payload = SchemaCacheFile::read();

		// version=2: старые запасы без моделей Admin отбрасываем один раз.
		if ($payload === NULL
		    || (int) ($payload['version'] ?? 0) < 2
		    || ($payload['fingerprint'] ?? NULL) !== $fingerprint
		    || !is_array($payload['schema'] ?? NULL)
		) {
			return NULL;
		}

		/** @var array<string, mixed> $schema */
		$schema = $payload['schema'];

		return $schema;
	}

	/**
	 * @param   array<string, mixed>  $schema
	 */
	private function storeCachedSchema(string $fingerprint, array $schema): void {
		$dir = rtrim(Paths::cache(), '/\\');

		if (!is_dir($dir) && !@mkdir($dir, 0775, TRUE) && !is_dir($dir)) {
			return;
		}

		$path = $dir . '/cycle_orm_schema.ser';

		if (is_link($path)) {
			return;
		}

		$payload = serialize([
			'version'     => 2,
			'fingerprint' => $fingerprint,
			'schema'      => $schema,
		]);
		$tmp = @tempnam($dir, 'dc_schema_');

		if ($tmp === FALSE) {
			if (!is_link($path)) {
				@file_put_contents($path, $payload, LOCK_EX);
			}
			SchemaCacheFile::reset();

			return;
		}

		if (@file_put_contents($tmp, $payload) === FALSE) {
			@unlink($tmp);
			SchemaCacheFile::reset();

			return;
		}

		if (!@rename($tmp, $path)) {
			@unlink($tmp);

			if (!is_link($path)) {
				@file_put_contents($path, $payload, LOCK_EX);
			}
		}

		SchemaCacheFile::reset();
	}

	/**
	 * Migrator Cycle над каталогами `Migrations` всех модулей (Admin — основной, остальные — vendorDirectories).
	 *
	 * Один экземпляр на HTTP-запрос. `configure()` не зовём при уже существующей таблице учёта:
	 * у Cycle `Migrator` — `final`, а `isConfigured()` сам по себе даёт до 6× `getSchema()`.
	 *
	 * @since 200.4.2
	 *
	 * @param   EntityPathResolver|null  $path_resolver  Резолвер путей; по умолчанию из реестра.
	 *
	 * @return Migrations\Migrator Migrator (таблица учёта создаётся лениво).
	 */
	public function migrator(?EntityPathResolver $path_resolver = NULL): Migrations\Migrator {
		if(self::$migratorMemo !== NULL) {
			return self::$migratorMemo;
		}

		$directories = ($path_resolver ?? new EntityPathResolver($this->registry))->migrationDirectories();

		$migrator_config = new MigrationConfig(
			[
				'directory'         => array_shift($directories),
				'vendorDirectories' => $directories,
				'table'             => 'devcraft_migrations',
				'safe'              => TRUE,
			],
		);

		$migrator = new Migrations\Migrator(
			$migrator_config,
			$this->gateway->databaseManager(),
			new Migrations\FileRepository($migrator_config),
		);

		// Список статусов (workbench) не требует configure. Создаём таблицу только если её нет.
		if(!$this->tableExists(PREFIX . '_devcraft_migrations')) {
			$this->ensureMigratorConfigured($migrator);
		}

		return self::$migratorMemo = $migrator;
	}

	/**
	 * Один `configure()` на запрос (накат/откат; Cycle требует isConfigured).
	 */
	private function ensureMigratorConfigured(Migrations\Migrator $migrator): void {
		if(self::$migratorConfigured) {
			return;
		}

		$migrator->configure();
		self::$migratorConfigured = true;
	}

	/**
	 * @internal Для `SchemaMigrationService`; вызывать под блокировкой схемы.
	 *
	 * @param   list<string>  $model_directories
	 *
	 * @return array<string, mixed>
	 */
	public function compileSchema(
		SchemaRegistry     $registry,
		array              $model_directories,
		EntityPathResolver $path_resolver,
		bool               $generateMigrations,
		bool               $syncTables,
	): array {
		$this->lastWritten = [];
		$model_directories = $this->normalizeModelDirectories($model_directories);
		ModulePsr4Registrar::registerAll();

		// ClassLocator молча пропускает класс, который не загрузился — подгружаем файлы заранее.
		// Через DLEPlugins::Check, иначе патчи сателлитов к моделям не попадают в схему и миграции.
		// Файл с патчем лежит в кэше плагинов — запоминаем исходник, чтобы миграция легла в свой модуль.
		$patched = [];

		foreach ($model_directories as $directory) {
			foreach (glob(rtrim($directory, '/\\') . '/*.php') ? : [] as $file) {
				if (!is_file($file)) {
					continue;
				}

				try {
					$load = class_exists('DLEPlugins', false) ? \DLEPlugins::Check($file) : $file;
					require_once $load;

					if ($load !== $file) {
						$patched[realpath($load) ? : $load] = $file;
					}
				} catch (\Throwable $e) {
					LogGenerator::for('SchemaSyncService')->debug(
						__('Не загружена модель {file}', ['{file}' => $file]),
						['error' => $e->getMessage()],
					);

					continue;
				}
			}
		}

		if ($model_directories === []) {
			$class_locator = new ClassLocator(new \ArrayIterator([]));
		} else {
			$finder        = new Finder();
			$files         = $finder->files()->in($model_directories);
			$class_locator = new ClassLocator($files);
		}

		$generators = [
			new Generator\ResetTables(),
			new Annotated\Embeddings(new TokenizerEmbeddingLocator($class_locator)),
			new Annotated\Entities(new TokenizerEntityLocator($class_locator)),
			new Annotated\TableInheritance(),
			new Annotated\MergeColumns(),
			new Generator\GenerateRelations(),
			new Generator\GenerateModifiers(),
			new Generator\ValidateEntities(),
			new Generator\RenderTables(),
			new Generator\RenderRelations(),
			new Generator\RenderModifiers(),
			new Generator\ForeignKeys(),
			new Annotated\MergeIndexes(),
		];

		// По файлу на таблицу, в Migrations модуля-владельца: общий файл откатывает создание журнала
		// и заголовков, если соседняя таблица в том же шаге уже есть.
		$migrationsGenerator = $generateMigrations ? new ModuleMigrationsGenerator($path_resolver, $patched) : NULL;

		if ($migrationsGenerator !== NULL) {
			$generators[] = $migrationsGenerator;
		}

		if ($syncTables) {
			$generators[] = new SyncTables();
		}

		$generators[] = new Generator\GenerateTypecast();

		$compiler = new Compiler();
		$schema   = $compiler->compile($registry, $generators);

		$this->lastWritten = $migrationsGenerator?->written() ?? [];

		LogGenerator::for('SchemaSyncService')->log([
			'info'                 => __('Компиляция схем завершена'),
			'lastWritten'          => $this->lastWritten,
			'generated'            => $schema,
			'generatedCount'       => count($schema),
			'generatedTables'      => array_keys($schema),
			'generatedTablesCount' => count(array_keys($schema)),
			'schema'               => $schema,
			'generators'           => $generators,
			'registry'             => $registry,
			'schema_dirs'          => $model_directories,
			'path'                 => $path_resolver,
			'generateMigrations'   => $generateMigrations,
			'synchronizeTables'    => $syncTables,
		], 'debug');

		return $schema;
	}

	/**
	 * Оставляет только существующие каталоги моделей и убирает дубликаты.
	 *
	 * @param   list<string>  $directories
	 *
	 * @return list<string>
	 */
	private function normalizeModelDirectories(array $directories): array {
		$normalized = [];

		foreach ($directories as $directory) {
			if (!is_string($directory) || $directory === '') {
				continue;
			}

			$real = realpath($directory);

			if ($real === FALSE || !is_dir($real)) {
				continue;
			}

			$normalized[$real] = $real;
		}

		return array_values($normalized);
	}

	private function skipCreateMigrationsForExistingTables(Migrations\Migrator $migrator): void {
		$migrationTable = PREFIX . '_devcraft_migrations';

		if (!$this->tableExists($migrationTable)) {
			return;
		}

		foreach ($migrator->getMigrations() as $migration) {
			$state = $migration->getState();

			if ($state->getStatus() === State::STATUS_EXECUTED) {
				continue;
			}

			$migrationName = $state->getName();
			$createTables  = $this->createTableNamesFromMigration($migrationName);
			$missing       = 0;

			foreach ($createTables as $tableName) {
				if (!$this->tableExists($tableName)) {
					$missing++;
				}
			}

			if (
				$missing === 0
				&& (str_contains($migrationName, '_add_fk_') || str_contains($migrationName, '_add_foreign_'))
			) {
				$this->markMigrationAsExecuted($migrationTable, $state);
				continue;
			}

			if ($createTables !== []) {
				if ($missing < count($createTables)) {
					$this->markMigrationAsExecuted($migrationTable, $state);
				}

				continue;
			}

			if (preg_match('/_change_dle_(.+?)_add_(.+)$/', $migrationName, $change) === 1) {
				$tableName = PREFIX . '_' . $change[1];
				$ops       = 'add_' . $change[2];

				if ($this->tableExists($tableName) && $this->changeMigrationFirstOpExists($tableName, $ops)) {
					$this->markMigrationAsExecuted($migrationTable, $state);
				}
			}
		}
	}

	/**
	 * Имена таблиц с префиксом из сегментов `_create_` в имени миграции.
	 *
	 * @return list<string>
	 */
	private function createTableNamesFromMigration(string $migrationName): array {
		if (preg_match_all('/_create_(?:dle_)?([a-z0-9_]+?)(?=_create_|_change_|$)/', $migrationName, $matches) < 1) {
			return [];
		}

		$tables = [];

		foreach ($matches[1] as $key) {
			$key = (string) $key;

			if ($key === '') {
				continue;
			}

			$tables[] = PREFIX . '_' . $key;
		}

		return array_values(array_unique($tables));
	}

	/**
	 * Все таблицы из скомпилированной схемы Cycle существуют в БД.
	 *
	 * @param   array<string, mixed>  $schema
	 */
	/**
	 * @param   array<string, mixed>  $schema
	 *
	 * @return list<string>
	 */
	private function missingSchemaTables(array $schema): array {
		$missing = [];

		foreach ($schema as $def) {
			if (!is_array($def)) {
				continue;
			}

			$table = $def[SchemaInterface::TABLE] ?? NULL;

			if (!is_string($table) || $table === '') {
				continue;
			}

			$full = str_starts_with($table, PREFIX . '_') ? $table : PREFIX . '_' . $table;

			if (!$this->tableExists($full)) {
				$missing[] = $full;
			}
		}

		return $missing;
	}

	private function schemaTablesExist(array $schema): bool {
		foreach ($schema as $def) {
			if (!is_array($def)) {
				continue;
			}

			$table = $def[SchemaInterface::TABLE] ?? NULL;

			if (!is_string($table) || $table === '') {
				continue;
			}

			$full = str_starts_with($table, PREFIX . '_') ? $table : PREFIX . '_' . $table;

			if (!$this->tableExists($full)) {
				return FALSE;
			}
		}

		return TRUE;
	}

	/**
	 * Снимает отметку «выполнена» с create-миграции, если в БД нет ни одной её таблицы
	 * (безопасный повторный накат). Если часть таблиц уже есть, файл не запускают снова.
	 */
	private function unmarkCreateMigrationsWithAllTablesMissing(Migrations\Migrator $migrator): void {
		$migrationTable = PREFIX . '_devcraft_migrations';

		if (!$this->tableExists($migrationTable)) {
			return;
		}

		foreach ($migrator->getMigrations() as $migration) {
			$state = $migration->getState();

			if ($state->getStatus() !== State::STATUS_EXECUTED) {
				continue;
			}

			$tables = $this->createTableNamesFromMigration($state->getName());

			if ($tables === []) {
				continue;
			}

			$anyPresent = FALSE;

			foreach ($tables as $tableName) {
				if ($this->tableExists($tableName)) {
					$anyPresent = TRUE;
					break;
				}
			}

			if (!$anyPresent) {
				$this->unmarkMigrationAsExecuted($migrationTable, $state->getName());
			}
		}
	}

	private function changeMigrationFirstOpExists(string $tableName, string $ops): bool {
		if (preg_match('/^add_index_([a-z0-9_]+?)(?=_add_|$)/', $ops, $m) === 1) {
			return $this->indexExists($tableName, $m[1]);
		}

		if (preg_match('/^add_([a-z0-9_]+?)(?=_add_|$)/', $ops, $m) === 1) {
			return $this->columnExists($tableName, $m[1]);
		}

		return FALSE;
	}

	private function indexExists(string $tableName, string $indexName): bool {
		$result = $this->gateway->query(
			'SELECT COUNT(*) AS total FROM information_schema.statistics WHERE table_schema = :schema AND table_name = :table AND index_name = :idx',
			[
				'schema' => DBNAME,
				'table'  => $tableName,
				'idx'    => $indexName,
			],
		)->fetchAll();

		return isset($result[0]['total']) && (int) $result[0]['total'] > 0;
	}

	private function columnExists(string $tableName, string $columnName): bool {
		$result = $this->gateway->query(
			'SELECT COUNT(*) AS total FROM information_schema.columns WHERE table_schema = :schema AND table_name = :table AND column_name = :col',
			[
				'schema' => DBNAME,
				'table'  => $tableName,
				'col'    => $columnName,
			],
		)->fetchAll();

		return isset($result[0]['total']) && (int) $result[0]['total'] > 0;
	}

	private function tableExists(string $tableName): bool {
		// Только положительный ответ: «нет» не кэшируем — в том же запросе таблицу могли только что создать.
		if(isset(self::$tableExistsMemo[$tableName])) {
			return TRUE;
		}

		$result = $this->gateway->query(
			'SELECT COUNT(*) AS total FROM information_schema.tables WHERE table_schema = :schema AND table_name = :table',
			[
				'schema' => DBNAME,
				'table'  => $tableName,
			],
		)->fetchAll();

		$total = isset($result[0]['total']) ? (int) $result[0]['total'] : 0;

		if($total > 0) {
			self::$tableExistsMemo[$tableName] = TRUE;

			return TRUE;
		}

		return FALSE;
	}

	private function markMigrationAsExecuted(string $migrationTable, State $state): void {
		$migrationName = $state->getName();
		$createdAt     = $state->getTimeCreated()->format('Y-m-d H:i:s');
		$existsResult  = $this->gateway->query(
			"SELECT COUNT(*) AS total FROM `{$migrationTable}` WHERE `migration` = :migration AND `created_at` = :created_at",
			[
				'migration'  => $migrationName,
				'created_at' => $createdAt,
			],
		)->fetchAll();

		$exists = isset($existsResult[0]['total']) ? (int) $existsResult[0]['total'] : 0;

		if ($exists > 0) {
			return;
		}

		$this->gateway->query(
			"INSERT INTO `{$migrationTable}` (`migration`, `time_executed`, `created_at`) VALUES (:migration, :executed, :created_at)",
			[
				'migration'  => $migrationName,
				'executed'   => date('Y-m-d H:i:s'),
				'created_at' => $createdAt,
			],
		);
	}

	private function unmarkMigrationAsExecuted(string $migrationTable, string $migrationName): void {
		$this->gateway->query(
			"DELETE FROM `{$migrationTable}` WHERE `migration` = :migration",
			['migration' => $migrationName],
		);
	}

}
