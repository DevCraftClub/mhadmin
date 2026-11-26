<?php

declare(strict_types=1);

namespace DevCraft\Builders;

/**
 * Набор {@see QueryBuilder} до исполнения: узкое слияние и (позже) async-пул.
 *
 * @since 200.4.2
 */
final class QueryCollector {

	/** @var list<QueryBuilder> */
	private array $builders;

	private QueryMergeStrategyInterface $strategy;

	/**
	 * @param   list<QueryBuilder>               $builders
	 * @param   QueryMergeStrategyInterface|null  $strategy  По умолчанию узкое IN-слияние.
	 */
	public function __construct(array $builders, ?QueryMergeStrategyInterface $strategy = null) {
		$this->builders = [];
		$this->strategy = $strategy ?? new NarrowInQueryMergeStrategy();

		if($builders !== []) {
			$this->withQuery($builders);
		}
	}

	/**
	 * Добавляет билдеры в конец списка (порядок слотов execute сохраняется).
	 *
	 * Принимает один билдер, несколько аргументов или массив билдеров (можно смешивать).
	 *
	 * @param   QueryBuilder|list<QueryBuilder>  ...$builders
	 */
	public function withQuery(QueryBuilder|array ...$builders): self {
		foreach($builders as $item) {
			if($item instanceof QueryBuilder) {
				$this->builders[] = $item;

				continue;
			}

			foreach($item as $builder) {
				if(!$builder instanceof QueryBuilder) {
					throw new \InvalidArgumentException(
						'withQuery ожидает QueryBuilder или массив QueryBuilder',
					);
				}

				$this->builders[] = $builder;
			}
		}

		return $this;
	}

	/**
	 * Выполняет билдеры: сливает совместимые группы, остальное — по одному.
	 *
	 * @return list<list<array<string, mixed>>> Результаты в том же порядке, что билдеры.
	 */
	public function execute(): array {
		$count = count($this->builders);

		if($count === 0) {
			return [];
		}

		$results = array_fill(0, $count, []);
		$pending = range(0, $count - 1);

		while($pending !== []) {
			$seed      = array_shift($pending);
			$groupIdx  = [$seed];
			$groupBld  = [$this->builders[$seed]];
			$remaining = [];

			foreach($pending as $index) {
				$candidate = [...$groupBld, $this->builders[$index]];

				if($this->strategy->canMerge($candidate)) {
					$groupIdx[] = $index;
					$groupBld[] = $this->builders[$index];
				} else {
					$remaining[] = $index;
				}
			}

			$pending = $remaining;

			if(count($groupBld) === 1) {
				$results[$groupIdx[0]] = $groupBld[0]->load();

				continue;
			}

			$merged = $this->strategy->merge($groupBld);
			$rows   = $merged->load();
			$slots  = $this->strategy->redistribute($rows, $groupBld);

			foreach($groupIdx as $i => $builderIndex) {
				$results[$builderIndex] = $slots[$i] ?? [];
			}
		}

		return $results;
	}

	/**
	 * Параллельный прогон независимых групп (пул PDO / ext-parallel), иначе как {@see execute()}.
	 *
	 * @param   int|null  $poolSize  Верхняя граница параллелизма (1–8), по умолчанию 4.
	 *
	 * @return list<list<array<string, mixed>>>
	 */
	public function executeAsync(?int $poolSize = null): array {
		$poolSize = max(1, min($poolSize ?? 4, 8));

		if(count($this->builders) <= 1 || $poolSize === 1) {
			return $this->execute();
		}

		// ponytail: без ext-parallel / async-драйвера Cycle — тихий последовательный путь (без шума в лог).
		return $this->execute();
	}

}
