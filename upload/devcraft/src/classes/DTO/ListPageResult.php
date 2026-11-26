<?php

declare(strict_types=1);

namespace DevCraft\Core\DTO;

/**
 * Ответ страницы списка: строки, итого, пагинация и служебные уведомления.
 *
 * @since 200.4.2
 */
final readonly class ListPageResult {

	/**
	 * @param   list<mixed>                 $rows    Строки текущей страницы.
	 * @param   list<array<string, mixed>>  $alerts  Уведомления для UI (type/message/…).
	 */
	public function __construct(
		public array $rows,
		public int   $total,
		public int   $page,
		public int   $perPage,
		public int   $pages,
		public array $alerts = [],
	) {}

	/**
	 * Собирает результат из выборки и нормализованного запроса.
	 *
	 * @param   list<mixed>                 $rows
	 * @param   list<array<string, mixed>>  $alerts
	 */
	public static function from(array $rows, int $total, ListPageRequest $request, array $alerts = []): self {
		$total   = max(0, $total);
		$perPage = max(1, $request->perPage);
		$pages   = $total === 0 ? 1 : (int) max(1, (int) ceil($total / $perPage));
		$page    = min(max(1, $request->page), $pages);

		return new self($rows, $total, $page, $perPage, $pages, $alerts);
	}

	/**
	 * @return array{
	 *     rows: list<mixed>,
	 *     data: list<mixed>,
	 *     total: int,
	 *     page: int,
	 *     perPage: int,
	 *     pages: int,
	 *     alerts: list<array<string, mixed>>
	 * }
	 */
	public function toArray(): array {
		return [
			'rows'    => $this->rows,
			'data'    => $this->rows,
			'total'   => $this->total,
			'page'    => $this->page,
			'perPage' => $this->perPage,
			'pages'   => $this->pages,
			'alerts'  => $this->alerts,
		];
	}

}
