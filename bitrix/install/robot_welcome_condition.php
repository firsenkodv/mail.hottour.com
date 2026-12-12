<?php
/**
 * Разово (27.11.2026, по «да» владельца): в шаблоне автоматизации сделок стадии «Новая»
 * (ID 72, основная воронка) письмо клиенту «Отправить презентацию - Почта»
 * (CrmSendEmailActivity) не отправляется сделкам, пришедшим с почты:
 * источник «Повторная продажа» (ящик hottour@) или «Другое» (ящик info@).
 * Уведомление менеджеру и остальные действия не меняются.
 *
 * Шаблон правлен в дизайнере (есть ветка «Повторная продажа?»), поэтому API роботов
 * его не видит — письмо оборачивается в «Условие» (IfElseActivity) напрямую в шаблоне.
 *
 *   php robot_welcome_condition.php          — показать структуру
 *   php robot_welcome_condition.php --apply  — обернуть письмо в условие
 * Откат: mysql sitemanager < /root/backup/20261127_1010/bp_template_72.sql
 */
$_SERVER['DOCUMENT_ROOT'] = '/home/bitrix/www';
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('NO_AGENT_CHECK', true);
require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php';

\Bitrix\Main\Loader::includeModule('bizproc');

const TPL_ID   = 72;
const IF_TITLE = 'Сделка не с почты?';

$name = static fn (): string => 'A'.mt_rand(10000, 99999).'_'.mt_rand(10000, 99999).'_'.mt_rand(10000, 99999).'_'.mt_rand(10000, 99999);
$walk = static function (array $acts, int $d = 0) use (&$walk): void {
    foreach ($acts as $a) {
        echo str_repeat('  ', $d), $a['Type'], ' | ', mb_substr((string) ($a['Properties']['Title'] ?? ''), 0, 60);
        if (isset($a['Properties']['fieldcondition'])) {
            echo ' | ', json_encode($a['Properties']['fieldcondition'], JSON_UNESCAPED_UNICODE);
        }
        echo "\n";
        if (!empty($a['Children'])) {
            $walk($a['Children'], $d + 1);
        }
    }
};

$row = \CBPWorkflowTemplateLoader::GetList([], ['ID' => TPL_ID], false, false, ['ID', 'TEMPLATE', 'DOCUMENT_STATUS'])->Fetch();
if (!$row || 'NEW' !== $row['DOCUMENT_STATUS']) {
    echo "template not found\n";
    exit(1);
}
$tpl = $row['TEMPLATE'];
$walk($tpl);

if (!in_array('--apply', $argv, true)) {
    exit(0);
}

$children = &$tpl[0]['Children'];
foreach ($children as $a) {
    if ('IfElseActivity' === $a['Type'] && IF_TITLE === ($a['Properties']['Title'] ?? '')) {
        echo "already applied\n";
        exit(0);
    }
}

$done = false;
foreach ($children as $i => $a) {
    if ('CrmSendEmailActivity' !== $a['Type']) {
        continue;
    }
    $children[$i] = [
        'Type'       => 'IfElseActivity',
        'Name'       => $name(),
        'Activated'  => 'Y',
        'Properties' => ['Title' => IF_TITLE, 'EditorComment' => 'Письмо клиенту только для сделок не из почты (hottour.com, 27.11.2026)'],
        'Children'   => [
            [
                'Type'       => 'IfElseBranchActivity',
                'Name'       => $name(),
                'Activated'  => 'Y',
                'Properties' => [
                    'Title'          => 'Да — отправить письмо',
                    'fieldcondition' => [
                        ['SOURCE_ID', '!=', 'REPEAT_SALE', '0'],
                        ['SOURCE_ID', '!=', 'OTHER', '0'],
                    ],
                    'EditorComment'  => '',
                ],
                'Children' => [$a],
            ],
            [
                'Type'       => 'IfElseBranchActivity',
                'Name'       => $name(),
                'Activated'  => 'Y',
                'Properties' => ['Title' => 'Нет — с почты, не отправлять', 'truecondition' => '1', 'EditorComment' => ''],
                'Children'   => [],
            ],
        ],
    ];
    $done = true;
}
unset($children);

if (!$done) {
    echo "CrmSendEmailActivity not found at top level\n";
    exit(1);
}

try {
    \CBPWorkflowTemplateLoader::Update(TPL_ID, ['TEMPLATE' => $tpl, 'MODIFIER_USER' => new \CBPWorkflowTemplateUser(1)]);
} catch (\Throwable $e) {
    echo 'ERROR: ', get_class($e), ': ', $e->getMessage(), ' @ ', $e->getFile(), ':', $e->getLine(), "\n";
    exit(1);
}
echo "applied\n";
$walk(\CBPWorkflowTemplateLoader::GetList([], ['ID' => TPL_ID], false, false, ['ID', 'TEMPLATE'])->Fetch()['TEMPLATE']);
