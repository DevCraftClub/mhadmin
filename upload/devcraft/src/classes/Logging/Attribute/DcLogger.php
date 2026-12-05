<?php

declare(strict_types=1);

namespace DevCraft\Core\Logging\Attribute;

/**
 * Помечает класс: логирование через trait UsesDcLogger, plugin из Identity модуля.
 *
 * @package    DevCraft
 * @since      210.4.3
 * @subpackage Core.Logging.Attribute
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class DcLogger {}
