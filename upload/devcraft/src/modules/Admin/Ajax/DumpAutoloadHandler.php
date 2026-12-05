<?php

declare(strict_types=1);

namespace DevCraft\Modules\Admin\Ajax;

use DevCraft\Core\Http\AjaxRequest;
use DevCraft\Core\Http\Attribute\AccessRole;
use DevCraft\Core\Http\Attribute\RequiresSuperAdmin;
use DevCraft\Core\Http\JsonResponse;
use DevCraft\Core\Interfaces\AjaxHandlerInterface;
use DevCraft\Core\Composer\ComposerRuntimeAdapter;
use DevCraft\Core\Logging\LogGenerator;
use DevCraft\Modules\Admin\AdminIdentity;

#[AccessRole(AccessRole::ADMIN)]
#[RequiresSuperAdmin]
final class DumpAutoloadHandler implements AjaxHandlerInterface {

	public function handle(AjaxRequest $request): JsonResponse {
		$result = (new ComposerRuntimeAdapter())->dumpAutoload()->toArray();
		if($result['status'] !== 'ok') {
			return JsonResponse::fail(__('Ошибка Composer'), $result['message'], 'composer_dump_failed', 500, [
				'detail' => $result['details'],
			]);
		}

		LogGenerator::for(AdminIdentity::name())->log(__('Autoload успешно обновлён'), 'info');

		return JsonResponse::ok($result, __('Autoload успешно обновлён'));
	}

}
