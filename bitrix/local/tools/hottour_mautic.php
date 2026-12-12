<?php
/**
 * hottour.com: Mautic (mail.hottour.com) сообщает Битриксу об отписке или несуществующем адресе.
 *   POST action=unsub|bounce|fired, email=..., comment=...   заголовок X-Hottour-Key
 *   (fired — корпоративная почта Microsoft 365 ответила «сотрудника нет»: поле «Уволен»)
 *   POST action=stats, from=ГГГГ-ММ-ДД, to=ГГГГ-ММ-ДД — выпуски рассылок Маркетинга за период
 *   (отправлено, ошибки, прочтения, клики, отписки) для отчёта Mautic.
 *   POST action=blacklist — адреса стоп-листа Маркетинга (сверка Mautic раз в 30 мин).
 * → стоп-лист Маркетинга + поле «Email-рассылки» у контактов и лидов с этим адресом.
 */
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('NO_AGENT_CHECK', true);
define('STOP_STATISTICS', true);
define('PUBLIC_AJAX_MODE', true);
define('DisableEventsCheck', true);

require $_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/main/include/prolog_before.php';

header('Content-Type: application/json; charset=UTF-8');

$reply = static function (int $code, array $data): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
};

if (!function_exists('hottourMauticConfig')) {
    $reply(503, ['ok' => false, 'error' => 'not installed']);
}

$config = hottourMauticConfig();
$key    = (string) ($_SERVER['HTTP_X_HOTTOUR_KEY'] ?? '');

if ('POST' !== $_SERVER['REQUEST_METHOD'] || strlen((string) $config['secret']) < 32 || !hash_equals((string) $config['secret'], $key)) {
    $reply(403, ['ok' => false, 'error' => 'forbidden']);
}

$action = (string) ($_POST['action'] ?? '');

// Статистика выпусков email-рассылок за период (для отчёта Mautic «Доставка рассылок»)
if ('stats' === $action) {
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['from'] ?? '')) ? $_POST['from'] : date('Y-m-d', strtotime('-30 days'));
    $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['to'] ?? '')) ? $_POST['to'] : date('Y-m-d');
    $conn = \Bitrix\Main\Application::getConnection();
    $sql  = $conn->getSqlHelper();
    $res  = $conn->query(
        'SELECT p.ID, p.MAILING_ID, p.MAILING_CHAIN_ID, p.STATUS, c.TITLE, c.SUBJECT, m.NAME AS MAILING_NAME,'
        .' COALESCE(p.DATE_SEND, p.DATE_CREATE) AS DATE_START, p.DATE_SENT,'
        .' p.COUNT_SEND_ALL, p.COUNT_SEND_NONE, p.COUNT_SEND_SUCCESS, p.COUNT_SEND_ERROR, p.COUNT_SEND_DENY,'
        .' p.COUNT_READ, p.COUNT_CLICK, p.COUNT_UNSUB'
        .' FROM b_sender_posting p'
        .' LEFT JOIN b_sender_mailing_chain c ON c.ID = p.MAILING_CHAIN_ID'
        .' LEFT JOIN b_sender_mailing m ON m.ID = p.MAILING_ID'
        ." WHERE COALESCE(p.DATE_SEND, p.DATE_CREATE) >= '".$sql->forSql($from)." 00:00:00'"
        ." AND COALESCE(p.DATE_SEND, p.DATE_CREATE) <= '".$sql->forSql($to)." 23:59:59'"
        .' AND p.COUNT_SEND_ALL > 0'
        .' ORDER BY DATE_START DESC LIMIT 500'
    );
    $rows = [];
    while ($r = $res->fetch()) {
        foreach (['DATE_START', 'DATE_SENT'] as $k) {
            $r[$k] = $r[$k] instanceof \Bitrix\Main\Type\DateTime ? $r[$k]->format('Y-m-d H:i:s') : ($r[$k] ? (string) $r[$k] : null);
        }
        $rows[] = $r;
    }
    $reply(200, ['ok' => true, 'from' => $from, 'to' => $to, 'postings' => $rows]);
}

// Стоп-лист Маркетинга (email) — для сверки в Mautic (hottour:sync-stoplist)
if ('blacklist' === $action) {
    $res    = \Bitrix\Main\Application::getConnection()->query("SELECT CODE FROM b_sender_contact WHERE BLACKLISTED = 'Y' AND TYPE_ID = 1");
    $emails = [];
    while ($r = $res->fetch()) {
        if ($e = hottourNormalizeEmail((string) $r['CODE'])) {
            $emails[] = $e;
        }
    }
    $reply(200, ['ok' => true, 'emails' => array_values(array_unique($emails))]);
}

$email  = hottourNormalizeEmail((string) ($_POST['email'] ?? ''));

if (!$email || !in_array($action, ['unsub', 'bounce', 'fired'], true)) {
    $reply(422, ['ok' => false, 'error' => 'action=unsub|bounce|fired, email']);
}

hottourBlacklist($email, true);
$cards = hottourSetMailingState($email, ['bounce' => 'BOUNCED', 'fired' => 'FIRED', 'unsub' => 'UNSUB'][$action]);
hottourMauticLog("from Mautic: {$action} {$email} (карточек: {$cards}) ".mb_substr((string) ($_POST['comment'] ?? ''), 0, 200));

$reply(200, ['ok' => true, 'cards' => $cards]);
