<?php

declare(strict_types=1);

namespace DevCraft\Modules\Admin\Ajax;

use DLEPlugins;
use DevCraft\Core\Application;
use DevCraft\Types\FilterSchema;
use DevCraft\Core\Http\AjaxRequest;
use DevCraft\Core\Http\JsonResponse;
use DevCraft\Core\Admin\FilterFormService;
use DevCraft\Core\Composer\Models\ComposerData;
use DevCraft\Core\Composer\ComposerDbSyncService;
use DevCraft\Core\Interfaces\AjaxHandlerInterface;
use DevCraft\Core\Composer\Repositories\ComposerDataRepository;
use DevCraft\Core\Logging\LogGenerator;
use DevCraft\Core\Support\ListPageResolver;
use DevCraft\Core\Http\Attribute\AccessRole;
use DevCraft\Modules\Admin\AdminIdentity;

#[AccessRole(AccessRole::ADMIN)]
final class ComposerTableHandler implements AjaxHandlerInterface {

	/** @var list<string> Колонки списка пакетов Composer. */
	private const LIST_COLUMNS = [
		'id',
		'plugin',
		'package',
		'version',
		'app_code',
		'installed',
		'required',
	];

	public function handle(AjaxRequest $request): JsonResponse {
		try {
			$filterService      = new FilterFormService();
			$query              = $filterService->parseRequestQuery();
			$schema             = $this->loadFilterSchema();
			$order              = FilterFormService::normalizeOrder((string) ($query['order'] ?? $schema->defaultOrder), $schema);
			$allowedSortColumns = $schema->sortColumnKeys();
			if(!in_array($order, $allowedSortColumns, true)) {
				$order = in_array('package', $allowedSortColumns, true)? 'package' : $schema->defaultOrder;
			}
			$listRequest = ListPageResolver::requestFromQuery($query);
			$sort        = strtoupper((string) ($listRequest->sort ?? $query['sort'] ?? 'ASC'));
			$rules       = $filterService->parseRules($query);
			$criteria    = $filterService->rulesToCriteria($rules, $schema);

			/** @var ComposerDataRepository $repository */
			$repository = Application::instance()->database()->repository(ComposerData::class);
			$sync       = new ComposerDbSyncService();

			// Сначала mtime lock (без лишнего SELECT при грязном маркере); пустая таблица — принудительный sync.
			$sync->syncIfLockChanged();
			$listResult = $repository->findFiltered(
				$criteria,
				$listRequest->page,
				$listRequest->perPage,
				$order,
				$sort,
				$allowedSortColumns,
				$schema->defaultOrder,
				self::LIST_COLUMNS,
			);

			// Пустой ответ при активном фильтре — не sync; гейт по criteria (сырые rules могут быть «мусором»).
			if((int) ($listResult['total'] ?? 0) === 0 && $criteria === []) {
				$sync->syncFromRuntimeSnapshot();
				$listResult = $repository->findFiltered(
					$criteria,
					$listRequest->page,
					$listRequest->perPage,
					$order,
					$sort,
					$allowedSortColumns,
					$schema->defaultOrder,
					self::LIST_COLUMNS,
				);
			}

			$rows = [];
			foreach($listResult['items'] as $item) {
				if(!$item instanceof ComposerData) {
					continue;
				}

				$rows[] = [
					htmlspecialchars((string) $item->package, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'),
					htmlspecialchars((string) $item->version, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'),
					htmlspecialchars((string) $item->plugin, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'),
					$item->required? __('Да') : __('Нет'),
					$item->installed? __('Да') : __('Нет'),
					htmlspecialchars((string) $item->appCode, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'),
					$this->actionsCell($item),
				];
			}

			$pageResult = ListPageResolver::result($rows, (int) ($listResult['total'] ?? 0), $listRequest);

			return new JsonResponse(ListPageResolver::withLoadGen(array_merge(
				[
					'header' => [
						['name' => 'package', 'title' => __('Пакет'), 'sortable' => true],
						['name' => 'version', 'title' => __('Версия'), 'sortable' => true],
						['name' => 'plugin', 'title' => __('Модуль'), 'sortable' => true],
						['name' => 'required', 'title' => __('Обязательный'), 'sortable' => true],
						['name' => 'installed', 'title' => __('Установлен'), 'sortable' => true],
						['name' => 'app_code', 'title' => __('Код приложения'), 'sortable' => true],
						['name' => 'actions', 'title' => '', 'sortable' => false],
					],
				],
				$pageResult->toArray(),
			), $query));
		} catch(\Throwable $e) {
			LogGenerator::for(AdminIdentity::name())->log($e->getMessage(), 'error');

			$safeFail = htmlspecialchars(
				__('Не удалось загрузить таблицу Composer. Проверьте миграции базы данных.'),
				ENT_QUOTES|ENT_SUBSTITUTE,
				'UTF-8',
			);

			return new JsonResponse([
				'header' => [
					['name' => 'package', 'title' => __('Пакет'), 'sortable' => true],
					['name' => 'version', 'title' => __('Версия'), 'sortable' => true],
					['name' => 'plugin', 'title' => __('Модуль'), 'sortable' => true],
					['name' => 'required', 'title' => __('Обязательный'), 'sortable' => true],
					['name' => 'installed', 'title' => __('Установлен'), 'sortable' => true],
					['name' => 'app_code', 'title' => __('Код приложения'), 'sortable' => true],
					['name' => 'actions', 'title' => '', 'sortable' => false],
				],
				'data'   => [
					[
						'—',
						'—',
						'—',
						'—',
						'—',
						'—',
						'<span class="fg-red">' . $safeFail . '</span>',
					],
				],
				'total'  => 1,
				'error'  => [
					'code'    => 'composer_table_failed',
					'message' => __('Не удалось загрузить таблицу Composer. Проверьте миграции базы данных.'),
				],
			], 200);
		}
	}

	private function actionsCell(ComposerData $item): string {
		$safeName    = htmlspecialchars($item->package, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');
		$safeVersion = htmlspecialchars((string) $item->version, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8');

		if(!$item->installed) {
			return '<div class="d-flex flex-wrap gap-1">'
			       . '<button type="button" class="button small primary js-composer-action" data-action-type="install" data-package="' . $safeName .
			       '" data-version="' . $safeVersion . '">' . __('Установить') . '</button>'
			       . '</div>';
		}

		return '<div class="d-flex flex-wrap gap-1">'
		       . '<button type="button" class="button small success js-composer-action" data-action-type="update" data-package="' . $safeName . '">' .
		       __('Обновить') . '</button>'
		       . '<button type="button" class="button small alert js-composer-action" data-action-type="remove" data-package="' . $safeName . '">' .
		       __('Удалить') . '</button>'
		       . '</div>';
	}

	private function loadFilterSchema(): FilterSchema {
		$schemaFile = DEVCRAFT_MODULES . '/Admin/Filter/composer.filter.schema.php';
		/** @var array<string, mixed> $raw */
		$raw = require DLEPlugins::Check($schemaFile);

		return FilterSchema::fromArray($raw);
	}

}
