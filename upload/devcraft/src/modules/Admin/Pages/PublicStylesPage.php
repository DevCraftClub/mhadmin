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
 * Страница управления публичными стилями оболочки сайта.
 */
final class PublicStylesPage extends AbstractPage {

	public function getHydrationConfig(): ?PageHydrationConfig {
		$listRequest = ListPageResolver::requestFromQuery(
			(new FilterFormService())->parseRequestQuery(),
		);

		return new PageHydrationConfig(
			endpoint: 'public_styles',
			tableId: 'dc-public-assets-table',
			page: $listRequest->page,
			perPage: $listRequest->perPage,
			extra: ['kind' => 'css'],
		);
	}

	public function handle(): array {
		$this->addBreadcrumb(__('Публичные стили'));

		return [
			'view' => 'admin/public_styles/index.twig',
			'data' => array_merge(
				(new PublicAssetListPageService())->assetsPayload('css', 'public_styles'),
				[
					'page_title'       => __('Публичные стили'),
					'page_description' => __('CSS оболочки сайта: авто из манифестов модулей и ручные записи. Порядок — перетаскиванием.'),
					'kind'             => 'css',
					'form'             => (new PublicAssetAdminFormService())->assetAddForm('css'),
					'hydrate'          => $this->getHydrationConfig()?->toArray(),
				],
			),
		];
	}

}
