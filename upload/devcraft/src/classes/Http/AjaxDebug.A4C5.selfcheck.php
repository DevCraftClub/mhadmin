<?php

declare(strict_types=1);

/**
 * ponytail: A4 guest dc_debug + C5 `_dc_debug` / debug.js.
 * Запуск: php upload/devcraft/src/classes/Http/AjaxDebug.A4C5.selfcheck.php
 */

$httpDir = __DIR__;
$root    = dirname(__DIR__, 4); // …/upload

$log        = (string) file_get_contents(dirname(__DIR__) . '/Logging/LogGenerator.php');
$app        = (string) file_get_contents(dirname(__DIR__) . '/Application.php');
$router     = (string) file_get_contents(dirname(__DIR__) . '/Admin/Router.php');
$controller = (string) file_get_contents($httpDir . '/AjaxController.php');
$json       = (string) file_get_contents($httpDir . '/JsonResponse.php');
$hooks      = (string) file_get_contents(dirname(__DIR__) . '/Debug/DebugHooks.php');
$toolbar    = (string) file_get_contents(
	$root . '/devcraft/src/modules/Admin/DebugToolbar/ToolbarService.php',
);
$debugJs    = (string) file_get_contents($root . '/devcraft/src/templates/core/assets/js/debug.js');
$layout     = (string) file_get_contents($root . '/devcraft/src/templates/core/layout.twig');

assert(str_contains($log, 'AdminAccess::isSuperAdmin()'), 'A4: dc_debug gated');
assert(str_contains($log, "telegramSend && \$type !== 'debug'"), 'A4: no telegram for debug');
assert(str_contains($app, 'AdminAccess::isSuperAdmin()'), 'A4: Application session gate');
assert(str_contains($router, 'AdminAccess::isSuperAdmin()'), 'A4: Router session gate');
assert(str_contains($controller, 'DebugHooks::boot'), 'C5: boot toolbar on AJAX');
assert(str_contains($controller, '_dc_debug'), 'C5: attach _dc_debug');
assert(str_contains($json, 'function withRoot'), 'C5: JsonResponse::withRoot');
assert(str_contains($hooks, 'function ajaxDebugBag'), 'C5: DebugHooks::ajaxDebugBag');
assert(str_contains($toolbar, 'function exportAjaxBag'), 'C5: ToolbarService::exportAjaxBag');
assert(is_file($root . '/devcraft/src/templates/core/assets/js/debug.js'), 'C5: debug.js exists');
assert(str_contains($debugJs, '_dc_debug'), 'C5: debug.js reads _dc_debug');
assert(str_contains($debugJs, 'console.groupCollapsed'), 'C5: console groups');
assert(str_contains($layout, 'debug.js'), 'C5: layout loads debug.js');
assert(!str_contains($debugJs, 'Metro.'), 'C5: debug.js without Metro API');
assert(!preg_match('/\bMetro\b/', $debugJs), 'C5: no Metro identifier');

echo "AjaxDebug.A4C5.selfcheck: OK\n";
