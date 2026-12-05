<?php
//===============================================================
// Файл: LogsTableHandler.php                                   =
// Путь: devcraft/src/modules/Admin/Ajax/LogsTableHandler.php   =
// Последнее изменение: 2026-06-13 19:29:35                     =
// ==============================================================
// Автор: Maxim Harder <dev@devcraft.club> © 2024 - 2026        =
// Сайт: https://devcraft.club                                  =
// Телеграм: http://t.me/MaHarder                               =
// ==============================================================
// Менять на свой страх и риск!                                 =
// Код распространяется по лицензии MIT                         =
//===============================================================

declare(strict_types=1);

namespace DevCraft\Modules\Admin\Ajax;

use DevCraft\Core\Http\Attribute\AccessRole;
use DevCraft\Modules\Admin\AdminIdentity;

use DLEPlugins;
use DevCraft\Core\Application;
use DevCraft\Types\FilterSchema;
use DevCraft\Core\Http\AjaxRequest;
use DevCraft\Core\Http\JsonResponse;
use DevCraft\Core\Admin\FilterFormService;
use DevCraft\Core\Support\ListPageResolver;
use DevCraft\Modules\Admin\Models\LogRecord;
use DevCraft\Core\Interfaces\AjaxHandlerInterface;
use DevCraft\Modules\Admin\Repositories\LogRecordRepository;

/**
 * AJAX-обработчик загрузки строк таблицы журнала с фильтрацией и сортировкой.
 *
 * @package    DevCraft
 * @since      200.4.0
 * @subpackage Modules.Admin
 */
#[AccessRole(AccessRole::ADMIN)]
final class LogsTableHandler implements AjaxHandlerInterface {

	/** @var list<string> Колонки списка журнала (без лишних полей аудита). */
	private const LIST_COLUMNS = [
		'id',
		'uuid',
		'log_type',
		'plugin',
		'fn_name',
		'time',
		'message',
	];

	/**
	 * Возвращает заголовок и строки таблицы журнала по текущим фильтрам.
	 *
	 * @since 200.4.0
	 *
	 * @param   AjaxRequest  $request  AJAX-запрос с параметрами фильтра и сортировки.
	 *
	 * @return JsonResponse JSON-ответ с колонками, строками и общим количеством.
	 *
	 * @example
	 *     $response = (new LogsTableHandler())->handle($request);
	 */
	public function handle(AjaxRequest $request): JsonResponse {
		$filterService = new FilterFormService();
		$query         = $filterService->parseRequestQuery();
		$listRequest   = ListPageResolver::requestFromQuery($query);
		$schema        = $this->loadFilterSchema();
		$order         = FilterFormService::normalizeOrder(
			(string) ($listRequest->order ?? $query['order'] ?? $schema->defaultOrder),
			$schema,
		);
		$sort = strtoupper((string) ($listRequest->sort ?? $query['sort'] ?? 'DESC'));

		$rules = $filterService->parseRules($query);

		/** @var LogRecordRepository $repository */
		$repository = Application::instance()->database()->repository(LogRecord::class);
		$criteria   = $filterService->rulesToCriteria($rules, $schema);
		$result     = $repository->findFiltered(
			$criteria,
			$listRequest->page,
			$listRequest->perPage,
			$order,
			$sort,
			$schema->sortColumnKeys(),
			$schema->defaultOrder,
			self::LIST_COLUMNS,
		);

		$rows = [];

		foreach($result['items'] as $record) {
			if(!$record instanceof LogRecord) {
				continue;
			}

			$uuid    = $record->uuid?->toString() ?? '';
			$preview = self::messagePreview($record->message);
			$safeMsg = htmlspecialchars($preview, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
			$viewUrl = htmlspecialchars($this->buildViewUrl($uuid, $query), ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
			$viewBtn = '<a class="button small primary" href="' . $viewUrl . '">' . __('Просмотр') . '</a>';
			$deleteBtn = '<button type="button" class="button small alert js-delete-log" data-uuid="'
			             . htmlspecialchars($uuid, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8')
			             . '">' . __('Удалить') . '</button>';

			$rows[] = [
				$record->id(),
				htmlspecialchars((string) $record->log_type, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'),
				htmlspecialchars((string) $record->plugin, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'),
				htmlspecialchars((string) $record->fn_name, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'),
				$record->time->format('Y-m-d H:i:s'),
				'<div class="text-ellipsis" style="max-width: 420px;" title="' . $safeMsg . '">' . $safeMsg . '</div>',
				'<div class="d-flex flex-wrap gap-1">' . $viewBtn . $deleteBtn . '</div>',
				htmlspecialchars($uuid, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'),
			];
		}

		$pageResult = ListPageResolver::result($rows, (int) $result['total'], $listRequest);

		return new JsonResponse(ListPageResolver::withLoadGen(array_merge(
			[
				'header' => $this->buildTableHeader($schema, $order, $sort),
			],
			$pageResult->toArray(),
		), $query));
	}

	/**
	 * Формирует описание колонок таблицы журнала для Metro UI DataTable.
	 *
	 * @since 200.4.0
	 *
	 * @param   FilterSchema  $schema  Схема фильтра с подписями колонок.
	 * @param   string        $order   Имя колонки активной сортировки.
	 * @param   string        $sort    Направление сортировки (`ASC` или `DESC`).
	 *
	 * @return list<array<string, mixed>> Массив описаний колонок таблицы.
	 */
	private function buildTableHeader(FilterSchema $schema, string $order, string $sort): array {
		$labels  = $schema->resolvedSortColumns();
		$sortDir = strtolower($sort) === 'asc'? 'asc' : 'desc';
		$columns = [
			['name' => 'id', 'title' => $labels['id'] ?? '#', 'size' => 80, 'sortable' => true],
			['name' => 'log_type', 'title' => $labels['log_type'] ?? __('Тип'), 'sortable' => true],
			['name' => 'plugin', 'title' => $labels['plugin'] ?? __('Плагин'), 'sortable' => true],
			['name' => 'fn_name', 'title' => $labels['fn_name'] ?? __('Функция'), 'sortable' => true],
			['name' => 'time', 'title' => $labels['time'] ?? __('Время'), 'size' => 160, 'sortable' => true],
			['name' => 'message', 'title' => $labels['message'] ?? __('Сообщение'), 'sortable' => true],
			['name' => 'actions', 'title' => '', 'size' => 180, 'sortable' => false],
			['name' => 'uuid', 'title' => '', 'show' => false, 'sortable' => false],
		];

		foreach($columns as &$column) {
			if(($column['name'] ?? '') === $order && ($column['sortable'] ?? false)) {
				$column['sortDir'] = $sortDir;
			}
		}
		unset($column);

		return $columns;
	}

	/**
	 * Загружает схему фильтра журнала из файла модуля Admin.
	 *
	 * @since 200.4.0
	 *
	 * @return FilterSchema Нормализованная схема фильтрации и сортировки.
	 */
	private function loadFilterSchema(): FilterSchema {
		$schemaFile = DEVCRAFT_MODULES . '/Admin/Filter/logs.filter.schema.php';

		/** Подключает схему фильтра журнала модуля Admin. */
		/** @var array<string, mixed> $raw */
		$raw = require DLEPlugins::Check($schemaFile);

		return FilterSchema::fromArray($raw);
	}

	/**
	 * @param   array<string, mixed>  $query
	 */
	private function buildViewUrl(string $uuid, array $query): string {
		$params = [
			'mod'    => AdminIdentity::mod(),
			'action' => 'logs',
			'uuid'   => $uuid,
		];

		foreach(['order', 'sort', 'page'] as $key) {
			if(isset($query[$key]) && $query[$key] !== '') {
				$params[$key] = $query[$key];
			}
		}

		if(isset($query['filter_rules']) && is_array($query['filter_rules'])) {
			$params['filter_rules'] = $query['filter_rules'];
		}

		return '?' . http_build_query($params);
	}

	/**
	 * Короткий текст для ячейки списка (полный — на странице просмотра по uuid).
	 */
	private static function messagePreview(string $message, int $max = 200): string {
		$plain = trim(html_entity_decode(strip_tags($message), ENT_QUOTES|ENT_HTML5, 'UTF-8'));

		if(mb_strlen($plain) <= $max) {
			return $plain;
		}

		return mb_substr($plain, 0, $max) . '…';
	}

}
