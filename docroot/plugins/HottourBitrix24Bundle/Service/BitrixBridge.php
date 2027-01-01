<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Service;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Model\LeadModel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

/**
 * Мост «Маркетинг Битрикс24 → Mautic → Postfix».
 *
 * - Битрикс (local/php_interface/hottour_mautic, custom_mail) присылает каждое
 *   письмо своей email-рассылки уже готовым (заголовки + тело, ссылки и
 *   счётчики Битрикса внутри) → письмо ставится в очередь Mautic (doctrine,
 *   cron messenger:consume — порциями) → sendmail → Postfix (DKIM, 185.111.105.50).
 * - Адреса с запретом (отписка, ошибка адреса) не отправляются.
 * - Отписка/ошибка, узнанная в Mautic или Postfix, уходит в Битрикс
 *   (стоп-лист + поле «Email-рассылки» в карточке).
 *
 * Доступ — общий ключ hottour_b24_secret (config/local.php), заголовок X-Hottour-Key.
 */
final class BitrixBridge
{
    public const FROM_DOMAIN = 'hottour.com';

    /** Идёт запрет/снятие через мост — DncSubscriber не пересылает это обратно в Битрикс. */
    public static bool $inBridge = false;

    /** Отложить ставящееся в очередь письмо на столько мс (лимит Mail.ru; DelayStamp ставит SendGuardSubscriber). */
    public static int $pendingDelayMs = 0;

    public function __construct(
        private CoreParametersHelper $params,
        private MailerInterface $mailer,
        private LeadModel $leadModel,
        private DoNotContact $dnc,
        private LoggerInterface $logger,
    ) {
    }

    public function isAuthorized(?string $key): bool
    {
        $secret = (string) $this->params->get('hottour_b24_secret', '');

        return strlen($secret) >= 32 && null !== $key && hash_equals($secret, $key);
    }

    /**
     * @return 'queued'|'dnc'|'held'|'skipped'
     */
    public function enqueue(string $to, string $raw): string
    {
        $to = $this->normalizeEmail($to);

        if (!preg_match('/^From:.*@'.preg_quote(self::FROM_DOMAIN, '/').'\b/mi', $raw)) {
            throw new \InvalidArgumentException('Отправитель должен быть @'.self::FROM_DOMAIN);
        }

        // Подпись DKIM Plesk (dk_sign в обёртке sendmail) ждёт строки с LF.
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);

        if ($this->isBlocked($to)) {
            return 'dnc';
        }

        if (null !== self::heldUntil($to)) {
            return 'held'; // ящик переполнен — временно не шлём; в стоп-лист Битрикса не ставим
        }

        if (null !== ($group = self::pausedDomain($to))) {
            self::notePaused($group);

            return 'skipped'; // «Не отправлять на…» (страница «Доставка рассылок») — не ставим в очередь
        }

        self::rememberMsgtype($raw);

        // суточный лимит Mail.ru: письмо получает место в плане и ждёт в очереди до своего времени
        $sendAt = self::isMailru($to) ? $this->mailruSlot() : null;
        self::$pendingDelayMs = null === $sendAt ? 0 : max(0, ($sendAt->getTimestamp() - time()) * 1000);

        try {
            $this->mailer->send(
                new RawMessage($raw),
                new Envelope(new Address('hottour@'.self::FROM_DOMAIN), [new Address($to)])
            );
        } finally {
            self::$pendingDelayMs = 0;
        }

        return 'queued';
    }

    /**
     * Запрет отправки в Mautic (+ при необходимости — в Битрикс).
     *
     * @param 'unsub'|'bounce' $reason
     * @param string|null      $bitrixAction что передать Битриксу (по умолчанию = $reason; 'fired' — поле «Уволен»)
     */
    public function block(string $email, string $reason, string $comment, bool $notifyBitrix, ?string $bitrixAction = null): void
    {
        $email = $this->normalizeEmail($email);
        $lead  = $this->findLead($email);

        if (!$lead) {
            $lead = new Lead();
            $this->leadModel->setFieldValues($lead, ['email' => $email], false, false);
            $this->leadModel->saveEntity($lead);
        }

        self::$inBridge = true;
        try {
            $this->dnc->addDncForContact($lead, 'email', 'bounce' === $reason ? DNC::BOUNCED : DNC::UNSUBSCRIBED, mb_substr($comment, 0, 250));
        } finally {
            self::$inBridge = false;
        }
        $this->logger->info("Bitrix24 bridge: {$reason} {$email}");

        if ($notifyBitrix) {
            $this->notifyBitrix($bitrixAction ?? $reason, $email, $comment);
        }
    }

    public function unblock(string $email): void
    {
        $lead = $this->findLead($this->normalizeEmail($email));

        if ($lead) {
            self::$inBridge = true;
            try {
                $this->dnc->removeDncForContact($lead, 'email');
            } finally {
                self::$inBridge = false;
            }
            $this->logger->info("Bitrix24 bridge: unblock {$email}");
        }
    }

    /**
     * POST в Битрикс: /local/tools/hottour_mautic.php (стоп-лист + поле карточки).
     */
    public function notifyBitrix(string $action, string $email, string $comment): bool
    {
        $url = (string) $this->params->get('hottour_b24_bitrix_url', '');

        if ('' === $url) {
            return false;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query(['action' => $action, 'email' => $email, 'comment' => mb_substr($comment, 0, 250)]),
            CURLOPT_HTTPHEADER     => ['X-Hottour-Key: '.$this->params->get('hottour_b24_secret', '')],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 30,
        ]);
        $body = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $ok = 200 === $code && str_contains($body, '"ok":true');
        if (!$ok) {
            $this->logger->error("Bitrix24 bridge: Битрикс не принял {$action} {$email}: HTTP {$code} ".mb_substr($body, 0, 200));
        }

        return $ok;
    }

    /** Подключён ли Битрикс24 (у hottour его нет — база из САМО). */
    public function hasBitrix(): bool
    {
        return '' !== (string) $this->params->get('hottour_b24_bitrix_url', '');
    }

    /**
     * Выпуски email-рассылок Маркетинга Битрикс24 за период (прочтения, клики, отписки).
     *
     * @return list<array<string, mixed>>|null null — Битрикс недоступен
     */
    public function fetchBitrixStats(string $from, string $to): ?array
    {
        $url = (string) $this->params->get('hottour_b24_bitrix_url', '');
        if ('' === $url) {
            return null;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query(['action' => 'stats', 'from' => $from, 'to' => $to]),
            CURLOPT_HTTPHEADER     => ['X-Hottour-Key: '.$this->params->get('hottour_b24_secret', '')],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
        ]);
        $body = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $data = json_decode($body, true);
        if (200 !== $code || !is_array($data) || empty($data['ok'])) {
            $this->logger->error("Bitrix24 bridge: статистика рассылок не получена: HTTP {$code} ".mb_substr($body, 0, 200));

            return null;
        }

        return array_values((array) ($data['postings'] ?? []));
    }

    /**
     * Стоп-лист Маркетинга Битрикса (адреса email) — для сверки hottour:sync-stoplist.
     *
     * @return list<string>|null null — Битрикс не ответил
     */
    public function fetchBitrixBlacklist(): ?array
    {
        $url = (string) $this->params->get('hottour_b24_bitrix_url', '');
        if ('' === $url) {
            return null;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query(['action' => 'blacklist']),
            CURLOPT_HTTPHEADER     => ['X-Hottour-Key: '.$this->params->get('hottour_b24_secret', '')],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 60,
        ]);
        $body = (string) curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $data = json_decode($body, true);
        if (200 !== $code || !is_array($data) || empty($data['ok']) || !isset($data['emails'])) {
            $this->logger->error("Bitrix24 bridge: стоп-лист не получен: HTTP {$code} ".mb_substr($body, 0, 200));

            return null;
        }

        return array_values(array_map('strval', (array) $data['emails']));
    }

    /** Есть ли у адреса запрет email в Mautic — у любого из контактов-дублей (контакта нет — запрета нет). */
    public function isBlocked(string $email): bool
    {
        foreach ($this->leadModel->getRepository()->getLeadsByFieldValue('email', $this->normalizeEmail($email)) as $lead) {
            if (DNC::IS_CONTACTABLE !== $this->dnc->isContactable($lead, 'email')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Номер выпуска из заголовка X-Mailru-Msgtype: hottourP<n> → var/hottour-msgtypes.json {n: дата первого письма}.
     * По этим номерам hottour-bounces.py берёт статистику Постмастера Mail.ru по каждому выпуску.
     */
    private static function rememberMsgtype(string $raw): void
    {
        $head = strstr($raw, "\n\n", true) ?: $raw;
        if (!preg_match('/^X-Mailru-Msgtype:\s*hottourP(\d+)/mi', $head, $m)) {
            return;
        }
        $file = dirname(__DIR__, 4).'/var/hottour-msgtypes.json';
        $list = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
        if (isset($list[$m[1]])) {
            return;
        }
        $list[$m[1]] = date('Y-m-d H:i:s');
        @file_put_contents($file, json_encode($list), LOCK_EX);
    }

    /**
     * «Не отправлять на почтовые службы» (страница «Доставка рассылок», как на mail.generalre.kz):
     * var/hottour-paused-domains.json {"mailru": bool, "gmail": bool, "extra": ["домен", …]}.
     * Такие адреса мост не ставит в очередь (ответ Битриксу «skipped»), а уже стоящие в очереди письма
     * снимаются при отправке (SendGuardSubscriber). Адрес в стоп-лист Битрикса и в «Не связываться» не попадает.
     * Счётчик — var/hottour-paused-count.json {"ГГГГ-ММ-ДД": {"mailru": n, "gmail": n, "other": n}}.
     */
    public const MAILRU_DOMAINS = ['mail.ru', 'inbox.ru', 'bk.ru', 'list.ru', 'internet.ru', 'mail.ua', 'xmail.ru'];
    public const GMAIL_DOMAINS  = ['gmail.com', 'googlemail.com'];

    public static function pausedDomainsFile(): string
    {
        return dirname(__DIR__, 4).'/var/hottour-paused-domains.json';
    }

    /** @return array{mailru: bool, gmail: bool, extra: list<string>, mailru_limit: int} */
    public static function skipSettings(): array
    {
        static $cache = null, $mtime = null;
        $f = self::pausedDomainsFile();
        clearstatcache(true, $f);
        $m = is_file($f) ? (int) filemtime($f) : 0;
        if ($m !== $mtime || null === $cache) {
            $mtime = $m;
            $c     = $m ? (array) json_decode((string) file_get_contents($f), true) : [];
            $cache = [
                'mailru' => !empty($c['mailru']),
                'gmail'  => !empty($c['gmail']),
                'extra'  => array_values(array_filter(array_map('strval', (array) ($c['extra'] ?? [])))),
                // писем в сутки на Mail.ru; 0 — без лимита
                'mailru_limit' => max(0, (int) ($c['mailru_limit'] ?? 0)),
            ];
        }

        return $cache;
    }

    /** @param list<string> $extra */
    public static function setSkip(bool $mailru, bool $gmail, array $extra, int $mailruLimit = 0): void
    {
        $clean = [];
        foreach ($extra as $d) {
            $d = rtrim(ltrim(mb_strtolower(trim((string) $d)), '@'), '.');
            if (1 === preg_match('/^[a-z0-9а-яё-]+(\.[a-z0-9а-яё-]+)+$/u', $d)) {
                $clean[$d] = true;
            }
        }
        $f   = self::pausedDomainsFile();
        $tmp = $f.'.tmp';
        file_put_contents($tmp, (string) json_encode(['mailru' => $mailru, 'gmail' => $gmail, 'extra' => array_keys($clean), 'mailru_limit' => max(0, min(100000, $mailruLimit))], JSON_UNESCAPED_UNICODE));
        @chmod($tmp, 0644);
        rename($tmp, $f);
    }

    /** Адрес попадает под «Не отправлять на…»? → 'mailru' | 'gmail' | 'other', иначе null. */
    public static function pausedDomain(string $email): ?string
    {
        $at = strrpos($email, '@');
        if (false === $at) {
            return null;
        }
        $domain = rtrim(mb_strtolower(trim(substr($email, $at + 1))), '.');
        $skip   = self::skipSettings();

        if ($skip['mailru'] && in_array($domain, self::MAILRU_DOMAINS, true)) {
            return 'mailru';
        }
        if ($skip['gmail'] && in_array($domain, self::GMAIL_DOMAINS, true)) {
            return 'gmail';
        }
        foreach ($skip['extra'] as $d) {
            if ($domain === $d || str_ends_with($domain, '.'.$d)) {
                return 'other';
            }
        }

        return null;
    }

    public static function isMailru(string $email): bool
    {
        $at = strrpos($email, '@');

        return false !== $at && in_array(rtrim(mb_strtolower(trim(substr($email, $at + 1))), '.'), self::MAILRU_DOMAINS, true);
    }

    /**
     * Суточный лимит Mail.ru (поле на «Доставке рассылок»): план var/hottour-mailru-plan.json {"ГГГГ-ММ-ДД": n}.
     * Каждое письмо на Mail.ru получает место в первом дне (по Алматы), где лимит ещё не набран, и время
     * внутри окна отправки — равномерно (окно / лимит). Сверх лимита письма не теряются, а ждут в очереди
     * своего дня. null — лимита нет, отправлять сразу.
     */
    private function mailruSlot(): ?\DateTimeImmutable
    {
        $limit = self::skipSettings()['mailru_limit'];
        if ($limit <= 0) {
            return null;
        }
        $tz  = new \DateTimeZone(WarmupBudget::TZ);
        $now = new \DateTimeImmutable('now', $tz);
        [$h1, $h2] = array_map('intval', (array) $this->params->get('hottour_send_window', [9, 21])) + [9, 21];
        if ($h2 <= $h1) {
            [$h1, $h2] = [0, 24];
        }

        $fp = @fopen(self::mailruPlanFile(), 'c+');
        if (!$fp) {
            return null;
        }
        flock($fp, LOCK_EX);
        $plan = (array) json_decode((string) stream_get_contents($fp), true);

        $day = $now->setTime(0, 0);
        if ((int) $now->format('G') >= $h2) {
            $day = $day->modify('+1 day');
        }
        for ($i = 0; $i < 400 && (int) ($plan[$day->format('Y-m-d')] ?? 0) >= $limit; ++$i) {
            $day = $day->modify('+1 day');
        }
        $key        = $day->format('Y-m-d');
        $n          = (int) ($plan[$key] ?? 0);
        $plan[$key] = $n + 1;

        $old = $now->modify('-30 days')->format('Y-m-d');
        $plan = array_filter($plan, static fn ($v, $k): bool => (string) $k >= $old, ARRAY_FILTER_USE_BOTH);
        ksort($plan);
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, (string) json_encode($plan));
        flock($fp, LOCK_UN);
        fclose($fp);

        $at = $day->setTime($h1, 0)->modify('+'.intdiv($n * ($h2 - $h1) * 3600, $limit).' seconds');

        return $at > $now ? $at : $now;
    }

    public static function mailruPlanFile(): string
    {
        return dirname(__DIR__, 4).'/var/hottour-mailru-plan.json';
    }

    /** @return array<string, int> план Mail.ru с сегодняшнего дня (Алматы) */
    public static function mailruPlan(): array
    {
        $plan  = (array) json_decode((string) @file_get_contents(self::mailruPlanFile()), true);
        $today = (new \DateTimeImmutable('now', new \DateTimeZone(WarmupBudget::TZ)))->format('Y-m-d');
        $plan  = array_filter(array_map('intval', $plan), static fn ($v, $k): bool => (string) $k >= $today, ARRAY_FILTER_USE_BOTH);
        ksort($plan);

        return $plan;
    }

    /** Счётчик не отправленных из-за «Не отправлять на…»: группа 'mailru' | 'gmail' | 'other'. */
    public static function notePaused(string $group): void
    {
        $fp = @fopen(dirname(__DIR__, 4).'/var/hottour-paused-count.json', 'c+');
        if (!$fp) {
            return;
        }
        flock($fp, LOCK_EX);
        $c   = (array) json_decode((string) stream_get_contents($fp), true);
        $day = date('Y-m-d');
        $c[$day][$group] = (int) ($c[$day][$group] ?? 0) + 1;
        ksort($c);
        $c = array_slice($c, -60, null, true);
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, (string) json_encode($c));
        flock($fp, LOCK_UN);
        fclose($fp);
    }

    /** @return array<string, array<string, int>> последние $days дней, свежие сверху */
    public static function skippedHistory(int $days = 14): array
    {
        $h = (array) json_decode((string) @file_get_contents(dirname(__DIR__, 4).'/var/hottour-paused-count.json'), true);
        krsort($h);

        return array_slice($h, 0, $days, true);
    }

    /**
     * Временный запрет «ящик переполнен»: var/hottour-hold.json {email: {until, since, count, reason}}.
     * Не DNC и не стоп-лист Битрикса — по истечении срока письма снова уходят. Повтор продлевает срок.
     */
    public const HOLD_DAYS = 14;

    public static function holdFile(): string
    {
        return dirname(__DIR__, 4).'/var/hottour-hold.json';
    }

    /** @return array<string, array{until:int, since:int, count:int, reason:string}> */
    public static function holdList(): array
    {
        $f = self::holdFile();

        return is_file($f) ? (array) json_decode((string) file_get_contents($f), true) : [];
    }

    /** Срок временного запрета (unix time) или null — запрета нет / истёк. */
    public static function heldUntil(string $email): ?int
    {
        $until = (int) (self::holdList()[mb_strtolower(trim($email))]['until'] ?? 0);

        return $until > time() ? $until : null;
    }

    public function hold(string $email, string $reason): int
    {
        $email = $this->normalizeEmail($email);
        $fp    = fopen(self::holdFile(), 'c+');
        flock($fp, LOCK_EX);
        $list = (array) json_decode((string) stream_get_contents($fp), true);
        $now  = time();
        foreach ($list as $e => $h) { // истёкшие — убрать
            if ((int) ($h['until'] ?? 0) < $now - 86400 * 90) {
                unset($list[$e]);
            }
        }
        $old          = $list[$email] ?? null;
        $list[$email] = [
            'until'  => $now + 86400 * self::HOLD_DAYS,
            'since'  => (int) ($old['since'] ?? $now),
            'count'  => (int) ($old['count'] ?? 0) + 1,
            'reason' => mb_substr($reason, 0, 240),
        ];
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, json_encode($list, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        flock($fp, LOCK_UN);
        fclose($fp);
        $this->logger->info("Bitrix24 bridge: hold {$email} до ".date('Y-m-d', $list[$email]['until']));

        return $list[$email]['until'];
    }

    private function findLead(string $email): ?Lead
    {
        $found = $this->leadModel->getRepository()->getLeadsByFieldValue('email', $email);

        return [] === $found ? null : reset($found);
    }

    private function normalizeEmail(string $email): string
    {
        $email = mb_strtolower(trim($email));
        if (preg_match('/<([^>]+)>/', $email, $m)) {
            $email = trim($m[1]);
        }

        if (false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Некорректный адрес: '.$email);
        }

        return $email;
    }
}
