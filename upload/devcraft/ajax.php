<?php
//===============================================================
// Файл: ajax.php                                               =
// Путь: devcraft/ajax.php                                      =
// Последнее изменение: 2026-06-13 19:29:35                     =
// ==============================================================
// Автор: Maxim Harder <dev@devcraft.club> © 2024 - 2026        =
// Сайт: https://devcraft.club                                  =
// Телеграм: http://t.me/MaHarder                               =
// ==============================================================
// Менять на свой страх и риск!                                 =
// Код распространяется по лицензии MIT                         =
//===============================================================

/**
 * Тонкая точка входа AJAX DevCraft: загрузка DLE, сессии админки и JSON-контроллера.
 *
 * DevCraft — AJAX entry (thin).
 *
 * @package    DevCraft
 * @since      200.4.0
 * @subpackage Bootstrap
 */

declare(strict_types=1);

// A18: пишем в журнал сервера, на экран не отдаём (не глушим WARNING/NOTICE в reporting).
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

$GLOBALS['__dc_ajax_t0'] = hrtime(true);
$GLOBALS['__dc_ajax_marks'] = ['entry' => 0.0];

define('DATALIFEENGINE', true);
define('ROOT_DIR', dirname(__DIR__));
define('ENGINE_DIR', ROOT_DIR . '/engine');

require_once ENGINE_DIR . '/classes/plugins.class.php';

/** Подключает базовые функции DLE (вспомогательные процедуры движка). */
require_once DLEPlugins::Check(ENGINE_DIR . '/inc/include/functions.inc.php');

$dcAjaxController = (string) ($_REQUEST['controller'] ?? $_REQUEST['module'] ?? 'admin');

if($dcAjaxController === 'public') {
	/** Сессия участника сайта (без allow_admin) для публичного AJAX. */
	require_once DLEPlugins::Check(ROOT_DIR . '/devcraft/src/bootstrap/ajax-public-session.php');
} else {
	/** Инициализирует минимальную админ-сессию DLE до загрузки init.php. */
	require_once DLEPlugins::Check(ROOT_DIR . '/devcraft/src/bootstrap/ajax-session.php');
}

while(ob_get_level() > 0) {
	ob_end_clean();
}

/** Подключает bootstrap DevCraft (автозагрузка, Paths, Application::boot). */
require_once DLEPlugins::Check(ROOT_DIR . '/devcraft/init.php');

if(!defined('DEVCRAFT_BOOTSTRAPPED')) {
	exit;
}

try {
	(new DevCraft\Core\Http\AjaxController())->run();
} catch(\Throwable $e) {
	global $config;

	$showDetail = !empty($config['display_php_errors']);

	$internalMessage = __('Произошла ошибка при выполнении запроса');

	(new DevCraft\Core\Http\JsonResponse([
		'success' => false,
		'data'    => [],
		'error'   => [
			'code'    => 'internal_error',
			'message' => $internalMessage,
			'title'   => __('Ошибка'),
			'detail'  => $showDetail? $e->getMessage() : NULL,
		],
		'notice'  => [
			'channel' => 'notify',
			'message' => $internalMessage,
			'title'   => __('Ошибка'),
			'type'    => 'error',
		],
	], 500))->send();
}
