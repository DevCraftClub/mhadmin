<?php

declare(strict_types=1);

namespace DevCraft\Core\Support;

use DevCraft\Core\Admin\FilterFormService;
use DevCraft\Core\DTO\ListPageRequest;
use DevCraft\Core\DTO\ListPageResult;

/**
 * Собирает {@see ListPageRequest} / {@see ListPageResult} из query и настроек Admin.
 *
 * @since 200.4.2
 */
final class ListPageResolver {

	private function __construct() {}

	/**
	 * Читает page/perPage/filters/order/sort из массива запроса.
	 *
	 * Размер страницы по умолчанию — Admin `list_count`, иначе число новостей DLE.
	 *
	 * @param   array<string, mixed>  $query  Query/POST (как {@see FilterFormService::parseRequestQuery()}).
	 */
	public static function requestFromQuery(array $query, ?int $defaultPerPage = null): ListPageRequest {
		$default = $defaultPerPage ?? FilterFormService::resolveListCount();

		return ListPageRequest::fromArray($query, max(1, $default));
	}

	/**
	 * Упаковывает строки выборки в контракт ответа списка.
	 *
	 * @param   list<mixed>                 $rows
	 * @param   list<array<string, mixed>>  $alerts
	 */
	public static function result(
		array           $rows,
		int             $total,
		ListPageRequest $request,
		array           $alerts = [],
	): ListPageResult {
		return ListPageResult::from($rows, $total, $request, $alerts);
	}

	/**
	 * Добавляет `dc_load_gen` из query в payload (для отсева устаревших AJAX на клиенте).
	 *
	 * @param   array<string, mixed>  $payload
	 * @param   array<string, mixed>  $query
	 *
	 * @return array<string, mixed>
	 */
	public static function withLoadGen(array $payload, array $query): array {
		$gen = (int) ($query['dc_load_gen'] ?? 0);

		if($gen > 0) {
			$payload['dc_load_gen'] = $gen;
		}

		return $payload;
	}

}
