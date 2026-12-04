<?php
//===============================================================
// Файл: Application.php                                        =
// Путь: devcraft/src/classes/Application.php                   =
// Последнее изменение: 2026-06-13 19:29:35                     =
// ==============================================================
// Автор: Maxim Harder <dev@devcraft.club> © 2024 - 2026        =
// Сайт: https://devcraft.club                                  =
// Телеграм: http://t.me/MaHarder                               =
// ==============================================================
// Менять на свой страх и риск!                                 =
// Код распространяется по лицензии MIT                         =
//===============================================================

declare(strict_types=1);

namespace DevCraft\Core;

use Throwable;
use Twig\Environment;
use DevCraft\Core\Config\Paths;
use DevCraft\Core\Admin\Router;
use DevCraft\Enums\AdminErrorKind;
use DevCraft\Core\Cache\CacheControl;
use DevCraft\Core\Module\Registry;
use DevCraft\Core\Module\ModulePsr4Registrar;
use DevCraft\Core\Twig\EnvironmentFactory;
use DevCraft\Core\Admin\AdminErrorRenderer;
use DevCraft\Core\Database\DatabaseGateway;
use DevCraft\Core\Exception\DevCraftException;
use DevCraft\Core\Module\PluginContext;
use DevCraft\Core\Support\AdminAccess;
use DevCraft\Core\Support\AssetsCheckerService;
use DevCraft\Core\Support\DataManager;
use DevCraft\Core\Support\ExceptionDetailFormatter;
use DevCraft\Core\Config\DevCraftConfig;
use DevCraft\Core\Debug\DebugHooks;
use DevCraft\Core\Logging\LogGenerator;
use DevCraft\Modules\Admin\AdminIdentity;

/**
 * Главный контейнер приложения DevCraft (Singleton).
 *
 * Инициализирует реестр модулей, Twig и лениво предоставляет сервисы
 * базы данных и проверки ассетов. Загрузка DLE-данных — static
 * {@see \DevCraft\Core\Support\DataLoaderService} / {@see \DevCraft\Core\Support\DleDataService}.
 *
 * @package    DevCraft
 * @since      200.4.0
 * @subpackage Core
 */
final class Application {

	/**
	 * Единственный экземпляр приложения.
	 *
	 * @since 200.4.0
	 * @var self|null
	 */
	private static ?self $instance = NULL;

	/**
	 * Признак завершённой инициализации ядра.
	 *
	 * @since 200.4.0
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Реестр модулей DevCraft.
	 *
	 * @since 200.4.0
	 * @var Registry|null
	 */
	private ?Registry $registry = NULL;

	/**
	 * Экземпляр Twig для рендеринга шаблонов.
	 *
	 * @since 200.4.0
	 * @var Environment|null
	 */
	private ?Environment $twig = NULL;

	/**
	 * Шлюз доступа к базе данных через Cycle ORM.
	 *
	 * @since 200.4.0
	 * @var DatabaseGateway|null
	 */
	private ?DatabaseGateway $database = NULL;

	/**
	 * Сервис проверки целостности публичных ассетов.
	 *
	 * @since 200.4.0
	 * @var AssetsCheckerService|null
	 */
	private ?AssetsCheckerService $assetsChecker = NULL;

	/**
	 * Закрывает прямое создание экземпляра; используйте {@see instance()}.
	 *
	 * @since 200.4.0
	 */
	private function __construct() {}

	/**
	 * Возвращает единственный экземпляр приложения DevCraft.
	 *
	 * @since 200.4.0
	 *
	 * @return self Экземпляр приложения.
	 * @example
	 *        $app = Application::instance();
	 *
	 */
	public static function instance(): self {
		return self::$instance ??= new self();
	}

	/**
	 * Возвращает окружение Twig с подключённым расширением перевода.
	 *
	 * @since 200.4.0
	 *
	 * @return Environment Настроенный экземпляр Twig.
	 * @example
	 *        $html = Application::instance()->twig()->render('core/dashboard.twig', $ctx);
	 *
	 */
	public function twig(): Environment {
		$this->boot();

		if($this->twig === NULL) {
			$this->twig = EnvironmentFactory::create();
		}

		EnvironmentFactory::ensureTranslationExtension($this->twig);

		return $this->twig;
	}

	/**
	 * Однократная инициализация путей и реестра модулей.
	 * Twig поднимается лениво в {@see twig()} — публичные теги assets не платят за шаблоны.
	 *
	 * @since 200.4.0
	 *
	 * @example
	 *     Application::instance()->boot();
	 */
	public function boot(): void {
		if($this->booted) {
			return;
		}

		DebugHooks::mark('devcraft_boot_start');

		Paths::register();
		$this->registry = new Registry();
		$this->booted   = true;
		// После booted: загрузка манифестов может снова вызвать boot() (БД и т.п.).
		ModulePsr4Registrar::registerAll();
		DebugHooks::mark('devcraft_psr4');

		// Админка DLE: ранний хук. Публичный boot панели — позже (есть $member_id),
		// из PublicAssetTagService / runAdmin — иначе SQL собирали бы у всех гостей.
		DebugHooks::hookDleAdmin();

		if(!DebugHooks::isBooted()) {
			DebugHooks::boot('public');
		}

		DebugHooks::mark('devcraft_boot_end');
	}

	/**
	 * Запускает обработку запроса админ-модуля DevCraft.
	 *
	 * Определяет action из GET-параметров, загружает контекст плагина
	 * и передаёт управление маршрутизатору; ошибки отображает через AdminErrorRenderer.
	 *
	 * @since 200.4.0
	 *
	 * @param   string       $moduleDir  Имя каталога модуля относительно DEVCRAFT_MODULES.
	 * @param   string|null  $mod        Переопределение идентификатора модуля в URL (необязательно).
	 *
	 * @example
	 *        Application::instance()->runAdmin('Admin', 'devcraft');
	 *
	 */
	public function runAdmin(string $moduleDir, ?string $mod = NULL): void {
		$this->boot();

		// ?dc_debug=1 до страницы — иначе boot панели и сбор SQL не успевают. Только группа 1.
		if(isset($_GET['dc_debug']) && (string) $_GET['dc_debug'] === '1' && AdminAccess::isSuperAdmin()) {
			$_SESSION['dc_debug'] = true;
		}

		DebugHooks::boot('admin');
		DebugHooks::mark('run_admin_start');

		$action = '';

		if(isset($_GET['action']) && (string) $_GET['action'] !== '') {
			$action = (string) $_GET['action'];
		} elseif(isset($_GET['sites']) && (string) $_GET['sites'] !== '') {
			$action = (string) $_GET['sites'];
		}

		$errorRenderer = new AdminErrorRenderer();
		$plugin        = NULL;

		try {
			$plugin = $this->registry()->forModuleDir($moduleDir, $mod);

			if($action === 'clear_cache') {
				$this->handleClearCacheAction($plugin?->mod() ?? ($mod ?? AdminIdentity::mod()), $plugin);

				return;
			}

			if($plugin === NULL) {
				$errorRenderer->render(
					AdminErrorKind::Generic,
					__('Ошибка конфигурации'),
					__('Манифест плагина не найден или недействителен.'),
					503,
					__('Проверьте каталог модуля «{mod}» и файл manifest.php.', ['{mod}' => $moduleDir]),
				);

				return;
			}

			if(!AdminAccess::allowsSection($plugin->mod())) {
				$errorRenderer->render(
					AdminErrorKind::Generic,
					__('Ошибка'),
					__('Недостаточно прав'),
					403,
					NULL,
					$plugin,
				);

				return;
			}

			(new Router())->dispatch($plugin, $action);
		} catch(DevCraftException $exception) {
			LogGenerator::for($plugin?->moduleData()->name ?? 'DevCraft')->log($exception->getMessage(), 'error');
			$errorRenderer->render(
				AdminErrorKind::Generic,
				__('Ошибка'),
				$exception->getMessage(),
				403,
				NULL,
				$plugin,
			);
		} catch(Throwable $exception) {
			LogGenerator::for($plugin?->moduleData()->name ?? 'DevCraft')->log(
				$exception::class . ': ' . $exception->getMessage(),
				'error',
			);
			$detail = (new ExceptionDetailFormatter($this->registry))->format($exception);

			$errorRenderer->render(
				AdminErrorKind::ServerError,
				__('Внутренняя ошибка'),
				__('Что-то пошло не так. Повторите попытку позже.'),
				500,
				$detail,
				$plugin,
			);
		}
	}

	/**
	 * Очищает кэш DLE и DevCraft, затем возвращает на указанный раздел или на главную.
	 *
	 * @since 200.4.2
	 */
	private function handleClearCacheAction(string $mod, ?PluginContext $plugin = NULL): void {
		global $dle_login_hash;

		$requestHash = (string) ($_REQUEST['user_hash'] ?? '');
		$sessionHash = (string) ($dle_login_hash ?? '');

		if($requestHash === '' || $sessionHash === '' || $requestHash !== $sessionHash) {
			(new AdminErrorRenderer())->render(
				AdminErrorKind::Generic,
				__('Ошибка'),
				__('Недопустимый хеш сессии. Обновите страницу и повторите.'),
				403,
				NULL,
				$plugin,
			);

			return;
		}

		if(function_exists('clear_cache')) {
			clear_cache();
		}

		CacheControl::clearCache('all');
		DataManager::clearCacheContents(Paths::cache());
		DataManager::resetManifestCache();
		DevCraftConfig::resetCache();

		$return = (string) ($_GET['return'] ?? '');

		if($return === '' || preg_match('/^[a-z0-9_-]{1,64}$/i', $return) !== 1 || $return === 'clear_cache') {
			$return = 'dashboard';
		}

		$target = '?mod=' . rawurlencode($mod) . '&action=' . rawurlencode($return);
		header('Location: ' . $target);
		exit;
	}

	/**
	 * Возвращает реестр модулей после автоматической инициализации ядра.
	 *
	 * @since 200.4.0
	 *
	 * @return Registry Реестр активных модулей.
	 * @example
	 *        $registry = Application::instance()->registry();
	 *
	 */
	public function registry(): Registry {
		$this->boot();

		return $this->registry;
	}

	/**
	 * Возвращает шлюз базы данных, создавая его при первом обращении.
	 *
	 * @since 200.4.0
	 *
	 * @return DatabaseGateway Шлюз Cycle ORM для DevCraft.
	 *
	 * @throws DevCraftException Если реестр модулей не инициализирован.
	 * @example
	 *        $db = Application::instance()->database();
	 *
	 */
	public function database(): DatabaseGateway {
		$this->boot();

		if($this->registry === NULL) {
			throw new DevCraftException(__('Реестр DevCraft не инициализирован.'));
		}

		return $this->database ??= new DatabaseGateway($this->registry);
	}

	/**
	 * Подключает перехват Cycle SQL, если панель уже запущена и шлюз создан.
	 *
	 * @since 200.4.2
	 */
	public function notifyDebugSqlTap(): void {
		$this->database?->enableCycleSqlTap();
	}

	/**
	 * Возвращает сервис проверки публичных ассетов DevCraft.
	 *
	 * @since 200.4.0
	 *
	 * @return AssetsCheckerService Сервис AssetsChecker.
	 * @example
	 *        $checker = Application::instance()->assetsChecker();
	 *
	 */
	public function assetsChecker(): AssetsCheckerService {
		$this->boot();

		return $this->assetsChecker ??= new AssetsCheckerService();
	}

	/**
	 * Возвращает публичный URL каталога core/assets шаблонов DevCraft.
	 *
	 * @since 200.4.0
	 *
	 * @return string URL с завершающим слэшем.
	 * @example
	 *        $cssUrl = Application::instance()->public_asset_url() . 'css/admin.css';
	 *
	 */
	public function public_asset_url(): string {
		return str_replace(ROOT_DIR, Paths::base(), Paths::templates()) . '/core/assets/';
	}

	/**
	 * Возвращает базовый URL каталога Public модуля (JS/CSS из manifest assets).
	 *
	 * @since 200.4.0
	 *
	 * @param   string  $modulePath  Абсолютный путь к корню модуля.
	 *
	 * @return string URL каталога Public с завершающим слэшем.
	 * @example
	 *        $jsUrl = Application::instance()->modulePublicAssetUrl($plugin->modulePath()) . 'app.js';
	 *
	 */
	public function modulePublicAssetUrl(string $modulePath): string {
		return str_replace(ROOT_DIR, Paths::base(), rtrim($modulePath, '/\\')) . '/Public/';
	}

}
