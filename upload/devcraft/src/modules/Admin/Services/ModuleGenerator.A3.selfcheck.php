<?php

declare(strict_types=1);

/**
 * ponytail: A3 — валидация входа генератора + экранирование stub.
 * Запуск: php upload/devcraft/src/modules/Admin/Services/ModuleGenerator.A3.selfcheck.php
 */

$dir = __DIR__;

$input = (string) file_get_contents($dir . '/ModuleGeneratorInput.php');
$svc   = (string) file_get_contents($dir . '/ModuleGeneratorService.php');
$ajax  = (string) file_get_contents(dirname($dir) . '/Ajax/NewModuleHandler.php');

assert(str_contains($input, 'RE_TEXT'), 'input RE_TEXT');
assert(str_contains($input, 'InvalidArgumentException'), 'throws on bad field');
assert(str_contains($input, 'isHttpsUrl'), 'https only for links');
assert(str_contains($svc, "str_ends_with(\$stubFile, '.php.stub')"), 'php escape');
assert(str_contains($svc, "str_ends_with(\$stubFile, '.twig.stub')"), 'twig escape');
assert(str_contains($svc, "str_ends_with(\$stubFile, '.xliff.stub')"), 'xliff escape');
assert(str_contains($svc, 'addcslashes'), 'php addcslashes');
assert(str_contains($ajax, 'InvalidArgumentException'), 'handler catches validation');

// Поведенческая проверка без автозагрузки DevCraft: eval regex copy.
$reText = '/^[\p{L}\p{N} .,:;!?()_\-]{1,120}$/u';
assert(preg_match($reText, 'Мой модуль') === 1, 'cyrillic name ok');
assert(preg_match($reText, "x'); system(\$_GET['c']); //") !== 1, 'injection name rejected');

echo "ModuleGenerator.A3.selfcheck: OK\n";
