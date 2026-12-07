<?php

declare(strict_types=1);

namespace DevCraft\Core\Http;

use DevCraft\Core\Config\DevCraftConfig;
use DevCraft\Core\Http\Attribute\AccessRole;
use ReflectionClass;

/**
 * Разрешение роли AJAX и проверка группы DLE по карте настроек.
 *
 * @package    DevCraft
 * @since      210.4.3
 * @subpackage Core.Http
 */
final class AccessRoleGate {

	/** Порядок от слабой к сильной (индекс выше = больше прав). */
	private const RANK = [
		AccessRole::GUEST  => 0,
		AccessRole::PUBLIC => 1,
		AccessRole::MOD    => 2,
		AccessRole::ADMIN  => 3,
	];

	/**
	 * Роль с класса-обработчика.
	 * Без атрибута: public → guest, иначе admin (fail-closed).
	 * Неизвестная строка в атрибуте → admin (не guest).
	 *
	 * @param   class-string|ReflectionClass  $handler
	 * @param   string                        $controller  Стадия URL: admin|public|mod
	 */
	public static function roleForHandler(string|ReflectionClass $handler, string $controller = 'admin'): string {
		$reflection = $handler instanceof ReflectionClass
			? $handler
			: new ReflectionClass($handler);
		$attrs = $reflection->getAttributes(AccessRole::class);

		if($attrs === []) {
			return $controller === 'public'? AccessRole::GUEST : AccessRole::ADMIN;
		}

		/** @var AccessRole $attr */
		$attr = $attrs[0]->newInstance();
		$role = strtolower(trim($attr->role));

		return in_array($role, AccessRole::ALL, true)? $role : AccessRole::ADMIN;
	}

	/**
	 * Дефолтные Group ID до первой конфигурации (типичные группы DLE).
	 *
	 * @return array{admin: list<int>, mod: list<int>, public: list<int>, guest: list<int>}
	 */
	public static function defaultGroupMap(): array {
		return [
			AccessRole::ADMIN  => [1],
			AccessRole::MOD    => [2],
			AccessRole::PUBLIC => [3, 4],
			AccessRole::GUEST  => [5],
		];
	}

	/**
	 * Карта роль → список Group ID из настроек (или дефолты).
	 *
	 * @return array{admin: list<int>, mod: list<int>, public: list<int>, guest: list<int>}
	 */
	public static function groupMap(): array {
		$map = self::defaultGroupMap();

		foreach(AccessRole::ALL as $role) {
			$key = 'access_role_' . $role;
			$raw = DevCraftConfig::get($key, null);

			if($raw === null || $raw === '' || $raw === false) {
				continue;
			}

			$ids = self::parseGroupIds($raw);

			if($ids !== []) {
				$map[$role] = $ids;
			}
		}

		return $map;
	}

	/**
	 * Текущий пользователь может вызвать метод с минимальной ролью $required.
	 * Guest на стадии public — всегда true (в т.ч. без сессии; карта access_role_guest не гейт).
	 * Guest на admin/mod — fail-closed как admin (карта групп).
	 * Выше — группа должна входить в карту требуемой роли или любой роли сильнее неё.
	 *
	 * @param   string  $requiredRole  Минимальная роль
	 * @param   string  $controller    Стадия URL: admin|public|mod
	 */
	public static function allows(string $requiredRole, string $controller = 'admin'): bool {
		$requiredRole = in_array($requiredRole, AccessRole::ALL, true)
			? $requiredRole
			: AccessRole::ADMIN;

		if($requiredRole === AccessRole::GUEST) {
			if($controller === 'public') {
				return true;
			}

			$requiredRole = AccessRole::ADMIN;
		}

		global $member_id;
		$gid = (int) ($member_id['user_group'] ?? 0);

		// Как AdminAccess: группа 1 всегда проходит (нельзя случайно выкинуть суперадмина из карты).
		if($gid === 1) {
			return true;
		}

		if($gid <= 0) {
			return false;
		}

		$need    = self::RANK[$requiredRole] ?? 0;
		$map     = self::groupMap();
		$allowed = [];

		foreach(self::RANK as $role => $rank) {
			if($rank < $need) {
				continue;
			}

			foreach($map[$role] ?? [] as $id) {
				$allowed[(int) $id] = true;
			}
		}

		return isset($allowed[$gid]);
	}

	/**
	 * @param   mixed  $raw  Строка «1,2» / «1 2», массив или int из конфига.
	 *
	 * @return list<int>
	 */
	private static function parseGroupIds(mixed $raw): array {
		if(is_int($raw) || is_float($raw)) {
			$id = (int) $raw;

			return $id > 0? [$id] : [];
		}

		if(is_array($raw)) {
			$out = [];

			foreach($raw as $v) {
				$id = (int) $v;

				if($id > 0) {
					$out[] = $id;
				}
			}

			return array_values(array_unique($out));
		}

		if(!is_string($raw)) {
			return [];
		}

		$parts = preg_split('/[\s,]+/', trim($raw)) ?: [];
		$out   = [];

		foreach($parts as $p) {
			if($p === '') {
				continue;
			}

			$id = (int) $p;

			if($id > 0) {
				$out[] = $id;
			}
		}

		return array_values(array_unique($out));
	}

}
