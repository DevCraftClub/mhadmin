<?php

declare(strict_types=1);

namespace DevCraft\Modules\Admin\Repositories;

use DevCraft\Core\Abstracts\AbstractRepository;
use DevCraft\Modules\Admin\Models\PublicAssetEntry;
use DevCraft\Modules\Admin\Services\PublicAssetCatalogCache;

/**
 * Репозиторий записей публичных CSS/JS (`dc_public_assets`).
 */
class PublicAssetEntryRepository extends AbstractRepository {

	/** @var list<string> Колонки списка публичных CSS/JS. */
	public const LIST_COLUMNS = [
		'id',
		'kind',
		'label',
		'local_path',
		'source_url',
		'origin',
		'active',
		'module_code',
		'sort_order',
	];

	/**
	 * @return list<PublicAssetEntry>
	 */
	public function listByKindOrdered(string $kind, bool $activeOnly = false): array {
		$select = $this->select()->where('kind', $kind)->orderBy('sort_order', 'ASC');

		if($activeOnly) {
			$select->where('active', true);
		}

		/** @var list<PublicAssetEntry> */
		return $select->fetchAll();
	}

	public function findByKindAndLocalPath(string $kind, string $localPath): ?PublicAssetEntry {
		/** @var PublicAssetEntry|null */
		return $this->select()
			->where('kind', $kind)
			->where('local_path', $localPath)
			->fetchOne();
	}

	public function deactivateByModule(string $moduleCode): int {
		$items = $this->select()
			->where('origin', 'auto')
			->where('module_code', $moduleCode)
			->fetchAll();
		$count = 0;

		foreach($items as $item) {
			if(!$item instanceof PublicAssetEntry || !$item->active) {
				continue;
			}

			$item->active = false;
			$this->saveEntity($item);
			$count++;
		}

		return $count;
	}

	/**
	 * @param   list<array{column: string, op: string, value: mixed}>  $criteria
	 * @param   list<string>                                           $allowedOrderColumns
	 *
	 * @return array{items: object[], total: int}
	 */
	public function findFilteredForKind(
		string $kind,
		array  $criteria,
		int    $page,
		int    $perPage,
		string $order,
		string $sort,
		array  $allowedOrderColumns,
		string $defaultOrder = 'sort_order',
	): array {
		$select = $this->select()->where('kind', $kind);
		$this->applyCriteria($select, $criteria);

		$total   = $select->count();
		$perPage = max(1, $perPage);
		$pages   = $total === 0 ? 1 : (int) max(1, (int) ceil($total / $perPage));
		$page    = min(max(1, $page), $pages);
		$order   = in_array($order, $allowedOrderColumns, true) ? $order : $defaultOrder;

		return [
			'items' => $this->fetchFilteredPage($select, $order, $sort, $perPage, $page, self::LIST_COLUMNS),
			'total' => $total,
		];
	}

	public function maxSortOrder(string $kind): int {
		$row = $this->select()
			->where('kind', $kind)
			->orderBy('sort_order', 'DESC')
			->limit(1)
			->fetchOne();

		return $row instanceof PublicAssetEntry ? $row->sort_order : 0;
	}

	/**
	 * @return list<PublicAssetEntry>
	 */
	public function listByKind(string $kind): array {
		return PublicAssetCatalogCache::assets($kind, function () use ($kind): array {
			/** @var list<PublicAssetEntry> */
			return $this->select()->where('kind', $kind)->orderBy('sort_order', 'ASC')->fetchAll();
		});
	}

	/**
	 * @return list<PublicAssetEntry>
	 */
	public function findDependents(int $id, string $kind): array {
		$result = [];

		foreach($this->listByKind($kind) as $entry) {
			if(in_array($id, $entry->dependsOnIds(), true)) {
				$result[] = $entry;
			}
		}

		return $result;
	}

	/**
	 * @param   array<int, int>  $sortById
	 */
	public function bulkUpdateSortOrder(array $sortById): void {
		foreach($sortById as $id => $order) {
			$entry = $this->findByPK((int) $id);
			if(!$entry instanceof PublicAssetEntry) {
				continue;
			}

			$entry->sort_order = (int) $order;
			$this->saveEntity($entry);
		}
	}

}
