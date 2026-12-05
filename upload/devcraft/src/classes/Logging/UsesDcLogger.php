<?php

declare(strict_types=1);

namespace DevCraft\Core\Logging;

use DevCraft\Core\Logging\Attribute\DcLogger;
use ReflectionClass;
use RuntimeException;

/**
 * Даёт `$this->logs()` для классов с `#[DcLogger]`.
 * Plugin в журнале — имя модуля из Identity, не FQCN.
 *
 * @package    DevCraft
 * @since      210.4.3
 * @subpackage Core.Logging
 */
trait UsesDcLogger {

	private ?ContextLogger $dcLoggerMemo = null;

	/**
	 * Контекстный логгер модуля (plugin из Identity).
	 */
	protected function logs(): ContextLogger {
		if($this->dcLoggerMemo !== null) {
			return $this->dcLoggerMemo;
		}

		$reflection = new ReflectionClass($this);

		if($reflection->getAttributes(DcLogger::class) === []) {
			throw new RuntimeException(
				__('Класс {class} использует UsesDcLogger без атрибута #[DcLogger]', [
					'{class}' => $reflection->getName(),
				]),
			);
		}

		return $this->dcLoggerMemo = LogGenerator::for(self::resolveDcLoggerPlugin($reflection));
	}

	/**
	 * Имя модуля для поля plugin: Identity соседнего модуля или короткое имя класса.
	 *
	 * @param   ReflectionClass<object>  $reflection
	 */
	private static function resolveDcLoggerPlugin(ReflectionClass $reflection): string {
		$ns = $reflection->getNamespaceName();

		// DevCraft\Modules\{Name}\... → {Name}Identity::name()
		if(preg_match('/^DevCraft\\\\Modules\\\\([^\\\\]+)/', $ns, $m) === 1) {
			$dir           = $m[1];
			$identityClass = 'DevCraft\\Modules\\' . $dir . '\\' . $dir . 'Identity';

			if(class_exists($identityClass) && is_callable([$identityClass, 'name'])) {
				$name = trim((string) $identityClass::name());

				if($name !== '') {
					return $name;
				}
			}

			return $dir;
		}

		// Ядро: короткое имя класса без FQCN в plugin
		return $reflection->getShortName();
	}

}
