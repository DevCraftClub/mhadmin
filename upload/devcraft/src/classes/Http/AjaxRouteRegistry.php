<?php
//===============================================================
// Файл: AjaxRouteRegistry.php                                  =
// Путь: devcraft/src/classes/Http/AjaxRouteRegistry.php        =
// ==============================================================
// Автор: Maxim Harder <dev@devcraft.club> © 2024 - 2026        =
//===============================================================

declare(strict_types=1);

namespace DevCraft\Core\Http;

use DevCraft\Core\Logging\LogGenerator;
use DevCraft\Core\Module\PluginContext;

/**
 * Реестр AJAX-маршрутов: mod → стадия (admin|public|mod) → method → обработчик.
 *
 * Стадии — уровень доступа, не имя модуля. Маршруты разных плагинов не смешиваются.
 *
 * @package    DevCraft
 * @since      200.4.0
 * @subpackage Core.Http
 */
final class AjaxRouteRegistry {

	/**
	 * Допустимые стадии доступа (controller в запросе).
	 *
	 * @since 200.4.3
	 */
	public const STAGES = ['admin', 'public', 'mod'];

	/**
	 * Карта: mod → controller → method → FQCN обработчика.
	 *
	 * @since 200.4.3
	 *
	 * @var array<string, array<string, array<string, class-string>>>
	 */
	private array $routes = [];

	/**
	 * Флаги allow_guest: mod → controller → method → bool.
	 *
	 * @var array<string, array<string, array<string, bool>>>
	 */
	private array $guestFlags = [];

	/**
	 * Регистрирует обработчик для mod + стадия + method.
	 *
	 * @since 200.4.3
	 *
	 * @param   string  $mod           Идентификатор плагина (как в URL `mod=`).
	 * @param   string  $controller    Стадия доступа: admin|public|mod.
	 * @param   string  $method        Имя метода.
	 * @param   string  $handlerClass  FQCN класса-обработчика.
	 * @param   bool    $allowGuest    Гостевой вызов (обычно только public).
	 *
	 * @example
	 *     $registry->register('devcraft', 'admin', 'saveSettings', SaveSettingsHandler::class);
	 */
	public function register(
		string $mod,
		string $controller,
		string $method,
		string $handlerClass,
		bool $allowGuest = false,
	): void {
		if(!in_array($controller, self::STAGES, true)) {
			LogGenerator::for(AjaxRouteRegistry::class)->log([
				'error'      => __('Неизвестная стадия AJAX: {controller}', ['{controller}' => $controller]),
				'mod'        => $mod,
				'controller' => $controller,
				'method'     => $method,
			]);

			return;
		}

		$this->routes[$mod][$controller][$method]     = $handlerClass;
		$this->guestFlags[$mod][$controller][$method] = $allowGuest;

		LogGenerator::for(AjaxRouteRegistry::class)->debug(__('Регистрирую {method} для {mod}/{controller}', [
			'{method}'     => $method,
			'{mod}'        => $mod,
			'{controller}' => $controller,
		]), [
			'mod'        => $mod,
			'controller' => $controller,
			'method'     => $method,
			'handler'    => $handlerClass,
			'allowGuest' => $allowGuest,
		]);
	}

	/**
	 * Возвращает FQCN обработчика для mod + стадия + method.
	 *
	 * @since 200.4.3
	 *
	 * @param   string  $mod         Идентификатор плагина.
	 * @param   string  $controller  Стадия доступа.
	 * @param   string  $method      Имя метода.
	 *
	 * @return class-string|null FQCN или null, если маршрут не найден.
	 *
	 * @example
	 *     $class = $registry->resolve('devcraft', 'admin', 'saveSettings');
	 */
	public function resolve(string $mod, string $controller, string $method): ?string {
		LogGenerator::for(AjaxRouteRegistry::class)->debug(__('Запрашиваю {method} у {mod}/{controller}', [
			'{method}'     => $method,
			'{mod}'        => $mod,
			'{controller}' => $controller,
		]), [
			'mod'        => $mod,
			'controller' => $controller,
			'method'     => $method,
		]);

		return $this->routes[$mod][$controller][$method] ?? NULL;
	}

	/**
	 * Проверяет, разрешён ли гостевой вызов для маршрута.
	 *
	 * @param   string  $mod         Идентификатор плагина.
	 * @param   string  $controller  Стадия доступа.
	 * @param   string  $method      Имя метода.
	 */
	public function allowsGuest(string $mod, string $controller, string $method): bool {
		return $this->guestFlags[$mod][$controller][$method] ?? false;
	}

	/**
	 * Загружает маршруты одного плагина из manifest (только его `mod`).
	 *
	 * @since 200.4.0
	 *
	 * @param   PluginContext  $context  Контекст плагина с AJAX-методами.
	 *
	 * @example
	 *     $registry->loadFromManifest($pluginContext);
	 */
	public function loadFromManifest(PluginContext $context): void {
		$mod        = $context->mod();
		$controller = $context->ajaxController();

		foreach($context->ajaxMethods() as $method => $handler) {
			$this->register($mod, $controller, $method, $handler);
		}

		foreach($context->ajaxPublicMethods() as $method => $meta) {
			$this->register($mod, 'public', $method, $meta['handler'], (bool) $meta['allow_guest']);
		}
	}

}
