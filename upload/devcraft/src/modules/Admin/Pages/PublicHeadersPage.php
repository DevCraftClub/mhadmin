<?php

declare(strict_types=1);

namespace DevCraft\Modules\Admin\Pages;

use DevCraft\Core\Abstracts\AbstractPage;
use DevCraft\Core\Admin\FilterFormService;
use DevCraft\Core\DTO\PageHydrationConfig;
use DevCraft\Core\Support\ListPageResolver;
use DevCraft\Modules\Admin\Services\PublicAssetAdminFormService;
use DevCraft\Modules\Admin\Services\PublicAssetListPageService;

/**
 * Страница управления публичными meta-заголовками.
 */
final class PublicHeadersPage extends AbstractPage {

	public function getHydrationConfig(): ?PageHydrationConfig {
		$listRequest = ListPageResolver::requestFromQuery(
			(new FilterFormService())->parseRequestQuery(),
		);

		return new PageHydrationConfig(
			endpoint: 'public_headers',
			tableId: 'dc-public-headers-table',
			page: $listRequest->page,
			perPage: $listRequest->perPage,
		);
	}

	public function handle(): array {
		$this->addBreadcrumb(__('Публичные заголовки'));

		return [
			'view' => 'admin/public_headers/index.twig',
			'data' => array_merge(
				(new PublicAssetListPageService())->headersPayload('public_headers'),
				[
					'page_title'       => __('Публичные заголовки'),
					'page_description' => __('Meta name/content для head. Автозаписи только выключаются. Порядок — перетаскиванием.'),
					'form'             => (new PublicAssetAdminFormService())->headerAddForm(),
					'hydrate'          => $this->getHydrationConfig()?->toArray(),
				],
			),
		];
	}

}
