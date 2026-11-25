<?php
//===============================================================
// Файл: Registry.php                                           =
// Путь: devcraft/src/classes/Module/Registry.php               =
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

namespace DevCraft\Core\Module;

use DLEPlugins;
use DevCraft\Types\ModuleManifest;
use DevCraft\Core\Support\DataManager;
use DevCraft\Core\Logging\LogGenerator;
use DevCraft\Core\Exception\JsonResponseException;

/**
 * Реестр модулей DevCraft и фабрика контекстов плагинов.
 *
 * Сканирует каталог DEVCRAFT_MODULES, загружает manifest.php
 * и предоставляет доступ к PluginContext и метаданным ModuleManifest.
 *
 * @package    DevCraft
 * @since      200.4.0
 * @subpackage Core.Module
 */
final class Registry {

	/**
	 * Контексты модулей в рамках одного запроса (ключ = каталог + mod + extends).
	 *
	 * @var array<string, PluginContext|null>
	 */
	private array $contextCache = [];

	/**
	 * Возвращает карту активных модулей, индексированную по идентификатору mod.
	 *
	 * @since 200.4.0
	 *
	 * @return array<string, ModuleManifest> Метаданные модулей с валидным манифестом.
	 * @example
	 *        $modules = Application::instance()->registry()->modules();
	 *
	 */
	public function modules(): array {
		return DataManager::readManifest();
	}

	/**
	 * Возвращает метаданные одного модуля по идентификатору mod.
	 *
	 * @since 200.4.0
	 *
	 * @param   string  $module_id  Идентификатор модуля из manifest.php.
	 *
	 * @return ModuleManifest|null Данные модуля или null, если модуль не найден.
	 * @example
	 *        $admin = Application::instance()->registry()->module('devcraft');
	 *
	 */
	public function module(string $module_id): ?ModuleManifest {
		try {
			return DataManager::getManifest($module_id);
		} catch(JsonResponseException) {
			return NULL;
		}
	}

	/**
	 * Возвращает FQCN класса страницы для action модуля.
	 *
	 * При отсутствии action для запрошенного действия использует defaultAction модуля.
	 *
	 * @since 200.4.0
	 *
	 * @param   string  $module_id  Идентификатор модуля (mod).
	 * @param   string  $action     Имя action из URL админки.
	 *
	 * @return string|null FQCN класса страницы или null.
	 * @example
	 *        $class = Application::instance()->registry()->page_class('devcraft', 'settings');
	 *
	 */
	public function page_class(string $module_id, string $action): ?string {
		$context = $this->forMod($module_id);

		if($context === NULL) {
			return NULL;
		}

		return $context->pageClass($action) ?? $context->pageClass($context->defaultAction() ?? 'dashboard');
	}

	/**
	 * Ищет контекст плагина по идентификатору mod среди всех каталогов модулей.
	 *
	 * @since 200.4.0
	 *
	 * @param   string  $mod  Идентификатор модуля из manifest.php.
	 *
	 * @return PluginContext|null Контекст плагина или null.
	 * @example
	 *        $plugin = Application::instance()->registry()->forMod('devcraft');
	 *
	 */
	public function forMod(string $mod): ?PluginContext {
		if($mod === '') {
			return NULL;
		}

		$manifests = DataManager::readManifest();

		if(!isset($manifests[$mod])) {
			foreach($manifests as $candidate) {
				if($candidate->code === $mod) {
					$dirName = basename(rtrim($candidate->path, '/\\'));

					return $this->forModuleDir($dirName, $candidate->id);
				}
			}

			return NULL;
		}

		$manifest = $manifests[$mod];
		$dirName  = basename(rtrim($manifest->path, '/\\'));

		return $this->forModuleDir($dirName, $mod);
	}

	/**
	 * Хост-модуль (после встраивания сателлитов), у которого есть это action.
	 *
	 * Нужен, когда URL открыли с чужим `mod` (например `devcraft` вместо `notifications`).
	 *
	 * @since 200.4.2
	 */
	public function hostForAction(string $action): ?PluginContext {
		if($action === '') {
			return NULL;
		}

		foreach($this->modules() as $modId => $manifest) {
			if($manifest->extends !== NULL && $manifest->extends !== '') {
				continue;
			}

			$context = $this->forMod((string) $modId);

			if($context !== NULL && $context->pageClass($action) !== NULL) {
				return $context;
			}
		}

		return NULL;
	}

	/**
	 * Контексты модулей с extends === $hostMod (без повторного enrich).
	 *
	 * @return list<PluginContext>
	 */
	public function extensionsOf(string $hostMod): array {
		if($hostMod === '') {
			return [];
		}

		$list = [];

		foreach($this->listModuleDirectories() as $dirName) {
			$context = $this->forModuleDir($dirName, NULL, false);

			if($context === NULL) {
				continue;
			}

			$extends = $context->moduleData()->extends;

			if($extends === NULL || $extends !== $hostMod) {
				continue;
			}

			$list[] = $context;
		}

		return $list;
	}

	/**
	 * Загружает контекст плагина по имени каталога модуля.
	 *
	 * @since 200.4.0
	 *
	 * @param   string       $moduleDir         Имя каталога относительно DEVCRAFT_MODULES.
	 * @param   string|null  $modOverride       Переопределение mod из манифеста (необязательно).
	 * @param   bool         $applyExtensions   Подмешать сателлиты с extends на этот mod.
	 *
	 * @return PluginContext|null Контекст плагина или null при ошибке загрузки.
	 * @example
	 *        $plugin = Application::instance()->registry()->forModuleDir('Admin', 'devcraft');
	 *
	 */
	public function forModuleDir(string $moduleDir, ?string $modOverride = NULL, bool $applyExtensions = true): ?PluginContext {
		$moduleDir = trim($moduleDir, '/\\');

		if($moduleDir === '' || str_contains($moduleDir, '..')) {
			return NULL;
		}

		$cacheKey = $moduleDir . "\0" . ($modOverride ?? '') . "\0" . ($applyExtensions ? '1' : '0');

		if(array_key_exists($cacheKey, $this->contextCache)) {
			return $this->contextCache[$cacheKey];
		}

		$path = DataManager::normalizePath(DEVCRAFT_MODULES . '/' . $moduleDir);

		if(!is_dir($path)) {
			return $this->contextCache[$cacheKey] = NULL;
		}

		$manifestFile = $path . '/manifest.php';

		if(!is_file($manifestFile)) {
			return $this->contextCache[$cacheKey] = NULL;
		}

		try {
			/** Подключает manifest.php модуля DevCraft. */
			$loaded = require DLEPlugins::Check($manifestFile);

			if(!$loaded instanceof ModuleManifest && !is_array($loaded)) {
				return $this->contextCache[$cacheKey] = NULL;
			}

			$manifestMod = $loaded instanceof ModuleManifest
				? $loaded->id
				: (string) ($loaded['mod'] ?? '');
			$effectiveMod = $modOverride ?? $manifestMod;

			if($effectiveMod === '') {
				return $this->contextCache[$cacheKey] = NULL;
			}

			$manifest = ModuleManifest::fromLoaded($effectiveMod, $loaded, $path);
			$context  = new PluginContext($effectiveMod, $manifest, $path);

			// В кэш до enrich: иначе recursive extensionsOf снова создаёт тот же host.
			$this->contextCache[$cacheKey] = $context;

			if($applyExtensions && ($manifest->extends === NULL || $manifest->extends === '')) {
				ModuleExtensionMerger::enrich($context, $this);
			}

			return $context;
		} catch(\Throwable $throwable) {
			LogGenerator::for(Registry::class)->log($throwable->getMessage());

			return $this->contextCache[$cacheKey] = NULL;
		}
	}

	/**
	 * Возвращает отсортированный список имён каталогов модулей с manifest.php.
	 *
	 * @since 200.4.0
	 *
	 * @return string[] Имена подкаталогов DEVCRAFT_MODULES.
	 */
	private function listModuleDirectories(): array {
		if(!is_dir(DEVCRAFT_MODULES)) {
			return [];
		}

		$entries = scandir(DEVCRAFT_MODULES);

		if($entries === false) {
			return [];
		}

		$directories = [];

		foreach($entries as $entry) {
			if($entry === '.' || $entry === '..') {
				continue;
			}

			$path = DEVCRAFT_MODULES . '/' . $entry;

			if(!is_dir($path)) {
				continue;
			}

			if(!is_file($path . '/manifest.php')) {
				continue;
			}

			$directories[] = $entry;
		}

		sort($directories);

		return $directories;
	}

}
