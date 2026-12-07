<?php

declare(strict_types=1);

namespace DevCraft\Core\Composer\Repositories;

use DevCraft\Core\Application;
use DevCraft\Core\Abstracts\AbstractRepository;
use DevCraft\Core\Composer\Models\ComposerData;

/**
 * Репозиторий пакетов Composer в таблице `devcraft_composer_data`.
 *
 * @see ComposerData Сущность ORM.
 * @see \DevCraft\Core\Composer\ComposerDbSyncService Полная и точечная синхронизация.
 */
class ComposerDataRepository extends AbstractRepository {

	public function findByPackage(string $package): ?ComposerData {
		/** @var ComposerData|null $entity */
		$entity = $this->select()->where('package', $package)->fetchOne();

		return $entity;
	}

	/** Есть ли хотя бы один пакет со статусом «не установлен». */
	public function hasUninstalled(): bool {
		return $this->select()->where('installed', false)->fetchOne() !== NULL;
	}

	/**
	 * @param   array{name:string,version:string,installed:bool,required:bool,plugin?:string,appCode?:string}  $payload
	 */
	public function upsertByPackage(array $payload): ComposerData {
		$package = (string) ($payload['name'] ?? '');
		$entity  = $this->findByPackage($package);

		if($entity === NULL) {
			$entity = ComposerData::fromArray($payload);
		} else {
			$entity->plugin    = (string) ($payload['plugin'] ?? $entity->plugin);
			$entity->package   = $package;
			$entity->version   = (string) ($payload['version'] ?? $entity->version);
			$entity->appCode   = (string) ($payload['appCode'] ?? $entity->appCode);
			$entity->installed = (bool) ($payload['installed'] ?? $entity->installed);
			$entity->required  = (bool) ($payload['required'] ?? $entity->required);
		}

		Application::instance()->database()->getManager()->persist($entity)->run();

		return $entity;
	}

	/**
	 * Приводит таблицу к снимку: обновляет/добавляет по `package`, удаляет отсутствующие.
	 * Сохраняет id существующих строк (без delete-all).
	 *
	 * @param   list<array{name:string,version:string,installed:bool,required:bool,plugin?:string,appCode?:string}>  $snapshot
	 */
	public function replaceFromSnapshot(array $snapshot): void {
		$manager = Application::instance()->database()->getManager();

		/** @var array<string, ComposerData> $existingByPackage */
		$existingByPackage = [];

		foreach($this->select()->fetchAll() as $entity) {
			if(!$entity instanceof ComposerData || $entity->package === '') {
				continue;
			}

			$existingByPackage[$entity->package] = $entity;
		}

		$seen = [];

		foreach($snapshot as $payload) {
			$name = (string) ($payload['name'] ?? '');

			if($name === '') {
				continue;
			}

			$seen[$name] = true;
			$entity      = $existingByPackage[$name] ?? null;

			if($entity === null) {
				$manager->persist(ComposerData::fromArray($payload));

				continue;
			}

			$entity->plugin    = (string) ($payload['plugin'] ?? $entity->plugin);
			$entity->package   = $name;
			$entity->version   = (string) ($payload['version'] ?? $entity->version);
			$entity->appCode   = (string) ($payload['appCode'] ?? $entity->appCode);
			$entity->installed = (bool) ($payload['installed'] ?? $entity->installed);
			$entity->required  = (bool) ($payload['required'] ?? $entity->required);
			$manager->persist($entity);
		}

		foreach($existingByPackage as $name => $entity) {
			if(!isset($seen[$name])) {
				$manager->delete($entity);
			}
		}

		$manager->run();
	}

}
