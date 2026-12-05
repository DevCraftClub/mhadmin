<?php
//===============================================================
// Файл: DataManager.php                                        =
// Путь: devcraft/src/classes/Support/DataManager.php           =
// Последнее изменение: 2026-06-13 19:29:35                     =
// ==============================================================
// Автор: Maxim Harder <dev@devcraft.club> © 2024 - 2026        =
// Сайт: https://devcraft.club                                  =
// Телеграм: http://t.me/MaHarder                               =
// ==============================================================
// Менять на свой страх и риск!                                 =
// Код распространяется по лицензии MIT                         =
//===============================================================

declare(strict_types=1);

namespace DevCraft\Core\Support;

use Throwable;
use DLEPlugins;
use JsonException;
use FilesystemIterator;
use RecursiveIteratorIterator;
use DevCraft\Types\ModuleManifest;
use DevCraft\Core\Config\Paths;
use RecursiveDirectoryIterator;
use DevCraft\Core\Http\JsonResponse;
use DevCraft\Core\Logging\LogGenerator;
use DevCraft\Core\Exception\JsonResponseException;

/**
 * Утилиты работы с файлами, конфигурацией JSON и санитизацией ввода DLE.
 *
 * Порт статических методов legacy DataManager (без подключения к БД).
 *
 * @package    DevCraft
 * @since      173.3.0
 * @subpackage Core.Support
 */
final class DataManager {

	/**
	 * Манифесты модулей в рамках одного запроса.
	 *
	 * @var array<string, ModuleManifest>|null
	 */
	private static ?array $manifestsCache = null;

	/**
	 * PSR-4 карта модулей в рамках одного запроса.
	 *
	 * @var list<array{id: string, namespace: string, path: string}>|null
	 */
	private static ?array $psr4MapCache = null;

	/**
	 * Возвращает карту манифестов модулей, индексированную по `mod`.
	 *
	 * @since 200.4.0
	 *
	 * @return array<string, ModuleManifest> Метаданные модулей с валидным manifest.php.
	 *
	 * @example
	 *     $manifests = DataManager::readManifest();
	 */
	public static function readManifest(): array {
		return self::loadManifests();
	}

	/**
	 * Лёгкая карта namespace → path для PSR-4 (файловый кэш между запросами).
	 *
	 * На публичном boot не нужно `require` всех manifest.php на каждый hit.
	 *
	 * @return list<array{id: string, namespace: string, path: string}>
	 */
	public static function modulePsr4Map(): array {
		if(self::$psr4MapCache !== null) {
			return self::$psr4MapCache;
		}

		$modulesRoot = Paths::modules();

		if(!is_dir($modulesRoot)) {
			return self::$psr4MapCache = [];
		}

		// ponytail: без scandir/mtime на каждый hit — доверяем файлу до resetManifestCache().
		$cacheFile = rtrim(Paths::cache(), '/\\') . '/module_psr4.php';

		if(is_file($cacheFile)) {
			try {
				/** @var mixed $cached */
				$cached = include $cacheFile;

				if(is_array($cached) && isset($cached['map']) && is_array($cached['map'])) {
					/** @var list<array{id: string, namespace: string, path: string}> $map */
					$map = [];

					foreach($cached['map'] as $row) {
						if(!is_array($row)) {
							continue;
						}

						$id  = (string) ($row['id'] ?? '');
						$ns  = (string) ($row['namespace'] ?? '');
						$dir = (string) ($row['path'] ?? '');

						if($id === '' || $ns === '' || $dir === '') {
							continue;
						}

						$map[] = ['id' => $id, 'namespace' => $ns, 'path' => $dir];
					}

					return self::$psr4MapCache = $map;
				}
			} catch(Throwable) {
				// Пересоберём карту ниже.
			}
		}

		$fingerprint = self::moduleManifestFingerprint($modulesRoot);

		$map = self::buildModulePsr4Map($modulesRoot);
		self::writeModulePsr4Cache($cacheFile, $fingerprint, $map);

		return self::$psr4MapCache = $map;
	}

	/**
	 * Сбрасывает кэш манифестов (после генерации модуля / смены каталогов).
	 */
	public static function resetManifestCache(): void {
		self::$manifestsCache = null;
		self::$psr4MapCache   = null;

		$cacheFile = rtrim(Paths::cache(), '/\\') . '/module_psr4.php';

		if(is_file($cacheFile)) {
			@unlink($cacheFile);
		}
	}

	/**
	 * Возвращает метаданные модуля по `mod` или `code`.
	 *
	 * @since 200.4.0
	 *
	 * @param   string  $codename  Идентификатор mod или code из manifest.php.
	 *
	 * @return ?ModuleManifest Метаданные найденного модуля.
	 *
	 * @throws JsonResponseException Если модуль не найден или код пустой.
	 * @throws \JsonException
	 *
	 * @example
	 *     $admin = DataManager::getManifest('devcraft');
	 */
	public static function getManifest(string $codename): ?ModuleManifest {
		$codename = trim($codename);

		if($codename === '') {
			JsonResponse::abort(
				__('Ошибка'),
				__('Код модуля не указан'),
				'manifest_code_missing',
				400,
			);
		}

		$manifests = self::readManifest();

		if(isset($manifests[$codename])) {
			return $manifests[$codename];
		}

		foreach($manifests as $module) {
			if($module->code === $codename) {
				return $module;
			}
		}

		JsonResponse::abort(
			__('Ошибка'),
			__('Модуль не найден: {code}', ['{code}' => $codename]),
			'manifest_not_found',
			404,
		);
	}

	/**
	 * Загружает манифесты всех модулей из каталога modules.
	 *
	 * @since 200.4.0
	 *
	 * @return array<string, ModuleManifest> Карта mod → метаданные.
	 */
	/**
	 * @return list<array{id: string, namespace: string, path: string}>
	 */
	private static function buildModulePsr4Map(string $modulesRoot): array {
		$map     = [];
		$entries = scandir($modulesRoot, SCANDIR_SORT_NONE);

		if($entries === false) {
			return [];
		}

		foreach($entries as $entry) {
			if($entry === '.' || $entry === '..') {
				continue;
			}

			$modulePath   = self::normalizePath($modulesRoot . '/' . $entry);
			$manifestFile = $modulePath . '/manifest.php';

			if(!is_dir($modulePath) || !is_file($manifestFile)) {
				continue;
			}

			try {
				$loaded = require DLEPlugins::Check($manifestFile);

				if(!$loaded instanceof ModuleManifest && !is_array($loaded)) {
					continue;
				}

				$manifest = ModuleManifest::fromLoaded(
					$loaded instanceof ModuleManifest ? $loaded->id : (string) ($loaded['mod'] ?? $entry),
					$loaded,
					$modulePath,
				);
				$ns = ModuleManifest::normalizeNamespace($manifest->namespace);

				if($ns === '') {
					continue;
				}

				$map[] = [
					'id'        => $manifest->id,
					'namespace' => $ns,
					'path'      => rtrim($manifest->path, '/\\'),
				];
			} catch(Throwable) {
				continue;
			}
		}

		return $map;
	}

	private static function moduleManifestFingerprint(string $modulesRoot): string {
		$parts   = [];
		$entries = scandir($modulesRoot, SCANDIR_SORT_NONE);

		if($entries === false) {
			return 'empty';
		}

		foreach($entries as $entry) {
			if($entry === '.' || $entry === '..') {
				continue;
			}

			$manifestFile = $modulesRoot . '/' . $entry . '/manifest.php';

			if(!is_file($manifestFile)) {
				continue;
			}

			$parts[] = $entry . ':' . (string) filemtime($manifestFile);
		}

		sort($parts);

		return hash('xxh3', implode('|', $parts));
	}

	/**
	 * @param   list<array{id: string, namespace: string, path: string}>  $map
	 */
	private static function writeModulePsr4Cache(string $cacheFile, string $fingerprint, array $map): void {
		$dir = dirname($cacheFile);

		if(!is_dir($dir) && !self::createDir($dir)) {
			return;
		}

		$export = var_export(
			[
				'fp'  => $fingerprint,
				'map' => $map,
			],
			true,
		);

		@file_put_contents($cacheFile, "<?php\n\nreturn " . $export . ";\n", LOCK_EX);
	}

	private static function loadManifests(): array {
		if(self::$manifestsCache !== null) {
			return self::$manifestsCache;
		}

		$modulesRoot = Paths::modules();

		if(!is_dir($modulesRoot)) {
			return self::$manifestsCache = [];
		}

		// Только каталоги верхнего уровня: полный scanDirectory обходил все 600+ файлов модулей.
		$entries = scandir($modulesRoot, SCANDIR_SORT_NONE);

		if($entries === false) {
			return self::$manifestsCache = [];
		}

		$manifests = [];

		foreach($entries as $entry) {
			if($entry === '.' || $entry === '..') {
				continue;
			}

			$modulePath   = self::normalizePath($modulesRoot . '/' . $entry);
			$manifestFile = $modulePath . '/manifest.php';

			if(!is_dir($modulePath) || !is_file($manifestFile)) {
				continue;
			}

			try {
				$loaded = require DLEPlugins::Check($manifestFile);

				if(!$loaded instanceof ModuleManifest && !is_array($loaded)) {
					LogGenerator::for('DataManager')->log(
						__('Некорректный manifest.php в «{dir}» — модуль пропущен', ['{dir}' => $entry]),
						'warning',
					);

					continue;
				}

				$mod = $loaded instanceof ModuleManifest
					? $loaded->id
					: (string) ($loaded['mod'] ?? '');

				if($mod === '') {
					LogGenerator::for('DataManager')->log(
						__('Манифест без mod в каталоге «{dir}» пропущен', ['{dir}' => $entry]),
						'warning',
					);

					continue;
				}

				if(isset($manifests[$mod])) {
					$previous = $manifests[$mod];
					LogGenerator::for('DataManager')->log(
						__('Дубликат mod «{mod}»: каталог «{prev}» вытеснен «{next}» (побеждает последний)', [
							'{mod}'  => $mod,
							'{prev}' => basename($previous->path),
							'{next}' => $entry,
						]),
						'warning',
					);
				}

				$manifests[$mod] = ModuleManifest::fromLoaded($mod, $loaded, $modulePath);
			} catch(Throwable $throwable) {
				LogGenerator::for('DataManager')->log(
					__('Ошибка манифеста «{dir}»: {msg}', [
						'{dir}' => $entry,
						'{msg}' => $throwable->getMessage(),
					]),
					'warning',
				);
			}
		}

		ksort($manifests);

		return self::$manifestsCache = $manifests;
	}

	/**
	 * Формирует аббревиатуру из слов строки с суффиксом длины.
	 *
	 * @since 173.3.0
	 *
	 * @param   string  $string  Исходная строка.
	 * @param   string  $sep     Разделитель слов.
	 *
	 * @return string Аббревиатура вида «Abbr_0008».
	 *
	 * @example
	 *     $code = DataManager::abbr('example_field');
	 */
	public static function abbr(string $string, string $sep = '_'): string {
		$words = array_map(
			static fn(string $word): string => mb_substr($word, 0, 1),
			explode($sep, mb_convert_case($string, MB_CASE_TITLE)),
		);

		$abbreviation      = implode('', $words);
		$lengthWithPadding = str_pad((string) strlen($string), 4, '0', STR_PAD_LEFT);

		return "{$abbreviation}_{$lengthWithPadding}";
	}

	/**
	 * Рекурсивно преобразует каталог в массив файлов и подкаталогов.
	 *
	 * @since 173.3.0
	 *
	 * @param   string  $dir         Путь к каталогу.
	 * @param   mixed   ...$ignored  Расширения или элементы для игнорирования.
	 *
	 * @return array<mixed> Дерево каталога.
	 *
	 * @example
	 *     $tree = DataManager::dirToArray($path, 'php', 'twig');
	 */
	public static function dirToArray(string $dir, mixed ...$ignored): array {
		if(count($ignored) === 1 && is_array($ignored[0])) {
			$extensions = $ignored[0];
		} else {
			$extensions = $ignored;
		}

		return self::scanDirectory($dir, $extensions);
	}

	/**
	 * Создаёт каталоги с правами 0755, если они ещё не существуют.
	 *
	 * @since 173.3.0
	 *
	 * @param   string  ...$paths  Пути для создания.
	 *
	 * @return bool true при успехе для всех путей.
	 *
	 * @example
	 *     DataManager::createDir($cacheDir, $configDir);
	 */
	public static function createDir(string ...$paths): bool {
		$permission = 0755;

		foreach($paths as $path) {
			try {
				if(is_dir($path)) {
					continue;
				}

				if(!mkdir($path, $permission, true) && !is_dir($path)) {
					LogGenerator::for('DataManager')->log(
						__('Путь "{path}" не был создан. Вызвано из {caller}.', [
							'{path}'   => $path,
							'{caller}' => LogGenerator::resolveCallerContext([self::class]),
						]),
					);

					return false;
				}
			} catch(Throwable $e) {
				LogGenerator::for('DataManager')->log(
					__('Ошибка: {error}. Вызвано из {caller}.', [
						'{error}'  => $e->getMessage(),
						'{caller}' => LogGenerator::resolveCallerContext([self::class]),
					]),
				);

				return false;
			}
		}

		return true;
	}

	/**
	 * Создаёт каталоги с указанными правами доступа.
	 *
	 * @since 200.4.0
	 *
	 * @param   int     $permission  Права в восьмеричном виде.
	 * @param   string  ...$paths    Пути для создания.
	 *
	 * @return bool true при успехе для всех путей.
	 */
	public static function setPermission(int $permission, string ...$paths): bool {
		foreach($paths as $path) {
			try {
				chmod($path, $permission);
			} catch(Throwable $e) {
				LogGenerator::for('DataManager')->log(
					__('Ошибка: {error}. Вызвано из {caller}.', [
						'{error}'  => $e->getMessage(),
						'{caller}' => LogGenerator::resolveCallerContext([self::class]),
					]),
				);

				return false;
			}
		}

		return true;
	}

	/**
	 * Объединяет несколько сегментов пути в один нормализованный путь.
	 *
	 * @since 173.3.0
	 *
	 * @param   string  ...$paths  Сегменты пути.
	 *
	 * @return string Объединённый путь.
	 *
	 * @example
	 *     $path = DataManager::joinPaths(ROOT_DIR, 'devcraft', 'var/cache');
	 */
	public static function joinPaths(string ...$paths): string {
		$filteredPaths = array_filter($paths, static fn(string $path): bool => $path !== '');

		$correctedPaths = [];

		foreach($filteredPaths as $index => $path) {
			if($index === 0) {
				$correctedPaths[] = $path;
				continue;
			}

			$previous = $correctedPaths[$index - 1];

			if(str_ends_with($previous, DIRECTORY_SEPARATOR) && str_starts_with($path, DIRECTORY_SEPARATOR)) {
				$correctedPaths[$index - 1] = rtrim($previous, DIRECTORY_SEPARATOR);
			} elseif(!str_ends_with($previous, DIRECTORY_SEPARATOR) && !str_starts_with($path, DIRECTORY_SEPARATOR)) {
				$correctedPaths[$index - 1] .= DIRECTORY_SEPARATOR;
			}

			$correctedPaths[] = $path;
		}

		return str_replace(
			[DIRECTORY_SEPARATOR . DIRECTORY_SEPARATOR, '//', '\\\\', '\/'],
			DIRECTORY_SEPARATOR,
			implode(DIRECTORY_SEPARATOR, $correctedPaths),
		);
	}

	/**
	 * Рекурсивно удаляет каталог, кроме защищённых vendor и var/cache.
	 *
	 * @since 173.3.0
	 *
	 * @param   string  $path  Абсолютный путь к каталогу.
	 *
	 * @example
	 *     DataManager::deleteDir($tempDir);
	 */
	public static function deleteDir(string $path): void {
		$root      = rtrim(Paths::root(), DIRECTORY_SEPARATOR);
		$protected = [
			$root . DIRECTORY_SEPARATOR . 'vendor',
			Paths::cache(),
			Paths::config(),
			Paths::templates(),
		];

		foreach($protected as $skip) {
			if($path === $skip || str_starts_with($path, $skip . DIRECTORY_SEPARATOR)) {
				return;
			}
		}

		if(!is_dir($path)) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST,
		);

		foreach($iterator as $fileInfo) {
			if($fileInfo->isFile()) {
				@unlink($fileInfo->getPathname());
			} elseif($fileInfo->isDir()) {
				@rmdir($fileInfo->getPathname());
			}
		}

		@rmdir($path);
	}

	/**
	 * Очищает содержимое канонического cache-каталога (не удаляя сам корень и чужие пути).
	 *
	 * В отличие от {@see deleteDir()}, сюда можно передать Paths::cache() — защита deleteDir
	 * для cache остаётся; инвалидация идёт через этот узкий метод.
	 *
	 * @since 200.4.0
	 *
	 * @param   string  $path  Абсолютный путь внутри или равный Paths::cache().
	 *
	 * @return bool true, если путь допустим и очистка выполнена (или каталога не было).
	 */
	public static function clearCacheContents(string $path): bool {
		$cacheRoot = rtrim(Paths::cache(), DIRECTORY_SEPARATOR);
		$path      = rtrim(self::normalizePath($path) !== '' ? self::normalizePath($path) : $path, DIRECTORY_SEPARATOR);

		if($path === '' || ($path !== $cacheRoot && !str_starts_with($path, $cacheRoot . DIRECTORY_SEPARATOR))) {
			return false;
		}

		if(!is_dir($path)) {
			return true;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST,
		);

		foreach($iterator as $fileInfo) {
			if($fileInfo->isFile() || $fileInfo->isLink()) {
				@unlink($fileInfo->getPathname());
			} elseif($fileInfo->isDir()) {
				@rmdir($fileInfo->getPathname());
			}
		}

		return true;
	}

	/**
	 * Преобразует вложенный массив аргументов в плоский ассоциативный массив.
	 *
	 * @since 173.3.0
	 *
	 * @param   array<mixed>|null  $args  Исходные аргументы или null.
	 *
	 * @return array<mixed> Именованные аргументы без пустых значений.
	 */
	public static function nameArgs(?array $args): array {
		$arr    = $args ?? [];
		$result = [];
		$stack  = [$arr];

		while($stack !== []) {
			$current = array_pop($stack);

			foreach($current as $key => $value) {
				if(is_numeric($key)) {
					if(is_array($value)) {
						$stack[] = $value;
					} else {
						$result[$value] = $value;
					}
				} else {
					$result[$key] = $value;
				}
			}
		}

		return array_filter($result, static fn($value): bool => $value !== NULL && $value !== '');
	}

	/**
	 * Приводит значение к типу через filter_var по имени SQL/PHP-типа.
	 *
	 * @since 173.3.0
	 *
	 * @param   mixed   $value  Исходное значение.
	 * @param   string  $type   Имя типа (int, string, bool и т.д.).
	 *
	 * @return float|bool|int|string Приведённое значение.
	 */
	public static function defType(mixed $value, string $type): float|bool|int|string {
		static $typeMap = [
			'double'  => FILTER_VALIDATE_FLOAT,
			'float'   => FILTER_VALIDATE_FLOAT,
			'boolean' => FILTER_VALIDATE_BOOLEAN,
			'bool'    => FILTER_VALIDATE_BOOLEAN,
			'integer' => FILTER_VALIDATE_INT,
			'int'     => FILTER_VALIDATE_INT,
			'tinyint' => FILTER_VALIDATE_INT,
			'string'  => FILTER_SANITIZE_FULL_SPECIAL_CHARS,
		];

		$filterType = $typeMap[$type] ?? NULL;

		if($filterType) {
			$result = filter_var($value, $filterType);

			return $result === false? (string) $value : $result;
		}

		return (string) $value;
	}

	/**
	 * Формирует SQL-фрагмент сравнения с оператором из префикса значения.
	 *
	 * @since 173.3.0
	 *
	 * @param   mixed  $value  Значение с опциональным префиксом оператора (!, <, >, %).
	 *
	 * @return string Фрагмент « OP value» для SQL.
	 */
	public static function getComparer(mixed $value): string {
		$firstSigns = ['!', '<', '>', '%'];
		$type       = gettype($value);
		$operator   = '=';

		if(is_string($value) && in_array($value[0] ?? '', $firstSigns, true)) {
			$checkSign = match ($value[1] ?? '') {
				'='     => substr($value, 0, 2),
				default => $value[0],
			};

			$value = substr($value, strlen($checkSign));
		} else {
			$checkSign = NULL;
		}

		$operator = match ($checkSign) {
			'!'                  => '<>',
			'<', '>', '<=', '>=' => $checkSign,
			'%'                  => 'LIKE',
			default              => '=',
		};

		if($operator === 'LIKE') {
			$value = '%' . $value . '%';
		}

		$value = self::defType($value, $type);

		return " {$operator} {$value}";
	}

	/**
	 * Сохраняет конфигурацию модуля в JSON-файл.
	 *
	 * @since 180.3.5
	 *
	 * @param   string                $codename    Имя конфигурации (имя файла без .json).
	 * @param   array<string, mixed>  $config      Данные конфигурации.
	 * @param   string|null           $configPath  Каталог конфигурации или null для Paths::config().
	 *
	 * @return bool true при успешной атомарной записи.
	 *
	 * @example
	 *     DataManager::saveConfig('app', $settings);
	 */
	public static function saveConfig(string $codename, array $config, ?string $configPath = NULL): bool {
		$configPath   = $configPath ?? Paths::config();
		$jsonFilePath = self::normalizePath($configPath . DIRECTORY_SEPARATOR . $codename . '.json');

		try {
			$json = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		} catch(JsonException) {
			@error_log('[DevCraft] DataManager::saveConfig: JSON encode failed for ' . $codename);

			return false;
		}

		$dir = dirname($jsonFilePath);

		if(!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
			@error_log('[DevCraft] DataManager::saveConfig: cannot create dir ' . $dir);

			return false;
		}

		$tmp = $jsonFilePath . '.tmp.' . bin2hex(random_bytes(4));

		if(@file_put_contents($tmp, $json, LOCK_EX) === false) {
			@unlink($tmp);
			@error_log('[DevCraft] DataManager::saveConfig: write failed for ' . $codename);

			return false;
		}

		if(!@rename($tmp, $jsonFilePath)) {
			@unlink($tmp);
			@error_log('[DevCraft] DataManager::saveConfig: rename failed for ' . $codename);

			return false;
		}

		return true;
	}

	/**
	 * Накладывает патч на JSON-конфиг модуля и сохраняет результат.
	 *
	 * Читает текущий файл (или пустой массив), сливает ключи патча поверх,
	 * пишет через {@see saveConfig()}. Полная замена конфига — через saveConfig.
	 *
	 * @since 200.4.2
	 *
	 * @param   string                $codename    Имя конфигурации (имя файла без .json).
	 * @param   array<string, mixed>  $patch       Ключи для слияния поверх диска.
	 * @param   string|null           $configPath  Каталог конфигурации или null для Paths::config().
	 *
	 * @return bool true при успешной атомарной записи.
	 *
	 * @example
	 *     DataManager::updateConfig('app', ['flag' => true]);
	 */
	public static function updateConfig(string $codename, array $patch, ?string $configPath = NULL): bool {
		$configPath   = $configPath ?? Paths::config();
		$jsonFilePath = self::normalizePath($configPath . DIRECTORY_SEPARATOR . $codename . '.json');
		$lockPath     = ($jsonFilePath !== ''? $jsonFilePath : ($configPath . DIRECTORY_SEPARATOR . $codename . '.json'))
			. '.lock';
		$lock         = @fopen($lockPath, 'c+');

		if($lock === false || !flock($lock, LOCK_EX)) {
			if(is_resource($lock)) {
				fclose($lock);
			}

			@error_log('[DevCraft] DataManager::updateConfig: lock failed for ' . $codename);

			return false;
		}

		try {
			if($jsonFilePath !== '' && is_file($jsonFilePath)) {
				try {
					$disk = self::loadJsonConfig($jsonFilePath);
				} catch(JsonException) {
					@error_log('[DevCraft] DataManager::updateConfig: invalid JSON, refuse patch for ' . $codename);

					return false;
				}
			} else {
				$disk = self::getConfig($codename, $configPath);
			}

			return self::saveConfig($codename, array_merge($disk, $patch), $configPath);
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	/**
	 * Загружает конфигурацию из JSON или мигрирует legacy PHP-конфиг DLE.
	 *
	 * @since 173.3.0
	 *
	 * @param   string       $codename  Имя конфигурации.
	 * @param   string|null  $path      Каталог JSON или null.
	 * @param   string|null  $confName  Имя legacy PHP-конфига для миграции.
	 *
	 * @return array<string, mixed> Ассоциативный массив настроек.
	 *
	 * @example
	 *     $settings = DataManager::getConfig('app');
	 */
	public static function getConfig(string $codename, ?string $path = NULL, ?string $confName = NULL): array {
		$configPath   = $path ?? Paths::config();
		$jsonFilePath = $configPath . DIRECTORY_SEPARATOR . $codename . '.json';

		if(is_file($jsonFilePath)) {
			try {
				return self::loadJsonConfig($jsonFilePath);
			} catch(JsonException) {
				// F05: без __() / LogGenerator — иначе рекурсия через DevCraftConfig::raw()
				@error_log('[DevCraft] DataManager::getConfig: invalid JSON in ' . $jsonFilePath);

				return [];
			}
		}

		return $confName !== NULL && $confName !== ''
			? self::migrateOldConfig($codename, $confName, $configPath)
			: [];
	}

	/**
	 * Нормализует путь относительно ROOT_DIR и realpath.
	 *
	 * @since 173.3.0
	 *
	 * @param   string  $path  Исходный путь.
	 *
	 * @return string Абсолютный нормализованный путь или пустая строка при ошибке.
	 *
	 * @example
	 *     $safe = DataManager::normalizePath($userPath);
	 */
	public static function normalizePath(string $path): string {
		$path = preg_replace('#[\0\\\\]+#', DIRECTORY_SEPARATOR, trim($path)) ?? '';

		if(preg_match('#\p{C}+#u', $path)) {
			return '';
		}

		$rootDir       = rtrim(ROOT_DIR, DIRECTORY_SEPARATOR);
		$path          = str_replace($rootDir, '', $path);
		$pathParts     = explode(DIRECTORY_SEPARATOR, $path);
		$filteredParts = array_filter(
			$pathParts,
			static fn(string $part): bool => $part !== '.' && $part !== '..' && $part !== '',
		);

		$normalizedPath = implode(DIRECTORY_SEPARATOR, $filteredParts);

		if(str_starts_with($normalizedPath, $rootDir)) {
			$normalizedPath = substr($normalizedPath, strlen($rootDir));
		}

		if(PHP_OS_FAMILY === 'Linux' && $normalizedPath !== '' && !str_starts_with($normalizedPath, '/')) {
			$normalizedPath = DIRECTORY_SEPARATOR . $normalizedPath;
		}

		if(!str_contains($rootDir, $normalizedPath)) {
			$normalizedPath = self::joinPaths($rootDir, $normalizedPath);
		}

		$normalizedPath = str_replace(['\\\\', '//', '\/'], ['\\', '/', DIRECTORY_SEPARATOR], $normalizedPath);
		$realPath       = realpath($normalizedPath);

		return $realPath !== false? $realPath : $normalizedPath;
	}

	/**
	 * Возвращает префикс таблиц DLE (константа PREFIX).
	 *
	 * @since 173.3.0
	 *
	 * @return string Значение PREFIX или пустая строка.
	 *
	 * @example
	 *     $prefix = DataManager::getPrefix();
	 */
	public static function getPrefix(): string {
		return defined('PREFIX')? PREFIX : '';
	}

	/**
	 * Возвращает префикс пользовательских таблиц DLE (USERPREFIX).
	 *
	 * @since 173.3.0
	 *
	 * @return string Значение USERPREFIX или пустая строка.
	 *
	 * @example
	 *     $userPrefix = DataManager::getUserPrefix();
	 */
	public static function getUserPrefix(): string {
		return defined('USERPREFIX')? USERPREFIX : '';
	}

	/**
	 * Транслитерирует строку в латинский идентификатор с подчёркиваниями.
	 *
	 * @since 173.3.0
	 *
	 * @param   string  $input      Исходная строка.
	 * @param   bool    $lowercase  Приводить результат к нижнему регистру.
	 *
	 * @return string Транслитерированная строка.
	 *
	 * @example
	 *     $slug = DataManager::toTranslit('Пример текста');
	 */
	public static function toTranslit(string $input, bool $lowercase = true): string {
		$transliterator = class_exists(\Transliterator::class, false)
			? \Transliterator::create('Any-Latin; Latin-ASCII')
			: NULL;

		$input = (string) filter_var($input, FILTER_SANITIZE_FULL_SPECIAL_CHARS);

		if($transliterator) {
			$transliterated = $transliterator->transliterate($input);
		} elseif(function_exists('totranslit')) {
			$transliterated = totranslit($input);
		} else {
			$transliterated = $input;
		}

		// Разрешены `_` и `-` (latin-код модуля / code: dle_connections).
		$filtered    = preg_replace('/[^a-zA-Z0-9\.\+\s_\-]/', '', (string) $transliterated) ?? '';
		$underscored = preg_replace('/\s+/', '_', $filtered) ?? '';

		if($lowercase) {
			$underscored = strtolower($underscored);
		}

		return $underscored;
	}

	/**
	 * Рекурсивно санитизирует массив ввода через filter_var.
	 *
	 * @since 173.3.0
	 *
	 * @param   mixed       $input  Входные данные.
	 * @param   array|null  $flags  Флаги filter_var или null.
	 *
	 * @return mixed Санитизированный массив или скаляр, null при пустом вводе.
	 *
	 * @example
	 *     $clean = DataManager::sanitizeArrayInput($_GET['filter_rules'], [FILTER_SANITIZE_FULL_SPECIAL_CHARS]);
	 */
	public static function sanitizeArrayInput(mixed $input = NULL, ?array $flags = NULL): mixed {
		if($input === NULL || $input === [] || $input === '') {
			return NULL;
		}

		if(is_array($input)) {
			return array_filter(
				array_map(
					static fn($value) => is_array($value)
						? self::sanitizeArrayInput($value, $flags)
						: self::sanitizeInput($value, $flags),
					$input,
				),
				static fn(mixed $value): bool => $value !== NULL && $value !== '',
			);
		}

		return self::sanitizeInput($input, $flags);
	}

	/**
	 * Санитизирует скалярное значение через один или несколько filter_var.
	 *
	 * @since 173.3.0
	 *
	 * @param   mixed       $value  Сырое значение.
	 * @param   array|null  $flags  Цепочка флагов filter_var.
	 *
	 * @return string|null Строка или null при неудачной фильтрации.
	 */
	public static function sanitizeInput(mixed $value = NULL, ?array $flags = NULL): ?string {
		if($flags) {
			foreach($flags as $flag) {
				$filtered = filter_var($value, $flag);

				if($filtered === false) {
					return NULL;
				}

				$value = $filtered;
			}
		}

		if($value === NULL || $value === false) {
			return NULL;
		}

		return (string) $value;
	}

	/**
	 * Создаёт lock-файл обновлений с меткой времени.
	 *
	 * @since 173.3.0
	 *
	 * @param   string  $path  Путь к lock-файлу.
	 *
	 * @example
	 *     DataManager::createLockFile($lockPath);
	 */
	public static function createLockFile(string $path): void {
		global $_TIME;
		if(file_exists($path)) {
			return;
		}

		$lockTimestamp = $_TIME ?? (string) time();

		if(!touch($path)) {
			LogGenerator::for('DataManager')->log(
				__('Не удалось сохранить файл блокировки обновлений: {path}', ['{path}' => $path]),
			);
		}

		if(!self::setPermission(0666, $path)) {
			LogGenerator::for('DataManager')->log(
				__('Не удалось выставить права на запись файла блокировки обновлений: {path}', ['{path}' => $path]),
			);
		}

		if(!file_put_contents($path, $lockTimestamp, LOCK_EX)) {
			LogGenerator::for('DataManager')->log(
				__('Не удалось обновить содержимое файла блокировки обновлений: {path}', ['{path}' => $path]),
			);
		}
	}

	/**
	 * Нормализует относительный URL админки DLE с дополнительными query-параметрами.
	 *
	 * @since 173.3.0
	 *
	 * @global array<string, mixed>    $config           Глобальная конфигурация DLE.
	 *
	 * @param   array<string, string>  $additionalQuery  Дополнительные параметры.
	 *
	 * @param   string                 $url              Исходный URL или query.
	 *
	 * @return string Полный URL админки с query.
	 *
	 * @example
	 *     $url = DataManager::normalizeUrl('?mod=devcraft', ['action' => 'logs']);
	 */
	public static function normalizeUrl(string $url, array $additionalQuery = []): string {
		global $config;

		$url     = trim($url);
		$urlInfo = parse_url($url)? : [];

		if(isset($urlInfo['scheme']) || str_starts_with($url, '//')) {
			return $url;
		}

		$baseUrl = isset($urlInfo['path']) || empty($urlInfo['host'])
			? ($config['http_home_url'] ?? '/') . ($config['admin_path'] ?? 'admin.php')
			: "{$urlInfo['scheme']}://{$urlInfo['host']}";

		$query = [];

		if(!empty($urlInfo['query'])) {
			parse_str($urlInfo['query'], $query);
		}

		$mergedQuery = array_filter(array_merge($query, $additionalQuery));

		return $baseUrl . '?' . http_build_query($mergedQuery);
	}

	/**
	 * Загружает JSON-конфигурацию из файла без HTML-экранирования (сырые типы).
	 *
	 * @since 173.3.0
	 *
	 * @param   string  $filePath  Путь к .json файлу.
	 *
	 * @return array<string, mixed> Декодированный массив.
	 */
	private static function loadJsonConfig(string $filePath): array {
		$jsonData = json_decode(
			(string) file_get_contents($filePath),
			true,
			512,
			JSON_THROW_ON_ERROR,
		);

		return is_array($jsonData) ? $jsonData : [];
	}

	/**
	 * Мигрирует legacy PHP-конфиг DLE в JSON и удаляет старый файл.
	 *
	 * @since 173.3.0
	 *
	 * @param   string  $codename    Имя конфигурации DevCraft.
	 * @param   string  $confName    Имя переменной legacy-конфига.
	 * @param   string  $configPath  Каталог для JSON.
	 *
	 * @return array<string, mixed> Загруженные настройки.
	 */
	private static function migrateOldConfig(string $codename, string $confName, string $configPath): array {
		if(!defined('ENGINE_DIR')) {
			return [];
		}

		$oldConfigPath = ENGINE_DIR . '/data/' . $confName . '.php';

		if(!is_file($oldConfigPath)) {
			return [];
		}

		$checkPath = class_exists('DLEPlugins', false)
			? DLEPlugins::Check($oldConfigPath)
			: $oldConfigPath;

		$oldFileContent = file_get_contents($checkPath);

		if($oldFileContent === false || $oldFileContent === '') {
			LogGenerator::for('DataManager')->log(
				__('Невозможно загрузить старый файл конфигурации: {file}', ['{file}' => $oldConfigPath]),
			);

			return [];
		}

		$updatedContent = str_replace("\${$confName} = ", 'return ', $oldFileContent);
		file_put_contents($oldConfigPath, $updatedContent, LOCK_EX);

		/** Загружает legacy PHP-конфиг после преобразования в return-массив. */
		/** @var mixed $settings */
		$settings = require $checkPath;

		if(!is_array($settings)) {
			LogGenerator::for('DataManager')->log(
				__('Не верный формат конфигурации: {file}', ['{file}' => $oldConfigPath]),
			);

			return [];
		}

		$jsonFilePath = $configPath . DIRECTORY_SEPARATOR . $codename . '.json';

		file_put_contents(
			$jsonFilePath,
			json_encode($settings, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
			LOCK_EX,
		);

		if(!@unlink($oldConfigPath)) {
			LogGenerator::for('DataManager')->log(
				__('Не удалось удалить старый файл конфигурации: {file}', ['{file}' => $oldConfigPath]),
			);
		}

		return $settings;
	}

	/**
	 * Рекурсивно сканирует каталог в массив (внутренний метод dirToArray).
	 *
	 * @since 173.3.0
	 *
	 * @param   string        $dir                Путь к каталогу.
	 * @param   array<mixed>  $ignoredExtensions  Игнорируемые имена и расширения.
	 *
	 * @return array<mixed> Дерево каталога.
	 */
	private static function scanDirectory(string $dir, array $ignoredExtensions = []): array {
		$defaultIgnored = ['.', '..', '.htaccess'];
		$ignoredItems   = array_merge($defaultIgnored, $ignoredExtensions);

		$resolvedDir = $dir;

		if(defined('ENGINE_DIR') && defined('ROOT_DIR')) {
			$resolvedDir = str_replace(
				ENGINE_DIR,
				ROOT_DIR . DIRECTORY_SEPARATOR . 'engine',
				$dir,
			);
		}

		if(!is_dir($resolvedDir)) {
			return [];
		}

		$filesAndDirs = scandir($resolvedDir, SCANDIR_SORT_NONE);

		if($filesAndDirs === false) {
			return [];
		}

		$result = [];

		foreach($filesAndDirs as $item) {
			if(in_array($item, $ignoredItems, true)) {
				continue;
			}

			$itemPath = $resolvedDir . DIRECTORY_SEPARATOR . $item;

			if(is_dir($itemPath)) {
				$result[$item] = self::scanDirectory($itemPath, $ignoredExtensions);
			} else {
				$result[] = $item;
			}
		}

		return $result;
	}

}
