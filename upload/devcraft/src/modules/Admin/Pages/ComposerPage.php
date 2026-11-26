<?php

declare(strict_types=1);

namespace DevCraft\Modules\Admin\Pages;

use DevCraft\Modules\Admin\AdminIdentity;

use DLEPlugins;
use DevCraft\Core\Application;
use DevCraft\Core\Config\Paths;
use DevCraft\Types\FilterSchema;
use DevCraft\Core\Abstracts\AbstractPage;
use DevCraft\Core\Admin\FilterFormService;
use DevCraft\Core\DTO\PageHydrationConfig;
use DevCraft\Core\Composer\Models\ComposerData;
use DevCraft\Core\Support\ListPageResolver;
use DevCraft\Modules\Admin\Services\DefaultPackageSeedService;

final class ComposerPage extends AbstractPage {

	public function getHydrationConfig(): ?PageHydrationConfig {
		$listRequest = ListPageResolver::requestFromQuery(
			(new FilterFormService())->parseRequestQuery(),
		);

		return new PageHydrationConfig(
			endpoint: 'composer_table',
			tableId: 'dc-composer-table',
			page: $listRequest->page,
			perPage: $listRequest->perPage,
		);
	}

	public function handle(): array {
		(new DefaultPackageSeedService())->seedIfNeeded();

		$filterService      = new FilterFormService();
		$query              = $filterService->parseRequestQuery();
		$listRequest        = ListPageResolver::requestFromQuery($query);
		$pageResult         = ListPageResolver::result([], 0, $listRequest);
		$schema             = $this->loadFilterSchema();
		$order              = FilterFormService::normalizeOrder(
			(string) ($listRequest->order ?? $query['order'] ?? $schema->defaultOrder),
			$schema,
		);
		$allowedSortColumns = $schema->sortColumnKeys();
		if(!in_array($order, $allowedSortColumns, true)) {
			$order = in_array('package', $allowedSortColumns, true)? 'package' : $schema->defaultOrder;
		}
		$sort       = strtoupper((string) ($listRequest->sort ?? $query['sort'] ?? 'ASC'));
		$rules      = $filterService->parseRules($query);
		$repository = Application::instance()->database()->repository(ComposerData::class);

		$this->addBreadcrumb(__('Composer'));
		global $dle_login_hash;

		return [
			'view' => 'admin/composer.twig',
			'data' => [
				'page_title'               => __('Composer'),
				'order'                    => $order,
				'sort'                     => $sort,
				'total'                    => $pageResult->total,
				'page'                     => $pageResult->page,
				'pages'                    => $pageResult->pages,
				'per_page'                 => $pageResult->perPage,
				'filter_rules'             => $rules,
				'filter_chips'             => $filterService->buildChipViewModel($rules, $schema),
				'filter_catalog'           => $filterService->buildCatalogViewModel($schema, $repository),
				'table_source_url'         => Paths::ajaxUrl('composer_table', 'admin', AdminIdentity::mod()),
				'table_initial_source_url' => $filterService->buildTableAjaxUrl(
					$query,
					(string) ($dle_login_hash ?? ''),
					$order,
					$sort,
					'composer_table',
				),
				'table_id'                 => 'dc-composer-table',
				'hydrate'                  => $this->getHydrationConfig()?->toArray(),
			],
		];
	}

	private function loadFilterSchema(): FilterSchema {
		$schemaFile = Paths::modules() . '/Admin/Filter/composer.filter.schema.php';
		/** @var array<string, mixed> $raw */
		$raw = require DLEPlugins::Check($schemaFile);

		return FilterSchema::fromArray($raw);
	}

}
