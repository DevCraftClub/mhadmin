<?php
//===============================================================
// Файл: ModuleGeneratorInput.php                               =
// Путь: devcraft/src/modules/Admin/Services/ModuleGeneratorInp…=
// ==============================================================
// Автор: Maxim Harder <dev@devcraft.club> © 2024 - 2026        =
//===============================================================

declare(strict_types=1);

namespace DevCraft\Modules\Admin\Services;

use InvalidArgumentException;

/**
 * DTO входных данных формы генератора DevCraft-модулей.
 *
 * @package    DevCraft
 * @since      200.4.0
 * @subpackage Modules.Admin
 */
final class ModuleGeneratorInput {

	private const string RE_TEXT    = '/^[\p{L}\p{N} .,:;!?()_\-]{1,120}$/u';
	private const string RE_DESC    = '/^[\p{L}\p{N} .,:;!?()_\-\/]{0,500}$/u';
	private const string RE_VERSION = '/^\d{1,4}(?:\.\d{1,4}){1,3}$/';
	private const string RE_ICON    = '/^[a-z0-9\-]{1,64}$/';
	private const string RE_FILE    = '/^[A-Za-z0-9_\-\/]{1,200}\.(?:png|jpe?g|gif|webp)$/';

	/**
	 * @throws InvalidArgumentException При недопустимом значении поля.
	 */
	public function __construct(
		public readonly string $name,
		public readonly string $translit,
		public readonly string $description,
		public readonly string $version,
		public readonly string $icon,
		public readonly string $pluginIcon,
		public readonly string $link,
		public readonly string $docs,
		public readonly bool   $db,
		public readonly bool   $override,
	) {
		self::assertField(preg_match(self::RE_TEXT, $name) === 1, 'name');
		self::assertField($translit === '' || preg_match('/^[a-z0-9_\-]{1,64}$/', $translit) === 1, 'translit');
		self::assertField(preg_match(self::RE_DESC, $description) === 1, 'description');
		self::assertField($version === '' || preg_match(self::RE_VERSION, $version) === 1, 'version');
		self::assertField($icon === '' || preg_match(self::RE_ICON, $icon) === 1, 'icon');
		self::assertField(
			$pluginIcon === ''
			|| (preg_match(self::RE_FILE, $pluginIcon) === 1 && !str_contains($pluginIcon, '..')),
			'plugin_icon',
		);
		self::assertField($link === '' || self::isHttpsUrl($link), 'link');
		self::assertField($docs === '' || self::isHttpsUrl($docs), 'docs');
	}

	/**
	 * Создаёт DTO из массива данных AJAX-запроса или формы.
	 *
	 * @param   array<string, mixed>  $data
	 *
	 * @throws InvalidArgumentException
	 */
	public static function fromArray(array $data): self {
		return new self(
			name       : trim((string) ($data['name'] ?? '')),
			translit   : trim((string) ($data['translit'] ?? '')),
			description: trim((string) ($data['description'] ?? '')),
			version    : trim((string) ($data['version'] ?? '')),
			icon       : trim((string) ($data['icon'] ?? '')),
			pluginIcon : trim((string) ($data['plugin_icon'] ?? '')),
			link       : trim((string) ($data['link'] ?? '')),
			docs       : trim((string) ($data['docs'] ?? '')),
			db         : self::toBool($data['db'] ?? false),
			override   : self::toBool($data['override'] ?? false),
		);
	}

	private static function isHttpsUrl(string $url): bool {
		return filter_var($url, FILTER_VALIDATE_URL) !== false
			&& str_starts_with(strtolower($url), 'https://')
			&& strpbrk($url, "'\"<>{}\\ ") === false;
	}

	private static function assertField(bool $ok, string $field): void {
		if(!$ok) {
			throw new InvalidArgumentException(
				__('Недопустимое значение в поле «{field}»', ['{field}' => $field]),
			);
		}
	}

	private static function toBool(mixed $value): bool {
		if(is_bool($value)) {
			return $value;
		}

		if(is_int($value)) {
			return $value === 1;
		}

		$normalized = strtolower(trim((string) $value));

		return in_array($normalized, ['1', 'true', 'on', 'yes'], true);
	}

}
