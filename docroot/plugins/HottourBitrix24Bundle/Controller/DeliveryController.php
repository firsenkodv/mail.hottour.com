<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\LeadBundle\Entity\DoNotContact;
use MauticPlugin\HottourBitrix24Bundle\Service\BitrixBridge;
use MauticPlugin\HottourBitrix24Bundle\Service\WarmupBudget;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Страница «Доставка рассылок» (меню Mautic, только для вошедших).
 *
 * Данные о доставке пишет cron root на сервере (server/hottour-bounces.py, каждые 5 минут)
 * в var/hottour-delivery.json из журнала Postfix (транспорт рассылок hottourmass).
 * Прочтения, клики и отписки по письмам — в статистике рассылки «Маркетинга» Битрикс24;
 * сводный отчёт за период берёт их из Битрикса (local/tools/hottour_mautic.php action=stats),
 * доставку выпуска считает по часам отправки: от начала выпуска до начала следующего.
 */
final class DeliveryController extends CommonController
{
    public const STATS_FILE = 'hottour-delivery.json';
    public const MAILRU_FILE = 'hottour-mailru.json';
    public const PAUSE_FILE  = 'hottour-pause.json';

    /** Сумма строк статистики Mail.ru (+ доля спама и прочтений). */
    private function sumMailru(array $rows): ?array
    {
        if ([] === $rows) {
            return null;
        }
        $t = [];
        foreach ($rows as $r) {
            foreach ((array) $r as $k => $v) {
                $t[$k] = ($t[$k] ?? 0) + (int) $v;
            }
        }

        return $t;
    }

    public function indexAction(Request $request, BitrixBridge $bridge, WarmupBudget $warmup): Response
    {
        $file  = dirname(__DIR__, 4).'/var/'.self::STATS_FILE;
        $stats = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
        $stats = is_array($stats) ? $stats : ['days' => [], 'recent' => []];

        $days = $stats['days'] ?? [];
        krsort($days);
        $selected = (string) $request->query->get('day', '');
        if ('all' !== $selected && !isset($days[$selected])) {
            $selected = (string) (array_key_first($days) ?? 'all');
        }

        $view = 'all' === $selected ? $this->sumDays($days) : array_merge($this->emptyDay(), $days[$selected] ?? []);

        $conn = $this->doctrine->getConnection();
        $dnc  = [];
        foreach ($conn->fetchAllAssociative('SELECT reason, COUNT(*) c FROM '.MAUTIC_TABLE_PREFIX.'lead_donotcontact WHERE channel = \'email\' GROUP BY reason') as $row) {
            $dnc[(int) $row['reason']] = (int) $row['c'];
        }
        $queue = (int) $conn->fetchOne('SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'messenger_messages WHERE delivered_at IS NULL');

        // сводный отчёт по выпускам рассылок за период
        $isDate  = static fn ($v): bool => is_string($v) && 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $v);
        $repTo   = $isDate($request->query->get('to')) ? (string) $request->query->get('to') : date('Y-m-d');
        $repFrom = $isDate($request->query->get('from')) ? (string) $request->query->get('from') : date('Y-m-d', strtotime($repTo.' -30 days'));
        if ($repFrom > $repTo) {
            [$repFrom, $repTo] = [$repTo, $repFrom];
        }
        // Постмастер Mail.ru (пишет hottour-bounces.py раз в час)
        $mrFile = dirname(__DIR__, 4).'/var/'.self::MAILRU_FILE;
        $mailru = is_readable($mrFile) ? json_decode((string) file_get_contents($mrFile), true) : null;
        $mailru = is_array($mailru) ? $mailru : null;

        $bitrix   = $bridge->hasBitrix();
        $postings = $bitrix ? $bridge->fetchBitrixStats($repFrom, $repTo) : null;
        $report   = !$bitrix ? $this->buildMauticReport($repFrom, $repTo, (array) ($stats['letters'] ?? []), (string) $request->query->get('posting', ''))
            : (null === $postings ? null : $this->buildReport($postings, $stats['days'] ?? [], (string) $request->query->get('posting', ''), $mailru));

        $mrDays = [];
        foreach ((array) ($mailru['days'] ?? []) as $d => $row) {
            if ($d >= $repFrom && $d <= $repTo) {
                $mrDays[$d] = $row;
            }
        }
        krsort($mrDays);
        $mrTotal = $this->sumMailru($mrDays);

        // пауза рассылки (автопауза Spamhaus — hottour-bounces.py; файл есть — cron.sh не берёт очередь)
        $pauseFile = dirname(__DIR__, 4).'/var/'.self::PAUSE_FILE;
        $pause     = is_readable($pauseFile) ? json_decode((string) file_get_contents($pauseFile), true) : null;

        return $this->delegateView([
            'viewParameters' => [
                'pause'         => is_array($pause) ? $pause : null,
                'skip'          => BitrixBridge::skipSettings(),
                'skipDays'      => BitrixBridge::skippedHistory(14),
                'mailruPlan'    => BitrixBridge::mailruPlan(),
                'mailruDomains' => BitrixBridge::MAILRU_DOMAINS,
                'gmailDomains'  => BitrixBridge::GMAIL_DOMAINS,
                'mailru'        => $mailru,
                'mailruDays'    => $mrDays,
                'mailruTotal'   => $mrTotal,
                'warmup'    => $warmup->allowedNow(),
                'repFrom'   => $repFrom,
                'repTo'     => $repTo,
                'report'    => $report,
                'bitrix'    => $bitrix,
                'postingId' => (string) $request->query->get('posting', ''),
                'days'      => $days,
                'selected'  => $selected,
                'view'      => $view,
                'providers' => $this->sortRows($view['providers'] ?? []),
                'domains'   => array_slice($this->sortRows($view['domains'] ?? []), 0, 40, true),
                'reasons'   => $this->sortReasons($view['reasons'] ?? []),
                'recent'    => array_reverse(array_slice($stats['recent'] ?? [], -50)),
                'updated'   => $stats['updated'] ?? null,
                'pfQueue'   => $stats['postfix_queue'] ?? null,
                'mQueue'    => $queue,
                'dncBounce' => $dnc[DoNotContact::BOUNCED] ?? 0,
                'dncUnsub'  => $dnc[DoNotContact::UNSUBSCRIBED] ?? 0,
                'unsubs'    => $this->unsubscribed(),
            ],
            'contentTemplate' => '@HottourBitrix24/Delivery/index.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#hottour_delivery',
                'mauticContent' => 'hottourDelivery',
                'route'         => $this->generateUrl('hottour_delivery', 'all' === $selected || '' === $selected ? [] : ['day' => $selected]),
            ],
        ]);
    }

    /**
     * Кто отписался (последние 500): контакт, время по Алматы и откуда — письмо Mautic, жалоба «Это спам» или САМО-турагент.
     *
     * @return list<array<string, mixed>>
     */
    private function unsubscribed(): array
    {
        $p     = MAUTIC_TABLE_PREFIX;
        $local = new \DateTimeZone('Asia/Almaty');
        $utc   = new \DateTimeZone('UTC');
        $rows  = $this->doctrine->getConnection()->fetchAllAssociative(
            "SELECT l.id, l.email, l.firstname, l.lastname, l.company, d.date_added, d.comments, e.name mailing
             FROM {$p}lead_donotcontact d JOIN {$p}leads l ON l.id = d.lead_id LEFT JOIN {$p}emails e ON e.id = d.channel_id
             WHERE d.channel = 'email' AND d.reason = ? ORDER BY d.date_added DESC, d.id DESC LIMIT 500",
            [DoNotContact::UNSUBSCRIBED]
        );
        foreach ($rows as &$r) {
            $r['when'] = (new \DateTimeImmutable((string) $r['date_added'], $utc))->setTimezone($local)->format('d.m.Y H:i');
            $r['spam'] = 1 === preg_match('/spam|спам/iu', (string) $r['comments']);
        }
        unset($r);

        return $rows;
    }

    /**
     * «Не отправлять на почтовые службы» — сохранение переключателей (только администратор).
     */
    public function skipAction(Request $request): Response
    {
        if (!$this->user->isAdmin()) {
            throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('Только для администратора');
        }
        if (!$this->isCsrfTokenValid('hottour_skip', (string) $request->request->get('_token'))) {
            $this->addFlashMessage('Форма устарела — обновите страницу и сохраните ещё раз.', [], 'error');

            return $this->redirectToRoute('hottour_delivery');
        }

        $extra = preg_split('/[\s,;]+/u', (string) $request->request->get('extra', ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        BitrixBridge::setSkip(
            (bool) $request->request->get('mailru'),
            (bool) $request->request->get('gmail'),
            $extra,
            (int) $request->request->get('mailru_limit', 0)
        );
        $this->addFlashMessage('Настройки отправки по почтовым службам сохранены.');

        return $this->redirect($this->generateUrl('hottour_delivery').'#skip-domains');
    }

    /**
     * Выпуски Битрикса + доставка Postfix по часам. Окно выпуска: от часа его начала до часа
     * начала следующего выпуска (выпуски не пересекаются), последнего — до сейчас.
     *
     * @param list<array<string, mixed>>          $postings
     * @param array<string, array<string, mixed>> $days
     *
     * @return array{rows: list<array<string, mixed>>, total: array<string, mixed>, all: list<array<string, mixed>>}
     */
    private function buildReport(array $postings, array $days, string $only, ?array $mailru = null): array
    {
        $mrDays     = (array) ($mailru['days'] ?? []);
        $mrPostings = (array) ($mailru['postings'] ?? []);
        $firstDay = [] === $days ? null : min(array_keys($days));
        usort($postings, static fn (array $a, array $b): int => strcmp((string) $a['DATE_START'], (string) $b['DATE_START']));

        // все выпуски с данными Postfix — по часам; окно до начала следующего выпуска
        $rows = [];
        foreach ($postings as $i => $p) {
            $start = substr((string) $p['DATE_START'], 0, 13); // ГГГГ-ММ-ДД ЧЧ
            $end   = isset($postings[$i + 1]) ? substr((string) $postings[$i + 1]['DATE_START'], 0, 13) : '9999-99-99 99';
            $deliv = null;
            if (null !== $firstDay && substr($start, 0, 10) >= $firstDay) {
                $deliv = ['sent' => 0, 'hard' => 0, 'fired' => 0, 'blocked' => 0, 'other' => 0];
                foreach ($days as $day => $d) {
                    foreach ($d['hours'] ?? [] as $h => $c) {
                        $key = $day.' '.$h;
                        if ($key >= $start && $key < $end) {
                            foreach ($deliv as $k => $_) {
                                $deliv[$k] += (int) ($c[$k] ?? 0);
                            }
                        }
                    }
                }
            }

            // Mail.ru: точно по выпуску (заголовок X-Mailru-Msgtype, с 29.11.2026) или по дням окна выпуска
            $mr       = $mrPostings[(string) $p['ID']] ?? null;
            $mrApprox = false;
            if (null === $mr && [] !== $mrDays) {
                $dEnd = substr($end, 0, 10);
                $sel  = array_filter($mrDays, static fn ($k): bool => $k >= substr($start, 0, 10) && ($k < $dEnd || substr($start, 0, 10) === $dEnd), ARRAY_FILTER_USE_KEY);
                $mr       = $this->sumMailru($sel);
                $mrApprox = null !== $mr;
            }

            $rows[] = [
                'mailru'       => $mr,
                'mailruApprox' => $mrApprox,
                'id'        => (string) $p['ID'],
                'title'     => (string) ($p['TITLE'] ?: $p['SUBJECT'] ?: 'Выпуск #'.$p['ID']),
                'subject'   => (string) ($p['SUBJECT'] ?? ''),
                'start'     => (string) $p['DATE_START'],
                'finish'    => $p['DATE_SENT'],
                'status'    => (string) $p['STATUS'],
                'all'       => (int) $p['COUNT_SEND_ALL'],
                'passed'    => (int) $p['COUNT_SEND_SUCCESS'],
                'errors'    => (int) $p['COUNT_SEND_ERROR'],
                'waiting'   => (int) $p['COUNT_SEND_NONE'],
                'read'      => (int) $p['COUNT_READ'],
                'click'     => (int) $p['COUNT_CLICK'],
                'unsub'     => (int) $p['COUNT_UNSUB'],
                'delivery'  => $deliv,
            ];
        }
        return $this->reportTotals(array_reverse($rows), $only); // новые сверху
    }

    /**
     * Рассылки самого Mautic (Битрикса нет): адресаты, прочтения, клики, отписки — из базы Mautic;
     * доставка — по каждому письму из журнала Postfix (метка письма tracking_hash → итог, пишет hottour-bounces.py).
     *
     * @param array<string, array{0: string, 1: string}> $letters
     *
     * @return array{rows: list<array<string, mixed>>, total: array<string, mixed>, all: list<array<string, mixed>>}
     */
    private function buildMauticReport(string $from, string $to, array $letters, string $only): array
    {
        $conn = $this->doctrine->getConnection();
        $p    = MAUTIC_TABLE_PREFIX;
        $tz   = new \DateTimeZone('Asia/Almaty');
        $utc  = new \DateTimeZone('UTC');
        $local = static fn (string $v): string => (new \DateTimeImmutable($v, $utc))->setTimezone($tz)->format('Y-m-d H:i:s');

        $emails = $conn->fetchAllAssociative(
            "SELECT s.email_id id, e.name, e.subject, MIN(s.date_sent) start, COUNT(*) c, SUM(s.is_read) rd, SUM(s.is_failed) failed
             FROM {$p}email_stats s JOIN {$p}emails e ON e.id = s.email_id
             GROUP BY s.email_id, e.name, e.subject HAVING start >= ? AND start < ? ORDER BY start DESC",
            [
                (new \DateTimeImmutable($from, $tz))->setTimezone($utc)->format('Y-m-d H:i:s'),
                (new \DateTimeImmutable($to, $tz))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'),
            ]
        );

        $rows = [];
        foreach ($emails as $e) {
            $id = (int) $e['id'];
            // ждут своего дня в очереди Mautic (суточный лимит)
            $q = $conn->fetchAssociative(
                "SELECT COUNT(*) c, MAX(available_at) until FROM {$p}messenger_messages WHERE delivered_at IS NULL AND body LIKE ?",
                ['%emailId__;i:'.$id.';%']
            ) ?: ['c' => 0, 'until' => null];

            $d = ['sent' => 0, 'hard' => 0, 'fired' => 0, 'blocked' => 0, 'other' => 0, 'deferred' => 0];
            foreach ($conn->iterateColumn("SELECT tracking_hash FROM {$p}email_stats WHERE email_id = ?", [$id]) as $hash) {
                $kind = $letters[(string) $hash][0] ?? null;
                if (null !== $kind && isset($d[$kind])) {
                    ++$d[$kind];
                }
            }

            $rows[] = [
                'mailru'       => null,
                'mailruApprox' => false,
                'id'        => (string) $id,
                'title'     => (string) $e['name'],
                'subject'   => (string) $e['subject'],
                'start'     => $local((string) $e['start']),
                'finish'    => null,
                'until'     => $q['until'] ? $local((string) $q['until']) : null,
                'status'    => '',
                'all'       => (int) $e['c'],
                'passed'    => max(0, (int) $e['c'] - (int) $q['c'] - (int) $e['failed']),
                'errors'    => (int) $e['failed'],
                'waiting'   => (int) $q['c'],
                'read'      => (int) $e['rd'],
                'click'     => (int) $conn->fetchOne("SELECT COUNT(DISTINCT lead_id) FROM {$p}page_hits WHERE email_id = ?", [$id]),
                'unsub'     => (int) $conn->fetchOne("SELECT COUNT(DISTINCT lead_id) FROM {$p}lead_donotcontact WHERE channel = 'email' AND channel_id = ? AND reason = ?", [$id, DoNotContact::UNSUBSCRIBED]),
                'delivery'  => $d,
            ];
        }

        return $this->reportTotals($rows, $only);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array{rows: list<array<string, mixed>>, total: array<string, mixed>, all: list<array<string, mixed>>}
     */
    private function reportTotals(array $rows, string $only): array
    {
        $all = $rows;
        if ('' !== $only) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['id'] === $only));
        }

        $total = ['all' => 0, 'passed' => 0, 'errors' => 0, 'read' => 0, 'click' => 0, 'unsub' => 0, 'delivery' => null];
        foreach ($rows as $r) {
            foreach (['all', 'passed', 'errors', 'read', 'click', 'unsub'] as $k) {
                $total[$k] += $r[$k];
            }
            if (null !== $r['delivery']) {
                $total['delivery'] ??= ['sent' => 0, 'hard' => 0, 'fired' => 0, 'blocked' => 0, 'other' => 0];
                foreach ($r['delivery'] as $k => $v) {
                    $total['delivery'][$k] = ($total['delivery'][$k] ?? 0) + $v;
                }
            }
        }

        return ['rows' => $rows, 'total' => $total, 'all' => $all];
    }

    /** @return array<string, mixed> */
    private function emptyDay(): array
    {
        return ['sent' => 0, 'hard' => 0, 'fired' => 0, 'blocked' => 0, 'other' => 0, 'deferred' => 0, 'providers' => [], 'domains' => [], 'reasons' => []];
    }

    /**
     * @param array<string, array<string, mixed>> $days
     *
     * @return array<string, mixed>
     */
    private function sumDays(array $days): array
    {
        $sum = $this->emptyDay();
        foreach ($days as $d) {
            foreach (['sent', 'hard', 'fired', 'blocked', 'other', 'deferred'] as $k) {
                $sum[$k] += (int) ($d[$k] ?? 0);
            }
            foreach (['providers', 'domains'] as $bucket) {
                foreach ($d[$bucket] ?? [] as $name => $row) {
                    foreach ($row as $k => $v) {
                        $sum[$bucket][$name][$k] = ($sum[$bucket][$name][$k] ?? 0) + (int) $v;
                    }
                }
            }
            foreach ($d['reasons'] ?? [] as $key => $r) {
                $sum['reasons'][$key] ??= ['kind' => $r['kind'], 'text' => $r['text'] ?? $key, 'count' => 0];
                $sum['reasons'][$key]['count'] += (int) $r['count'];
            }
        }

        return $sum;
    }

    /**
     * @param array<string, array<string, int>> $rows
     *
     * @return array<string, array<string, int>>
     */
    private function sortRows(array $rows): array
    {
        $total = static fn (array $r): int => ($r['sent'] ?? 0) + ($r['hard'] ?? 0) + ($r['fired'] ?? 0) + ($r['blocked'] ?? 0) + ($r['other'] ?? 0);
        uasort($rows, static fn (array $a, array $b): int => $total($b) <=> $total($a));

        return $rows;
    }

    /**
     * @param array<string, array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function sortReasons(array $rows): array
    {
        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return array_slice($rows, 0, 25);
    }
}
