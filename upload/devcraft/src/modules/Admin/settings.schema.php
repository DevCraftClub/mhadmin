<?php
//===============================================================
// Файл: settings.schema.php                                    =
// Путь: devcraft/src/modules/Admin/settings.schema.php         =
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

use DevCraft\Modules\Admin\AdminIdentity;

use DevCraft\Core\Config\Paths;
use DevCraft\Core\Enums\FormLayout;
use DevCraft\Core\I18n\Translation;
use DevCraft\Form\FormSchemaBuilder;

/**
 * Схема настроек модуля DevCraft Admin для SettingsFormService.
 *
 * @package    DevCraft
 * @since      200.4.0
 * @subpackage Modules.Admin
 */
$logsSaveTypesDescr = __('Какие типы записывать в файл, БД и Telegram:')
                     . '<ul>'
                     . __('<li><b>Все</b> — сохранять все типы логов</li>')
                     . __('<li><b>Ошибки</b> — только ошибки</li>')
                     . __('<li><b>Информация</b> — только info</li>')
                     . __('<li><b>Уведомления</b> — только notice</li>')
                     . __('<li><b>Предупреждения</b> — только warning</li>')
                     . __('<li><b>Критические ошибки</b> — только critical</li>')
                     . __('<li><b>Отладка</b> — только debug</li>')
                     . '</ul><br>'
                     . __('При включённом debug DevCraft сохраняются все типы независимо от выбора.<br>')
                     . __('Если выбрано «Все», остальные выбранные значения игнорируются');

$debugToolbarGroupOptions = [];
$accessRoleGroupOptions   = [];
global $user_group;
if(is_array($user_group ?? null)) {
	foreach($user_group as $groupId => $group) {
		if(!is_array($group)) {
			continue;
		}

		$label = (string) ($group['group_name'] ?? $groupId);
		$accessRoleGroupOptions[(string) $groupId] = $label;

		if(!empty($group['allow_admin'])) {
			$debugToolbarGroupOptions[(string) $groupId] = $label;
		}
	}
}

if($debugToolbarGroupOptions === []) {
	$debugToolbarGroupOptions = ['1' => __('Администраторы')];
}

if($accessRoleGroupOptions === []) {
	$accessRoleGroupOptions = [
		'1' => __('Администраторы'),
		'2' => __('Гости'),
		'3' => __('Пользователи'),
		'4' => '4',
		'5' => '5',
	];
}

return FormSchemaBuilder::create(AdminIdentity::code())
                        ->layout(FormLayout::TABS)
                        ->section(__('Общие'))
	                        ->number('list_count', __('Количество объектов'))
		                        ->description(
			                        __('Введите количество объектов, которые будут отображены в списках, таблицах и т.д. ')
			                        . __('Это глобальное значение для всех модулей автора. ')
			                        . __('При пустом значении будут браться значения из настройки движка ')
			                        . __('«Количество отображаемых новостей на страницу».'),
		                        )
		                        ->filter(FILTER_VALIDATE_INT)
	                        ->number('cache_timer', __('Время хранения кеша'))
		                        ->description(
			                        __('Введите время в минутах, сколько кеш запросов должен быть сохранён на сервере. ')
			                        . __('При запросе скрипт будет проверять, когда был создан файл кеша, ')
			                        . __('и если он будет превышать заданный лимит, то кеш будет пересоздан.<br>')
			                        . __('<b><i>По умолчанию: 1440 минут (1 сутки)</i></b>'),
		                        )
		                        ->filter(FILTER_VALIDATE_INT)
		                        ->default(1440)
	                        ->select('language', __('Язык админки'))
		                        ->description(__('Данная опция позволит использовать админпанель и модули на разных языках'))
								->options(array_column(Translation::getFormattedLanguageList(), 'name', 'tag'))
		                        ->default('ru_RU')
	                        ->select('theme', __('Тема оформления админки'))
	                            ->description(__('Пока можно выбирать между светлой (стандартной) и тёмной. Сохраните и обновите страницу'))
		                        ->options([
			                        'light' => __('Светлая'),
			                        'dark'  => __('Тёмная'),
		                        ])
		                        ->default('light')
	                        ->checkbox('admin_gravatar', __('Аватар через Gravatar'))
		                        ->description(
			                        __('Если в профиле DLE вместо файла указан e-mail, верхняя панель может запросить картинку на gravatar.com. ')
			                        . __('При этом адрес уходит третьей стороне. По умолчанию выкл.'),
		                        )
		                        ->default(false)
                        ->section(__('Публичные ресурсы'))
	                        ->checkbox('public_assets_compress', __('Компрессия публичных стилей и скриптов'))
		                        ->description(
			                        __('При включении CSS и JS оболочки объединяются и минифицируются в кэш-файлы. ')
			                        . __('При выключении каждый файл подключается отдельным тегом.'),
		                        )
		                        ->default(true)
	                        ->hidden('public_assets_list_manually_ordered_css', '')
		                        ->default(false)
	                        ->hidden('public_assets_list_manually_ordered_js', '')
		                        ->default(false)
	                        ->hidden('public_assets_list_manually_ordered_meta', '')
		                        ->default(false)
                        ->section(__('Отладка'))
	                        ->checkbox('debug', __('Режим отладки'))
		                        ->description(
			                        __('Подробные диагностические сообщения в консоль браузера, error_log сервера и журнал (тип debug). ')
			                        .
			                        __('Для разовой проверки без сохранения настроек: <code>?dc_debug=1</code> (сессия DLE, действует во всех вкладках браузера).'),
		                        )
		                        ->default(false)
	                        ->checkbox('debug_toolbar', __('Показывать панель отладки'))
		                        ->description(
			                        __('Нижняя панель с SQL-запросами ($db, Cycle и прочие). Не зависит от «Режим отладки» и <code>?dc_debug=1</code> — достаточно этой настройки, группы и места показа. По умолчанию выключено.'),
		                        )
		                        ->default(false)
	                        ->checkbox('debug_toolbar_admin', __('Панель в админке'))
		                        ->description(__('Показывать панель на всех страницах admin.php: настройки DLE, чужие модули и DevCraft.'))
		                        ->default(false)
	                        ->checkbox('debug_toolbar_public', __('Панель на сайте'))
		                        ->description(__('Показывать панель на публичных страницах сайта. Сбор SQL только у разрешённых групп.'))
		                        ->default(false)
	                        ->multi('debug_toolbar_groups', __('Группы с доступом к панели'))
		                        ->description(
			                        __('Панель видна только выбранным группам. По умолчанию — администраторы. ')
			                        . __('Если не выбрано ни одной группы, панель скрыта для всех. ')
			                        . __('В списке только группы с доступом в админку: панель показывает SQL-запросы.'),
		                        )
		                        ->options($debugToolbarGroupOptions)
		                        ->default('1')
	                        ->multi('debug_toolbar_panels', __('Источники SQL в панели'))
		                        ->description(
			                        __('Какие вкладки показывать в панели. Вкладка All собирает выбранные источники. ')
			                        . __('Если ничего не выбрано — SQL-вкладки пустые, остаётся только время запроса.'),
		                        )
		                        ->options([
			                        'dle'   => __('$db (DLE)'),
			                        'cycle' => __('Cycle ORM'),
			                        'other' => __('Прочие'),
		                        ])
		                        ->default('dle cycle other')
                        ->section(__('Пути'))
	                        ->text('cache_path', __('Путь до кеша файлов'))
		                        ->description(
			                        __('Укажите путь, где будут храниться файлы кеша.<br>По умолчанию: <code>{path}</code>',
				                        ['{path}' => str_replace(ROOT_DIR, '', Paths::cache())]),
		                        )
		                        ->default(str_replace(ROOT_DIR, '', Paths::cache()))
	                        ->text('locales_path', __('Путь до файлов языков'))
		                        ->description(
			                        __('Укажите путь, откуда будут браться языковые файлы.<br>По умолчанию: <code>{path}</code>',
				                        ['{path}' => str_replace(ROOT_DIR, '', Paths::locales())]),
		                        )
		                        ->default(str_replace(ROOT_DIR, '', Paths::locales()))
	                        ->text('plugin_exports_path', __('Путь экспорта плагинов'))
		                        ->description(
			                        __('Каталог для install.xml / ZIP при вызове SDK <code>PluginPresenter::export()</code> без явного <code>$path</code>.<br>По умолчанию: <code>{path}</code>',
				                        ['{path}' => str_replace(ROOT_DIR, '', Paths::cache() . '/plugin_exports')]),
		                        )
		                        ->default(str_replace(ROOT_DIR, '', Paths::cache() . '/plugin_exports'))
		                ->section(__('Логирование'))
	                        ->checkbox('logs', __('Включить логирование?'))
		                        ->description(__('При включенном параметре будет создавать текстовые логи в папке <b>{path}</b>',
			                        ['{path}' => str_replace(ROOT_DIR, '', Paths::logs())]))
		                        ->default(false)
	                        ->checkbox('logs_db', __('Сохранять логи в базе данных?'))
		                        ->description(__('При включённом параметре все логи будут сохраняться в базу данных'))
		                        ->default(false)
	                        ->checkbox('logs_telegram', __('Отправлять логи в телеграм?'))
		                        ->description(
			                        __('При включённом параметре и заполненных полях ниже — скрипт будет отправлять логи в ваш телеграм-канал. ')
			                        . __('В сообщения могут попасть персональные данные и пути сервера: это передача третьей стороне (Telegram). Включайте только при необходимости и по правилам вашей юрисдикции.'),
		                        )
		                        ->default(false)
	                        ->text('logs_telegram_api', __('API ключ бота'))
		                        ->description(
			                        __('API ключ бота, который можно получить у <a href="https://t.me/BotFather" target="_blank" rel="noopener">@BotFather</a>, более детальная информация <a href="https://readme.devcraft.club/latest/dev/telegramposting/bot/" target="_blank" rel="noopener">здесь</a>.'),
		                        )
		                    ->text('logs_telegram_channel', __('Канал телеграма'))
		                        ->description(
			                        __('Как получить ID канала можно узнать <a href="https://readme.devcraft.club/latest/dev/telegramposting/bot/#_5" target="_blank" rel="noopener">здесь</a>.'),
		                        )
	                        ->multi('logs_save_types', __('Тип сохраняемых логов'))
		                        ->description($logsSaveTypesDescr)
		                        ->options([
			                        'all'      => __('Все'),
			                        'error'    => __('Ошибки'),
			                        'info'     => __('Информация'),
			                        'notice'   => __('Уведомления'),
			                        'warning'  => __('Предупреждения'),
			                        'critical' => __('Критические ошибки'),
			                        'debug'    => __('Отладка'),
		                        ])
		                        ->default('all')
                        ->section(__('Роли доступа AJAX'))
	                        ->multi('access_role_admin', __('Роль admin'))
		                        ->description(
			                        __('Группы для внутренних методов DC AP. Иерархия: admin ⊃ mod ⊃ public ⊃ guest. ')
			                        . __('Без AccessRole у обработчика: admin/mod → admin; public → guest. ')
			                        . __('Стадии URL — только маршрут. По умолчанию: группа 1.'),
		                        )
		                        ->options($accessRoleGroupOptions)
		                        ->default('1')
	                        ->multi('access_role_mod', __('Роль mod'))
		                        ->description(__('Методы вне сателлита DC AP. По умолчанию: группа 2.'))
		                        ->options($accessRoleGroupOptions)
		                        ->default('2')
	                        ->multi('access_role_public', __('Роль public'))
		                        ->description(__('Авторизованный пользователь сайта. По умолчанию: группы 3 и 4.'))
		                        ->options($accessRoleGroupOptions)
		                        ->default('3,4')
	                        ->multi('access_role_guest', __('Роль guest'))
		                        ->description(
			                        __('Без сессии DLE (cron и снаружи): CSRF/вход не требуются на стадии public. ')
			                        . __('На стадии public проверка роли guest пропускает без списка групп; на admin/mod — как admin. ')
			                        . __('Список групп здесь справочный. По умолчанию: группа 5.'),
		                        )
		                        ->options($accessRoleGroupOptions)
		                        ->default('5')
                        ->build();
