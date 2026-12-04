<?php

declare(strict_types=1);

namespace DevCraft\Core\Database;

use DevCraft\Core\Config\Paths;

/**
 * Безопасное чтение кэша схемы Cycle ORM (без десериализации объектов).
 *
 * @package    DevCraft
 * @since      200.4.3
 * @subpackage Core.Database
 */
final class SchemaCacheFile {

	/** @var array<string, mixed>|null */
	private static ?array $payload = null;

	public static function path(): string {
		return rtrim(Paths::cache(), '/\\') . '/cycle_orm_schema.ser';
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public static function read(): ?array {
		if(self::$payload !== null) {
			return self::$payload;
		}

		$path = self::path();

		if(!is_file($path)) {
			return null;
		}

		$raw = @file_get_contents($path);

		if($raw === false || $raw === '') {
			return null;
		}

		$data = @unserialize($raw, ['allowed_classes' => false]);

		return self::$payload = is_array($data) ? $data : null;
	}

	public static function reset(): void {
		self::$payload = null;
	}

}
