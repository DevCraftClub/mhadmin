<?php

declare(strict_types=1);

namespace DevCraft\Core\DTO;

/**
 * Нормализованный запрос страницы списка (page / perPage / фильтры / сортировка).
 *
 * @since 200.4.2
 */
final readonly class ListPageRequest {

	/**
	 * Верхняя граница числа строк на странице (защита от слишком тяжёлых ответов).
	 */
	public const MAX_PER_PAGE = 500;

	/**
	 * @param   array<string, mixed>  $filters  Правила фильтра (как пришли с клиента).
	 */
	public function __construct(
		public int    $page,
		public int    $perPage,
		public array  $filters = [],
		public ?string $order = null,
		public ?string $sort = null,
	) {}

	/**
	 * Собирает запрос из query/POST: page≥1, perPage из list_count/perPage или значения по умолчанию.
	 *
	 * @param   array<string, mixed>  $input            Входные параметры.
	 * @param   int                   $defaultPerPage   Запасной размер страницы (обычно Admin list_count).
	 */
	public static function fromArray(array $input, int $defaultPerPage): self {
		$page = max(1, (int) ($input['page'] ?? 1));

		$rawPerPage = $input['perPage'] ?? $input['list_count'] ?? $defaultPerPage;
		$perPage    = (int) $rawPerPage;

		if($perPage <= 0) {
			$perPage = max(1, $defaultPerPage);
		}

		$perPage = min(self::MAX_PER_PAGE, max(1, $perPage));

		$filters = $input['filters'] ?? [];

		if(!is_array($filters)) {
			$filters = [];
		}

		$order = isset($input['order']) ? (string) $input['order'] : null;
		$sort  = isset($input['sort']) ? (string) $input['sort'] : null;

		if($order === '') {
			$order = null;
		}

		if($sort === '') {
			$sort = null;
		}

		return new self($page, $perPage, $filters, $order, $sort);
	}

}
