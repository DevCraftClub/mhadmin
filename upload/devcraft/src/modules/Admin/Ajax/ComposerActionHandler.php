<?php

declare(strict_types=1);

namespace DevCraft\Modules\Admin\Ajax;

use DevCraft\Core\Http\AjaxRequest;
use DevCraft\Core\Http\Attribute\AccessRole;
use DevCraft\Core\Http\Attribute\RequiresSuperAdmin;
use DevCraft\Core\Http\JsonResponse;
use DevCraft\Core\Composer\PackagePolicyService;
use DevCraft\Core\Composer\ComposerDbSyncService;
use DevCraft\Core\Composer\ComposerRuntimeAdapter;
use DevCraft\Core\Composer\ComposerInstallAllPlaceholder;
use DevCraft\Core\Interfaces\AjaxHandlerInterface;
use DevCraft\Core\Logging\LogGenerator;
use DevCraft\Modules\Admin\AdminIdentity;

#[AccessRole(AccessRole::ADMIN)]
#[RequiresSuperAdmin]
final class ComposerActionHandler implements AjaxHandlerInterface {

	public function handle(AjaxRequest $request): JsonResponse {
		$actionType = (string) ($request->data['actionType'] ?? '');
		$package    = (string) ($request->data['packageName'] ?? '');
		$version    = (string) ($request->data['version'] ?? '');

		$isInstallAll = $actionType === 'install_all'
			|| ($actionType === 'install' && ComposerInstallAllPlaceholder::is($package));

		if($isInstallAll) {
			$actionType = 'install_all';
			$package    = ComposerInstallAllPlaceholder::PACKAGE;
		}

		if($actionType === '' || $package === '') {
			return JsonResponse::fail(__('Ошибка'), __('Не переданы обязательные параметры'), 'validation', 422);
		}

		$policyService = new PackagePolicyService();
		$policyError   = $policyService->validateAction($actionType, $package, $version !== ''? $version : NULL);
		if($policyError !== NULL) {
			$status = $policyError->toArray();
			LogGenerator::for(AdminIdentity::name())->log(
				__('Политика пакетов: {message}', ['{message}' => (string) $status['message']]),
				'warn',
			);

			return new JsonResponse([
				'success' => false,
				'data'    => [],
				'error'   => [
					'code'    => 'policy_violation',
					'message' => $status['message'],
					'title'   => __('Политика пакетов'),
					'detail'  => $status['details'],
				],
				'notice'  => [
					'channel' => 'notify',
					'title'   => __('Политика пакетов'),
					'message' => $status['message'],
					'type'    => 'error',
				],
			], 409);
		}

		$runtime = new ComposerRuntimeAdapter();
		$result  = match ($actionType) {
			'install_all' => $runtime->installAllFromComposerJson(),
			'install'     => $runtime->install($package, $version !== ''? $version : NULL),
			'update'      => $runtime->update($package, $version !== ''? $version : NULL),
			'remove'      => $runtime->remove($package),
			default       => NULL,
		};

		if($result === NULL) {
			return JsonResponse::fail(__('Ошибка'), __('Неизвестный тип действия'), 'validation', 422);
		}

		$data = $result->toArray();
		if($data['status'] !== 'ok') {
			LogGenerator::for(AdminIdentity::name())->log(
				__('Composer {action} {package}: {message}', [
					'{action}'  => $actionType,
					'{package}' => $package,
					'{message}' => (string) $data['message'],
				]),
				'error',
			);

			return new JsonResponse([
				'success' => false,
				'data'    => [],
				'error'   => [
					'code'    => 'composer_action_failed',
					'title'   => __('Ошибка Composer'),
					'message' => $data['message'],
					'detail'  => $data['details'],
				],
				'notice'  => [
					'channel' => 'notify',
					'title'   => __('Ошибка Composer'),
					'message' => $data['message'],
					'type'    => 'error',
				],
			], 500);
		}

		$sync = new ComposerDbSyncService();
		if($actionType === 'install_all') {
			$sync->syncFromRuntimeSnapshot();
		} else {
			$sync->applySuccessfulAction(
				$actionType,
				$package,
				$version !== ''? $version : NULL,
			);
		}

		LogGenerator::for(AdminIdentity::name())->log(
			__('Composer {action} {package}', [
				'{action}'  => $actionType,
				'{package}' => $package,
			]),
			'info',
		);

		return JsonResponse::ok($data, __('Операция Composer выполнена'));
	}

}
