<?php
/**
 * hottour.com: письма email-рассылок «Маркетинга» Битрикс24 отправляет Mautic (mail.hottour.com).
 *
 *  - custom_mail(): письма рассылок (заголовок List-Unsubscribe-Post + низкий приоритет
 *    контекста — так их помечает модуль sender) уходят в очередь Mautic (POST /b24/send),
 *    дальше Mautic → Postfix порциями, DKIM, IP 185.111.105.50. Остальная почта CRM — как раньше
 *    (mail() → msmtp → Яндекс).
 *  - Отписка по ссылке Битрикса (событие sender:OnAfterRecipientUnsub) → стоп-лист Маркетинга,
 *    поле карточки «Email-рассылки» = «Отписан», запрет в Mautic.
 *  - Поле «Email-рассылки» (UF_CRM_MAILING_STATE) в карточке контакта/лида: «Отписан»,
 *    «Адрес не существует» и «Уволен (корп. почта закрыта)» кладут адреса в стоп-лист,
 *    «Получает» — убирает из стоп-листа.
 *  - Mautic сообщает об ошибках адресов в /local/tools/hottour_mautic.php.
 *
 * Выключить всё: config.php → 'enabled' => false (почта рассылок пойдёт как раньше).
 * Исходники — git mail.hottour.com, папка bitrix/. Журнал — /home/bitrix/hottour_mautic.log
 */

use Bitrix\Main\Loader;

const HOTTOUR_MAILING_UF = 'UF_CRM_MAILING_STATE';

function hottourMauticConfig(): array
{
    static $config = null;

    return $config ??= (array) (include __DIR__.'/config.php');
}

function hottourMauticLog(string $message): void
{
    @file_put_contents('/home/bitrix/hottour_mautic.log', date('Y-m-d H:i:s').' '.$message."\n", FILE_APPEND);
}

/**
 * @return array<string, mixed>|null ответ Mautic или null при ошибке
 */
function hottourMauticPost(string $path, array $data): ?array
{
    // штатный HTTP-клиент Битрикса: расширения curl в PHP этого сервера нет
    $config = hottourMauticConfig();
    $http   = new \Bitrix\Main\Web\HttpClient([
        'socketTimeout'          => 10,
        'streamTimeout'          => 30,
        'disableSslVerification' => false,
    ]);
    $http->setHeader('Content-Type', 'application/json');
    $http->setHeader('X-Hottour-Key', (string) $config['secret']);
    $body = $http->post(rtrim((string) $config['mautic_url'], '/').$path, json_encode($data, JSON_UNESCAPED_UNICODE));
    $code = (int) $http->getStatus();

    $result = is_string($body) ? json_decode($body, true) : null;
    if (200 !== $code || empty($result['ok'])) {
        hottourMauticLog("ERROR POST {$path} HTTP {$code} ".substr((string) $body, 0, 300));

        return null;
    }

    return $result;
}

function hottourNormalizeEmail(string $email): ?string
{
    $email = strtolower(trim($email));
    if (preg_match('/<([^>]+)>/', $email, $m)) {
        $email = trim($m[1]);
    }

    return false !== filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
}

/** Стоп-лист Маркетинга (b_sender_contact.BLACKLISTED). Возвращает true, если состояние изменилось. */
function hottourBlacklist(string $email, bool $on): bool
{
    if (!Loader::includeModule('sender')) {
        return false;
    }

    $row = \Bitrix\Sender\ContactTable::getRow([
        'select' => ['ID', 'BLACKLISTED'],
        'filter' => ['=CODE' => $email, '=TYPE_ID' => \Bitrix\Sender\Recipient\Type::EMAIL],
    ]);

    if ($row) {
        if (('Y' === $row['BLACKLISTED']) === $on) {
            return false;
        }
        \Bitrix\Sender\ContactTable::update($row['ID'], ['BLACKLISTED' => $on ? 'Y' : 'N']);

        return true;
    }

    if (!$on) {
        return false;
    }

    \Bitrix\Sender\ContactTable::add([
        'TYPE_ID'     => \Bitrix\Sender\Recipient\Type::EMAIL,
        'CODE'        => $email,
        'BLACKLISTED' => 'Y',
    ]);

    return true;
}

/** ID значения списка поля «Email-рассылки» по XML_ID для CRM_CONTACT / CRM_LEAD. */
function hottourMailingEnumId(string $entity, string $xmlId): ?int
{
    static $cache = [];
    $key = $entity.':'.$xmlId;

    if (!array_key_exists($key, $cache)) {
        $cache[$key] = null;
        $field       = \CUserTypeEntity::GetList([], ['ENTITY_ID' => $entity, 'FIELD_NAME' => HOTTOUR_MAILING_UF])->Fetch();
        if ($field) {
            $enum = \CUserFieldEnum::GetList([], ['USER_FIELD_ID' => $field['ID'], 'XML_ID' => $xmlId])->Fetch();
            $cache[$key] = $enum ? (int) $enum['ID'] : null;
        }
    }

    return $cache[$key];
}

function hottourMailingXmlId(string $entity, $enumId): ?string
{
    foreach (['ACTIVE', 'UNSUB', 'BOUNCED', 'FIRED'] as $xmlId) {
        if ((int) $enumId > 0 && hottourMailingEnumId($entity, $xmlId) === (int) $enumId) {
            return $xmlId;
        }
    }

    return null;
}

/**
 * Поле «Email-рассылки» у всех контактов и лидов с этим адресом (без событий CRM — без петли).
 */
function hottourSetMailingState(string $email, string $xmlId): int
{
    if (!Loader::includeModule('crm')) {
        return 0;
    }

    global $USER_FIELD_MANAGER;
    $count = 0;
    $res   = \CCrmFieldMulti::GetList([], ['TYPE_ID' => 'EMAIL', 'VALUE' => $email]);

    while ($row = $res->Fetch()) {
        if (!in_array($row['ENTITY_ID'], ['CONTACT', 'LEAD'], true) || strtolower(trim($row['VALUE'])) !== $email) {
            continue;
        }
        $entity = 'CRM_'.$row['ENTITY_ID'];
        $enumId = hottourMailingEnumId($entity, $xmlId);
        if ($enumId) {
            $USER_FIELD_MANAGER->Update($entity, (int) $row['ELEMENT_ID'], [HOTTOUR_MAILING_UF => $enumId]);
            ++$count;
        }
    }

    return $count;
}

/**
 * Ссылка отписки в письме рассылки.
 * У сайта s1 пустой «URL сервера», поэтому Битрикс пишет в List-Unsubscribe «http:///pub/mail/unsubscribe.php?…»
 * (без домена — кнопка «Отписаться» в почте не работает), а в тексте писем ссылки нет.
 * Здесь: адрес → https://<server_name>/pub/mail/unsubscribe.php?…, в конец HTML и текста — строка «Отписаться от рассылки».
 *
 * @return array{0: string, 1: string} [заголовки, тело]
 */
function hottourFixUnsubscribe(string $headers, string $body): array
{
    $host = (string) \Bitrix\Main\Config\Option::get('main', 'server_name', '');
    $host = '' !== $host ? $host : 'CRM_HOST_TODO';
    $base = 'https://'.$host;

    // относительные и «бездоменные» ссылки отписки → полный https-адрес (в заголовках и в теле)
    $fix = static function (string $s) use ($base): string {
        return (string) preg_replace('~(?:https?://[^/\s"\'<>]*)?(/pub/mail/unsubscribe\.php\?)~i', $base.'$1', $s);
    };
    $headers = $fix($headers);
    $body    = $fix($body);

    if (!preg_match('~^List-Unsubscribe:\s*<([^>]+)>~mi', $headers, $m)) {
        return [$headers, $body];
    }
    $url = $m[1];
    if (preg_match('~unsubscribe\.php~i', $body)) {
        return [$headers, $body]; // в письме уже есть своя ссылка отписки
    }

    if (!preg_match('~boundary="?([^";\r\n]+)"?~i', $headers, $b)) {
        return [$headers, $body];
    }
    $sep   = '--'.$b[1];
    $parts = explode($sep, $body);
    $html  = htmlspecialchars($url, ENT_QUOTES);

    foreach ($parts as $i => $part) {
        $pos = strpos($part, "\n\n");
        $nl  = "\n";
        if (false === $pos) {
            $pos = strpos($part, "\r\n\r\n");
            $nl  = "\r\n";
        }
        if (false === $pos) {
            continue;
        }
        $ph = substr($part, 0, $pos);
        if (!preg_match('~Content-Transfer-Encoding:\s*(7bit|8bit)~i', $ph)) {
            continue; // base64 / quoted-printable не трогаем — останется ссылка в заголовке
        }
        $pb = substr($part, $pos);

        if (preg_match('~Content-Type:\s*text/html~i', $ph)) {
            $footer = '<div style="margin:24px auto 8px;max-width:600px;font:12px/1.5 Arial,sans-serif;color:#888;text-align:center">'
                .'Не хотите получать наши письма? <a href="'.$html.'" style="color:#888">Отписаться от рассылки</a></div>';
            $cut = strripos($pb, '</body>');
            $pb  = false !== $cut ? substr($pb, 0, $cut).$footer.substr($pb, $cut) : rtrim($pb, "\r\n").$footer.$nl;
        } elseif (preg_match('~Content-Type:\s*text/plain~i', $ph)) {
            $pb = rtrim($pb, "\r\n").$nl.$nl.'Отписаться от рассылки: '.$url.$nl;
        } else {
            continue;
        }
        $parts[$i] = $ph.$pb;
    }

    return [$headers, implode($sep, $parts)];
}

/**
 * Понятный отправитель и https в ссылках (решение владельца 06.12.2026, проверка писем для Mail.ru):
 *  - «From: <hottour@hottour.com>» без имени → «From: Hottour <hottour@hottour.com>» (имя — config.php 'from_name');
 *    если в рассылке Битрикса имя отправителя уже задано — не трогаем;
 *  - ссылки счётчиков Битрикса http://<crm>/pub/mail/… (переходы, прочтение, отписка) → https:// (подпись
 *    ссылки считается по параметрам, не по схеме — переходы продолжают считаться).
 *
 * @return array{0: string, 1: string} [заголовки, тело]
 */
function hottourPolishMessage(string $headers, string $body): array
{
    $name = trim((string) (hottourMauticConfig()['from_name'] ?? 'Hottour'));
    if ('' !== $name) {
        $headers = (string) preg_replace_callback(
            '~^From:[ \t]*<?([A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+)>?[ \t]*$~mi',
            static fn (array $m): string => 'From: =?UTF-8?B?'.base64_encode($name).'?= <'.$m[1].'>',
            $headers,
            1
        );
    }

    $host = (string) \Bitrix\Main\Config\Option::get('main', 'server_name', '');
    $host = '' !== $host ? $host : 'CRM_HOST_TODO';
    $re   = '~http://('.preg_quote($host, '~').'/pub/mail/)~i';
    $headers = (string) preg_replace($re, 'https://$1', $headers);
    $body    = (string) preg_replace($re, 'https://$1', $body);

    return [$headers, $body];
}

/**
 * Заголовок X-Mailru-Msgtype — статистика Постмастера Mail.ru по каждому выпуску рассылки.
 * Номер выпуска берём из подписанной метки ссылки отписки (RECIPIENT_ID → b_sender_posting_recipient.POSTING_ID).
 * Значение: «hottourP<номер выпуска>» (одно на весь выпуск, не на письмо). Уже есть / не нашли — заголовки без изменений.
 */
function hottourAddMailruMsgtype(string $headers): string
{
    if (preg_match('/^X-Mailru-Msgtype:/mi', $headers)
        || !preg_match('#/pub/mail/unsubscribe\.php\?[^>\s]*\btag=([^&>\s]+)#i', $headers, $m)) {
        return $headers;
    }

    $type = 'hottourB24';
    try {
        $tag         = \Bitrix\Main\Mail\Tracking::parseSignedTag(urldecode($m[1]));
        $recipientId = (int) ($tag['FIELDS']['RECIPIENT_ID'] ?? 0);
        if ($recipientId > 0) {
            $row = \Bitrix\Main\Application::getConnection()
                ->query('SELECT POSTING_ID FROM b_sender_posting_recipient WHERE ID = '.$recipientId)->fetch();
            if (!empty($row['POSTING_ID'])) {
                $type = 'hottourP'.(int) $row['POSTING_ID'];
            }
        }
    } catch (\Throwable $e) {
        hottourMauticLog('X-Mailru-Msgtype: '.$e->getMessage());
    }

    return rtrim($headers, "\r\n")."\nX-Mailru-Msgtype: ".$type;
}

/**
 * Подмена отправки почты Битрикса (штатная точка: bxmail() вызывает custom_mail()).
 */
if (!function_exists('custom_mail')) {
    function custom_mail($to, $subject, $message, $additional_headers = '', $additional_parameters = '', $context = null)
    {
        $config      = hottourMauticConfig();
        $isMarketing = !empty($config['enabled'])
            && $context instanceof \Bitrix\Main\Mail\Context
            && \Bitrix\Main\Mail\Context::PRIORITY_LOW === $context->getPriority()
            && preg_match('/^List-Unsubscribe-Post:/mi', (string) $additional_headers);

        if ($isMarketing) {
            if (null === hottourNormalizeEmail((string) $to)) {
                // адрес с опечаткой (…@kmw.kz-) — не отправить никак: в стоп-лист, Битрикс отметит ошибку
                $bad = strtolower(trim((string) $to));
                if ('' !== $bad && hottourBlacklist($bad, true)) {
                    hottourMauticLog("invalid address → stop-list {$bad}");
                }

                return false;
            }

            [$additional_headers, $message] = hottourFixUnsubscribe((string) $additional_headers, (string) $message);
            [$additional_headers, $message] = hottourPolishMessage((string) $additional_headers, (string) $message);
            $additional_headers             = hottourAddMailruMsgtype($additional_headers);
            $raw    ='To: '.$to."\n".'Subject: '.$subject."\n".rtrim((string) $additional_headers, "\r\n")."\n\n".$message;
            $result = hottourMauticPost('/b24/send', ['to' => (string) $to, 'raw' => $raw]);

            if (null === $result) {
                return false; // Битрикс отметит ошибку отправки; через Яндекс не шлём
            }

            if ('dnc' === ($result['status'] ?? '')) {
                $email = hottourNormalizeEmail((string) $to);
                if ($email && hottourBlacklist($email, true)) {
                    hottourMauticLog("dnc in Mautic → stop-list {$email}");
                }
            }

            return true;
        }

        if ('' != $additional_parameters) {
            return @mail($to, $subject, $message, $additional_headers, $additional_parameters);
        }

        return @mail($to, $subject, $message, $additional_headers);
    }
}

$eventManager = \Bitrix\Main\EventManager::getInstance();

// Отписка по ссылке в письме рассылки Битрикса
$eventManager->addEventHandler('sender', 'OnAfterRecipientUnsub', static function (\Bitrix\Main\Event $event): void {
    $params = $event->getParameters();
    $data   = $params[0] ?? $params;
    $email  = hottourNormalizeEmail((string) ($data['EMAIL'] ?? ''));

    if (!$email || empty(hottourMauticConfig()['enabled'])) {
        return;
    }

    hottourBlacklist($email, true);
    $n = hottourSetMailingState($email, 'UNSUB');
    hottourMauticPost('/b24/dnc', ['email' => $email, 'action' => 'unsub', 'comment' => 'Отписка в Битрикс24, рассылка '.($data['MAILING_ID'] ?? '')]);
    hottourMauticLog("unsub {$email} (карточек: {$n})");
});

// Поле «Email-рассылки» в карточке контакта / лида
$hottourCardHandler = static function (string $entity, string $multiEntity): \Closure {
    return static function (&$fields) use ($entity, $multiEntity): void {
        if (empty(hottourMauticConfig()['enabled']) || !array_key_exists(HOTTOUR_MAILING_UF, $fields) || empty($fields['ID'])) {
            return;
        }

        $xmlId = hottourMailingXmlId($entity, $fields[HOTTOUR_MAILING_UF]);
        if (null === $xmlId) {
            return; // пусто — ничего не меняем (у другой карточки с тем же адресом может стоять запрет)
        }

        $block = 'ACTIVE' !== $xmlId;
        $res   = \CCrmFieldMulti::GetList([], ['ENTITY_ID' => $multiEntity, 'ELEMENT_ID' => (int) $fields['ID'], 'TYPE_ID' => 'EMAIL']);

        while ($row = $res->Fetch()) {
            $email = hottourNormalizeEmail((string) $row['VALUE']);
            if (!$email || !hottourBlacklist($email, $block)) {
                continue; // состояние уже такое — не дёргаем Mautic
            }

            $action = $block ? (in_array($xmlId, ['BOUNCED', 'FIRED'], true) ? 'bounce' : 'unsub') : 'unblock';
            hottourMauticPost('/b24/dnc', ['email' => $email, 'action' => $action, 'comment' => "Карточка {$multiEntity} #{$fields['ID']}"]);
            hottourMauticLog("card {$multiEntity} #{$fields['ID']}: {$action} {$email}");
        }
    };
};

foreach (['Contact' => ['CRM_CONTACT', 'CONTACT'], 'Lead' => ['CRM_LEAD', 'LEAD']] as $name => [$entity, $multiEntity]) {
    $handler = $hottourCardHandler($entity, $multiEntity);
    $eventManager->addEventHandler('crm', 'OnAfterCrm'.$name.'Add', $handler);
    $eventManager->addEventHandler('crm', 'OnAfterCrm'.$name.'Update', $handler);
}
