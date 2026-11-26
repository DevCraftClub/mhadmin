<?php

declare(strict_types=1);

namespace DevCraft\Builders;

/**
 * Узкое слияние: одна таблица, одни колонки/order/limit/offset,
 * условия совпадают кроме равенства по одному ключу → `IN (...)`.
 */
final class NarrowInQueryMergeStrategy implements QueryMergeStrategyInterface {

	public function canMerge(array $builders): bool {
		return $this->analyze($builders) !== null;
	}

	public function merge(array $builders): QueryBuilder {
		$analysis = $this->analyze($builders);

		if($analysis === null) {
			throw new \InvalidArgumentException('Билдеры нельзя слить узким IN-слиянием');
		}

		['template' => $template, 'key' => $key, 'values' => $values] = $analysis;

		$merged = QueryBuilder::create($template->getTable())
			->withColumns($template->getColumns())
			->withConditions($this->sharedConditions($template->getConditions(), $key))
			->withConditionsItem($key, ['op' => 'in', 'value' => array_values($values)]);

		$order = $template->getOrder();

		if($order !== []) {
			$merged = $merged->withOrder($order);
		}

		$limit = $template->getLimit();

		if($limit !== null) {
			$merged = $merged->withLimit($limit);
		}

		$offset = $template->getOffset();

		if($offset !== null) {
			$merged = $merged->withOffset($offset);
		}

		return $merged;
	}

	public function redistribute(array $rows, array $builders): array {
		$analysis = $this->analyze($builders);

		if($analysis === null) {
			return array_map(static fn (): array => [], $builders);
		}

		$key = $analysis['key'];
		$out = [];

		foreach($builders as $builder) {
			$want = $builder->getConditions()[$key] ?? null;
			$slot = [];

			foreach($rows as $row) {
				if(!is_array($row) || !array_key_exists($key, $row)) {
					continue;
				}

				if($this->sameScalar($row[$key], $want)) {
					$slot[] = $row;
				}
			}

			$out[] = $slot;
		}

		return $out;
	}

	/**
	 * @param   list<QueryBuilder>  $builders
	 *
	 * @return array{template: QueryBuilder, key: string, values: list<mixed>}|null
	 */
	private function analyze(array $builders): ?array {
		if(count($builders) < 2) {
			return null;
		}

		$template = $builders[0];
		$table    = $template->getTable();
		$baseCond = $template->getConditions();

		if($table === '' || !$this->isPlainEqualityMap($baseCond)) {
			return null;
		}

		$columns = $template->getColumns();
		$order   = $this->normalizeOrder($template->getOrder());
		$limit   = $template->getLimit();
		$offset  = $template->getOffset();
		$keys    = array_keys($baseCond);

		// LIMIT/OFFSET на слитном IN искажает слоты (N×LIMIT 1 → один LIMIT 1 на группу).
		if($limit !== null || $offset !== null) {
			return null;
		}

		foreach($builders as $builder) {
			if($builder->getTable() !== $table) {
				return null;
			}

			if($builder->getColumns() !== $columns) {
				return null;
			}

			if($this->normalizeOrder($builder->getOrder()) !== $order) {
				return null;
			}

			if($builder->getLimit() !== null || $builder->getOffset() !== null) {
				return null;
			}

			$cond = $builder->getConditions();

			if(!$this->isPlainEqualityMap($cond) || array_keys($cond) !== $keys) {
				return null;
			}
		}

		$diffKey = null;

		foreach($builders as $builder) {
			$cond = $builder->getConditions();

			foreach($cond as $column => $value) {
				if($this->sameScalar($baseCond[$column], $value)) {
					continue;
				}

				if($diffKey !== null && $diffKey !== $column) {
					return null;
				}

				$diffKey = $column;
			}
		}

		if($diffKey === null) {
			return null;
		}

		$values = [];

		foreach($builders as $builder) {
			$cond = $builder->getConditions();

			foreach($cond as $column => $value) {
				if($column === $diffKey) {
					continue;
				}

				if(!$this->sameScalar($baseCond[$column], $value)) {
					return null;
				}
			}

			$values[] = $cond[$diffKey];
		}

		$unique = [];

		foreach($values as $value) {
			$unique[serialize($value)] = true;
		}

		if(count($unique) < 2) {
			return null;
		}

		return [
			'template' => $template,
			'key'      => $diffKey,
			'values'   => array_values($values),
		];
	}

	/**
	 * @param   array<string, mixed>  $conditions
	 * @param   string                $excludeKey
	 *
	 * @return array<string, mixed>
	 */
	private function sharedConditions(array $conditions, string $excludeKey): array {
		$shared = $conditions;
		unset($shared[$excludeKey]);

		return $shared;
	}

	/**
	 * @param   array<string, mixed>  $conditions
	 */
	private function isPlainEqualityMap(array $conditions): bool {
		if($conditions === []) {
			return false;
		}

		foreach($conditions as $column => $value) {
			if(!is_string($column) || $column === '' || $column === '_or') {
				return false;
			}

			if(is_array($value)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param   array<string, mixed>  $order
	 *
	 * @return array<string, string>
	 */
	private function normalizeOrder(array $order): array {
		$normalized = [];

		foreach($order as $column => $direction) {
			$normalized[(string) $column] = is_object($direction) && property_exists($direction, 'value')
				? (string) $direction->value
				: (string) $direction;
		}

		return $normalized;
	}

	private function sameScalar(mixed $a, mixed $b): bool {
		return $a == $b; // ponytail: id из SQL может быть строкой
	}

}
