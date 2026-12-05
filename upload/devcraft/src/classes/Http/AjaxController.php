<?php
//===============================================================
// Файл: AjaxController.php                                     =
// Путь: devcraft/src/classes/Http/AjaxController.php           =
// ==============================================================
// Автор: Maxim Harder <dev@devcraft.club> © 2024 - 2026        =
//===============================================================

declare(strict_types=1);

namespace DevCraft\Core\Http;

use DevCraft\Core\Application;
use DevCraft\Core\Admin\AdminErrorRenderer;
use DevCraft\Core\I18n\Translation;
use DevCraft\Core\Interfaces\ResponseInterface;
use DevCraft\Core\Interfaces\AjaxHandlerInterface;
use DevCraft\Core\Exception\JsonResponseException;
use DevCraft\Core\Logging\LogGenerator;
use DevCraft\Core\Debug\DebugHooks;
use DevCraft\Core\Http\Attribute\AccessRole;
use DevCraft\Core\Http\Attribute\RequiresSuperAdmin;
use DevCraft\Core\Support\AdminAccess;
use DevCraft\Core\Support\ExceptionDetailFormatter;
use ReflectionClass;

/**
 * Диспетчер AJAX-запросов DevCraft: аутентификация, маршрутизация, ответ.
 *
 * @package    DevCraft
 * @since      200.4.0
 * @subpackage Core.Http
 */
final class AjaxController {

	private ?AjaxRequest $currentRequest = NULL;

	/**
	 * Обрабатывает текущий AJAX-запрос и отправляет ответ (JSON или файл).
	 *
	 * @since 200.4.0
	 *
	 * @global string $dle_login_hash Хеш сессии DLE для CSRF-проверки.
	 * @global bool   $is_loged_in    Флаг авторизации администратора DLE.
	 * @global bool   $is_logged      Флаг авторизации участника сайта.
	 *
	 * @example
	 *     (new AjaxController())->run();
	 */
	public function run(): void {
		global $dle_login_hash, $is_loged_in, $is_logged;

		$mark = static function (string $name): void {
			$t0                                = $GLOBALS['__dc_ajax_t0'] ?? hrtime(TRUE);
			$GLOBALS['__dc_ajax_marks'][$name] = round((hrtime(TRUE) - $t0) / 1e6, 2);
		};

		Translation::setTranslator();
		$mark('translator');

		$request              = AjaxRequest::fromGlobals();
		$this->currentRequest = $request;
		$isPublic             = $request->controller === 'public';

		$plugin = Application::instance()->registry()->forMod($request->mod);

		if ($plugin === NULL) {
			$this->sendTimed(JsonResponse::fail(
				__('Ошибка'),
				__('Неизвестный модуль'),
				'unknown_module',
				404,
			),
				$mark);

			return;
		}

		$registry = new AjaxRouteRegistry();
		$registry->loadFromManifest($plugin);
		$mark('registry');

		$handlerClass = $registry->resolve($request->mod, $request->controller, $request->method);

		if (
			$handlerClass === NULL
			|| !class_exists($handlerClass)
			|| !is_subclass_of($handlerClass, AjaxHandlerInterface::class)
		) {
			LogGenerator::for('DevCraft')->log([
				'error'        => __('Неизвестный AJAX-метод: {method} (mod={mod}, controller={controller})', [
					'{method}'     => $request->method,
					'{mod}'        => $request->mod,
					'{controller}' => $request->controller,
				]),
				'handlerClass' => $handlerClass,
				'plugin'       => $plugin,
				'mod'          => $request->mod,
				'controller'   => $request->controller,
				'method'       => $request->method,
			]);
			$this->sendTimed(JsonResponse::fail(
				__('Ошибка'),
				__('Неизвестный AJAX-метод: {method} (mod={mod}, controller={controller})', [
					'{method}'     => $request->method,
					'{mod}'        => $request->mod,
					'{controller}' => $request->controller,
				]),
				'unknown_method',
				404,
			),
				$mark);

			return;
		}

		// AccessRole = ACL; стадии URL — маршрутизация.
		// Без атрибута: public→guest, admin/mod→admin. CSRF/вход без сессии — только public+guest.
		// allow_guest на public остаётся совместимостью на переходный срок.
		$reflection       = new ReflectionClass($handlerClass);
		$accessRole       = AccessRoleGate::roleForHandler($reflection, $request->controller);
		$legacyAllowGuest = $isPublic && $registry->allowsGuest($request->mod, $request->controller, $request->method);
		$allowGuest       = $isPublic && ($accessRole === AccessRole::GUEST || $legacyAllowGuest);
		$requestHash      = (string) ($_REQUEST['user_hash'] ?? '');

		if (!$allowGuest) {
			if ($requestHash === '' || !isset($dle_login_hash) || !hash_equals((string) $dle_login_hash, $requestHash)) {
				LogGenerator::for('DevCraft')->log([
					'error'      => __('Недопустимый хеш сессии'),
					'mod'        => $request->mod,
					'controller' => $request->controller,
					'method'     => $request->method,
				]);
				// Полный хеш только для вошедшего: клиент подтянет и повторит. Гостю токен не отдаём.
				$this->sendTimed(JsonResponse::fail(
					__('Ошибка'),
					__('Недопустимый хеш сессии'),
					'auth_failed',
					403,
				),
					$mark);

				return;
			}
		}

		$mark('auth_ok');

		if (!$allowGuest && !$isPublic && empty($is_loged_in)) {
			$this->sendTimed(JsonResponse::fail(
				__('Ошибка'),
				__('Требуется аутентификация'),
				'auth_failed',
				403,
			),
				$mark);

			return;
		}

		if (!$allowGuest && !$isPublic && !AdminAccess::allowsAjaxMod($request->mod)) {
			$this->sendTimed(JsonResponse::fail(
				__('Ошибка'),
				__('Недостаточно прав'),
				'forbidden',
				403,
			),
				$mark);

			return;
		}

		$mark('access_ok');

		// Сбор SQL/таймингов для `_dc_debug` (те же гейты, что у панели на странице).
		// Public AJAX с формы новости (ParserKit fill) тоже нужен снимок — иначе консоль пустая.
		if ($isPublic) {
			DebugHooks::boot(!empty($is_loged_in) ? 'admin' : 'public');
		} else {
			DebugHooks::boot('admin');
		}
		DebugHooks::mark('ajax_access_ok');

		if (!$allowGuest && $isPublic && empty($is_logged)) {
			$this->sendTimed(JsonResponse::fail(
				__('Ошибка'),
				__('Требуется авторизация на сайте'),
				'auth_failed',
				403,
			),
				$mark);

			return;
		}

		// Стадия `mod` — только группа DLE 1 (зарезервировано под будущие маршруты).
		if ($request->controller === 'mod' && !AdminAccess::isSuperAdmin()) {
			$this->sendTimed(JsonResponse::fail(
				__('Ошибка'),
				__('Недостаточно прав'),
				'forbidden',
				403,
			),
				$mark);

			return;
		}

		if ($reflection->getAttributes(RequiresSuperAdmin::class) !== [] && !AdminAccess::isSuperAdmin()) {
			$this->sendTimed(JsonResponse::fail(
				__('Ошибка'),
				__('Недостаточно прав'),
				'forbidden',
				403,
			),
				$mark);

			return;
		}

		if (!AccessRoleGate::allows($accessRole, $request->controller)) {
			$this->sendTimed(JsonResponse::fail(
				__('Ошибка'),
				__('Недостаточно прав'),
				'forbidden',
				403,
			),
				$mark);

			return;
		}

		$handler = new $handlerClass();

		try {
			$response = $handler->handle($request);
			$mark('handler');

			if ($response instanceof ResponseInterface) {
				$this->sendTimed($response, $mark);

				return;
			}
		} catch (JsonResponseException $e) {
			$mark('handler_fail');
			LogGenerator::for('DevCraft')->log([
				'error'        => $e->getMessage(),
				'handlerClass' => $handlerClass,
				'plugin'       => $plugin,
				'mod'          => $request->mod,
				'controller'   => $request->controller,
				'method'       => $request->method,
			]);
			$this->sendTimed($e->response(), $mark);

			return;
		} catch (\Throwable $e) {
			$mark('handler_fail');
			LogGenerator::for('DevCraft')->log([
				'error'        => $e->getMessage(),
				'handlerClass' => $handlerClass,
				'plugin'       => $plugin,
				'mod'          => $request->mod,
				'controller'   => $request->controller,
				'method'       => $request->method,
			]);
			$this->sendInternalError($e);

			return;
		}

		LogGenerator::for('DevCraft')->log([
			'error' => __('Обработчик недоступен для вызова: {method} (mod={mod}, controller={controller})', [
				'{method}'     => $request->method,
				'{mod}'        => $request->mod,
				'{controller}' => $request->controller,
			]),
			'handlerClass' => $handlerClass,
			'plugin'       => $plugin,
			'mod'          => $request->mod,
			'controller'   => $request->controller,
			'method'       => $request->method,
		]);

		$this->sendTimed(JsonResponse::fail(
			__('Ошибка'),
			__('Обработчик недоступен для вызова: {method} (mod={mod}, controller={controller})', [
				'{method}'     => $request->method,
				'{mod}'        => $request->mod,
				'{controller}' => $request->controller,
			]),
			'unknown_method',
			500,
		),
			$mark);
	}

	/**
	 * Добавляет `_dc_debug` / pipeline_ms при активной отладке и отправляет ответ.
	 *
	 * @param   callable(string): void  $mark
	 */
	private function sendTimed(ResponseInterface $response, callable $mark): void {
		$mark('before_send');

		if ($response instanceof JsonResponse) {
			$request  = $this->currentRequest;
			$isPublic = ($request?->controller ?? '') === 'public';

			// На ранних 403/404 boot ещё не вызывался — поднимаем панель только если есть пользователь
			// (не «догоняем» сбор для анонима на public).
			if (!DebugHooks::isBooted()) {
				global $is_loged_in, $is_logged, $member_id;
				$hasMember = is_array($member_id ?? null) && isset($member_id['user_group']);

				if ($isPublic) {
					if (!empty($is_loged_in) || !empty($is_logged) || $hasMember) {
						DebugHooks::boot(!empty($is_loged_in) ? 'admin' : 'public');
					}
				} else {
					DebugHooks::boot('admin');
				}
			}

			$marks = is_array($GLOBALS['__dc_ajax_marks'] ?? NULL)
				? $GLOBALS['__dc_ajax_marks']
				: [];

			$bag = DebugHooks::ajaxDebugBag($marks, [
				'mod'        => $request?->mod ?? '',
				'controller' => $request?->controller ?? '',
				'method'     => $request?->method ?? '',
			]);

			if ($bag !== NULL) {
				$response = $response->withRoot(['_dc_debug' => $bag]);
			} elseif (LogGenerator::isDebugEnabled() && AdminAccess::isSuperAdmin()) {
				// Запасной канал только для группы 1 (не отдаём тайминги на public AJAX).
				$response = $response->withData(['pipeline_ms' => $marks]);
			}
		}

		$response->send();
	}

	/**
	 * Отправляет JSON-ответ о внутренней ошибке с опциональной детализацией.
	 *
	 * @since 200.4.0
	 *
	 * @global array<string, mixed> $config Глобальные настройки DLE.
	 *
	 * @param   \Throwable          $e      Исключение, возникшее в обработчике.
	 *
	 */
	private function sendInternalError(\Throwable $e): void {
		global $config;

		$showDetail = !empty($config['display_php_errors']);
		$isSchema   = str_contains($e->getMessage(), 'Undefined schema');
		$extra      = [];

		// Схема Cycle — всегда с подсказкой: иначе на боевом сайте не видно, почему нет модели.
		if ($showDetail || $isSchema) {
			$extra['detail'] = (new ExceptionDetailFormatter(
				Application::instance()->registry(),
			))->formatBrief($e);
		}

		if ($isSchema) {
			$extra['data'] = ['migrations_url' => AdminErrorRenderer::migrationsUrl()];
		}

		LogGenerator::for('DevCraft')->log(
			$e::class . ': ' . $e->getMessage(),
			'error',
		);

		JsonResponse::fail(
			__('Ошибка'),
			__('Произошла ошибка при выполнении запроса'),
			'internal_error',
			500,
			$extra,
		)->send();
	}

}
