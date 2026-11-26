<?php

declare(strict_types=1);

namespace DevCraft\Core\DTO;

/**
 * Метаданные ленивой подгрузки списка на админской странице (скелет → AJAX).
 *
 * @since 200.4.2
 */
final readonly class PageHydrationConfig {

	/**
	 * @param   string                     $endpoint     Ajax-метод (например `logs_table`).
	 * @param   string                     $tableId      HTML id таблицы Metro.
	 * @param   string                     $filterBarId  HTML id панели фильтра.
	 * @param   int                        $page         Стартовая страница.
	 * @param   int                        $perPage      Размер страницы.
	 * @param   array<string, mixed>       $extra        Доп. поля для data-атрибутов.
	 */
	public function __construct(
		public string $endpoint,
		public string $tableId,
		public string $filterBarId = 'dc-filter-bar',
		public int    $page = 1,
		public int    $perPage = 25,
		public array  $extra = [],
	) {}

	/**
	 * @return array{
	 *     endpoint: string,
	 *     table_id: string,
	 *     filter_bar_id: string,
	 *     page: int,
	 *     per_page: int,
	 *     extra: array<string, mixed>
	 * }
	 */
	public function toArray(): array {
		return [
			'endpoint'      => $this->endpoint,
			'table_id'      => $this->tableId,
			'filter_bar_id' => $this->filterBarId,
			'page'          => $this->page,
			'per_page'      => $this->perPage,
			'extra'         => $this->extra,
		];
	}

}
