<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Service;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Суточный лимит отправки писем рассылок (прогрев IP 185.111.105.50).
 *
 * График — параметр hottour_warmup (config.php плагина, можно переопределить в config/local.php):
 * список [дата начала, писем в сутки]; 0 — без ограничения. Письма отправляются только в окне
 * hottour_send_window (часы по Алматы) и равномерно: каждую минуту разрешается
 * остаток лимита / оставшиеся минуты окна, но не больше hottour_max_per_minute.
 * Считаются письма рассылок, реально переданные почтовому серверу (счётчик
 * var/hottour-sent-ГГГГ-ММ-ДД, пишет SentCounterSubscriber): письма моста Битрикса
 * и письма рассылок/кампаний самого Mautic (см. isBulk()); служебные письма — нет.
 */
final class WarmupBudget
{
    public const TZ = 'Asia/Almaty';

    public function __construct(private CoreParametersHelper $params)
    {
    }

    /**
     * Письмо рассылки, а не служебное: «сырое» письмо моста Битрикса (RawMessage, не Email)
     * или письмо Mautic по сегменту/кампании — у них Mautic ставит заголовок X-EMAIL-ID
     * (EmailModel::sendEmailToLists, CampaignSubscriber). Сброс пароля, тест письма
     * пользователю и т.п. этого заголовка не имеют.
     */
    public static function isBulk(RawMessage $message): bool
    {
        return !$message instanceof Email || $message->getHeaders()->has('X-EMAIL-ID');
    }

    /** null — без ограничения. */
    public function dailyLimit(?\DateTimeImmutable $now = null): ?int
    {
        $today = ($now ?? $this->now())->format('Y-m-d');
        $limit = null;
        $plan  = (array) $this->params->get('hottour_warmup', []);
        usort($plan, static fn (array $a, array $b): int => strcmp((string) $a[0], (string) $b[0]));

        foreach ($plan as [$from, $perDay]) {
            if ((string) $from <= $today) {
                $limit = (int) $perDay > 0 ? (int) $perDay : null;
            }
        }

        return $limit;
    }

    public function sentToday(?\DateTimeImmutable $now = null): int
    {
        $file = $this->counterFile($now);

        return is_file($file) ? (int) trim((string) @file_get_contents($file)) : 0;
    }

    public function increment(int $by = 1): void
    {
        $fh = @fopen($this->counterFile(), 'c+');
        if (!$fh) {
            return;
        }
        flock($fh, LOCK_EX);
        $n = (int) trim((string) stream_get_contents($fh));
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, (string) ($n + $by));
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);
    }

    /**
     * Сколько писем можно отправить в эту минуту.
     *
     * @return array{allowed: int, limit: ?int, sent: int, window: string, reason: string}
     */
    public function allowedNow(?\DateTimeImmutable $now = null): array
    {
        $now    = $now ?? $this->now();
        $max    = max(1, (int) $this->params->get('hottour_max_per_minute', 30));
        $limit  = $this->dailyLimit($now);
        $sent   = $this->sentToday($now);
        [$h1, $h2] = array_map('intval', (array) $this->params->get('hottour_send_window', [9, 21])) + [9, 21];
        $window = sprintf('%02d:00–%02d:00', $h1, $h2);

        if (null === $limit) {
            return ['allowed' => $max, 'limit' => null, 'sent' => $sent, 'window' => $window, 'reason' => 'без ограничения'];
        }

        $hour = (int) $now->format('G');
        if ($hour < $h1 || $hour >= $h2) {
            return ['allowed' => 0, 'limit' => $limit, 'sent' => $sent, 'window' => $window, 'reason' => 'вне окна отправки'];
        }

        $remaining = $limit - $sent;
        if ($remaining <= 0) {
            return ['allowed' => 0, 'limit' => $limit, 'sent' => $sent, 'window' => $window, 'reason' => 'суточный лимит исчерпан'];
        }

        $end         = $now->setTime($h2, 0);
        $minutesLeft = max(1, (int) ceil(($end->getTimestamp() - $now->getTimestamp()) / 60));
        $allowed     = min($max, $remaining, (int) ceil($remaining / $minutesLeft));

        return ['allowed' => $allowed, 'limit' => $limit, 'sent' => $sent, 'window' => $window, 'reason' => 'равномерно до конца окна'];
    }

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone(self::TZ));
    }

    private function counterFile(?\DateTimeImmutable $now = null): string
    {
        return dirname(__DIR__, 4).'/var/hottour-sent-'.($now ?? $this->now())->format('Y-m-d');
    }
}
