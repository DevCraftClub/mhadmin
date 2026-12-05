<?php

declare(strict_types=1);

namespace DevCraft\Builders;

/**
 * Стратегия слияния SELECT-билдеров в {@see QueryCollector}.
 *
 * Сейчас в плане — только узкое слияние ({@see NarrowInQueryMergeStrategy}).
 * Умные стратегии регистрируются рядом без смены публичного API коллектора.
 */
interface QueryMergeStrategyInterface {

	/**
	 * Можно ли слить переданные билдеры в один запрос.
	 *
	 * @param   list<QueryBuilder>  $builders
	 */
	public function canMerge(array $builders): bool;

	/**
	 * Собирает один билдер вместо группы.
	 *
	 * @param   list<QueryBuilder>  $builders
	 */
	public function merge(array $builders): QueryBuilder;

	/**
	 * Раскладывает строки объединённого ответа по исходным билдерам.
	 *
	 * @param   list<array<string, mixed>>  $rows
	 * @param   list<QueryBuilder>          $builders
	 *
	 * @return list<list<array<string, mixed>>>
	 */
	public function redistribute(array $rows, array $builders): array;

}
