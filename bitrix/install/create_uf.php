<?php
/**
 * Поле «Email-рассылки» (UF_CRM_MAILING_STATE) для контактов и лидов; повторный запуск
 * добавляет недостающие значения (27.11.2026 — «Уволен (корп. почта закрыта)», FIRED).
 *   sudo -u bitrix php -f create_uf.php
 */
$_SERVER['DOCUMENT_ROOT'] = '/home/bitrix/www';
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('NO_AGENT_CHECK', true);
define('BX_CRONTAB', true);
require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php';

const FIRED_VALUE = ['XML_ID' => 'FIRED', 'VALUE' => 'Уволен (корп. почта закрыта)', 'SORT' => 40, 'DEF' => 'N'];

$label = ['ru' => 'Email-рассылки', 'en' => 'Email mailings'];
$help  = ['ru' => '«Отписан», «Адрес не существует» и «Уволен» — адрес в стоп-листе Маркетинга, рассылки на него не уходят (ставится автоматически при отписке, ошибке адреса и отказе корпоративной почты Microsoft 365 «сотрудника нет»). «Получает» — убрать из стоп-листа.'];

foreach (['CRM_CONTACT', 'CRM_LEAD'] as $entity) {
    if ($f = CUserTypeEntity::GetList([], ['ENTITY_ID' => $entity, 'FIELD_NAME' => 'UF_CRM_MAILING_STATE'])->Fetch()) {
        echo "{$entity}: уже есть (ID {$f['ID']})\n";
        $have = [];
        $e    = CUserFieldEnum::GetList([], ['USER_FIELD_ID' => $f['ID']]);
        while ($v = $e->Fetch()) {
            $have[$v['XML_ID']] = true;
        }
        if (empty($have['FIRED'])) {
            (new CUserFieldEnum())->SetEnumValues($f['ID'], ['n0' => FIRED_VALUE]);
            echo "{$entity}: добавлено значение «Уволен»\n";
        }
        (new CUserTypeEntity())->Update($f['ID'], ['HELP_MESSAGE' => $help]);
        continue;
    }

    $ut = new CUserTypeEntity();
    $id = $ut->Add([
        'ENTITY_ID'         => $entity,
        'FIELD_NAME'        => 'UF_CRM_MAILING_STATE',
        'USER_TYPE_ID'      => 'enumeration',
        'XML_ID'            => 'HOTTOUR_MAILING_STATE',
        'SORT'              => 500,
        'MULTIPLE'          => 'N',
        'MANDATORY'         => 'N',
        'SHOW_FILTER'       => 'E',
        'SHOW_IN_LIST'      => 'Y',
        'EDIT_IN_LIST'      => 'Y',
        'IS_SEARCHABLE'     => 'N',
        'SETTINGS'          => ['DISPLAY' => 'LIST', 'LIST_HEIGHT' => 1],
        'EDIT_FORM_LABEL'   => $label,
        'LIST_COLUMN_LABEL' => $label,
        'LIST_FILTER_LABEL' => $label,
        'HELP_MESSAGE'      => $help,
    ]);

    if (!$id) {
        global $APPLICATION;
        echo "{$entity}: ОШИБКА ".($APPLICATION->GetException() ? $APPLICATION->GetException()->GetString() : '')."\n";
        continue;
    }

    (new CUserFieldEnum())->SetEnumValues($id, [
        'n0' => ['XML_ID' => 'ACTIVE', 'VALUE' => 'Получает', 'SORT' => 10, 'DEF' => 'N'],
        'n1' => ['XML_ID' => 'UNSUB', 'VALUE' => 'Отписан', 'SORT' => 20, 'DEF' => 'N'],
        'n2' => ['XML_ID' => 'BOUNCED', 'VALUE' => 'Адрес не существует', 'SORT' => 30, 'DEF' => 'N'],
        'n3' => FIRED_VALUE,
    ]);
    echo "{$entity}: создано поле ID {$id}\n";
}
