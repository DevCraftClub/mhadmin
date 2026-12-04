<?php

declare(strict_types=1);

namespace DevCraft\Core\Http\Attribute;

/**
 * Обработчик AJAX доступен только группе DLE 1 (администратор).
 *
 * @package    DevCraft
 * @since      200.4.3
 * @subpackage Core.Http.Attribute
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class RequiresSuperAdmin {}
