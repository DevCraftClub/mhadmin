<?php

declare(strict_types=1);

namespace DevCraft\Core\Http\Attribute;

/**
 * Минимальная роль доступа AJAX для обработчика.
 *
 * Иерархия (сверху вниз): admin ⊃ mod ⊃ public ⊃ guest.
 * Без атрибута: на стадии `admin`/`mod` — fail-closed как admin;
 * на `public` — guest (cron / вызовы без сессии). Явный `GUEST` только на public;
 * на admin/mod ошибочный `GUEST` трактуется как admin.
 *
 * @package    DevCraft
 * @since      210.4.3
 * @subpackage Core.Http.Attribute
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class AccessRole {

	public const ADMIN  = 'admin';
	public const MOD    = 'mod';
	public const PUBLIC = 'public';
	public const GUEST  = 'guest';

	/** @var list<string> */
	public const ALL = [self::ADMIN, self::MOD, self::PUBLIC, self::GUEST];

	/**
	 * @param   string  $role  Одна из констант AccessRole::*
	 */
	public function __construct(
		public readonly string $role,
	) {}

}
