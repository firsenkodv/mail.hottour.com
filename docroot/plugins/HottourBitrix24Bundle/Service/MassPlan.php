<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Service;

/**
 * Суточный лимит СОБСТВЕННЫХ массовых писем Mautic (сегментные рассылки, в т. ч. черновики из Form Studio).
 *
 * Каждое письмо при постановке в очередь получает место в первом дне (по Алматы), где не набран ни общий
 * лимит (var/hottour-mautic-plan.json), ни — для адресов Mail.ru — суточный лимит Mail.ru (общий план
 * с рассылками Битрикса, var/hottour-mailru-plan.json). Внутри дня — равномерно в окне отправки.
 * Сверх лимита письма не теряются, а ждут в очереди своего дня (DelayStamp в SendGuardSubscriber).
 * Письма Битрикса, тестовые и служебные письма сюда не попадают.
 */
final class MassPlan
{
    public static function file(): string
    {
        return dirname(__DIR__, 4).'/var/hottour-mautic-plan.json';
    }

    /**
     * Занять место. $buckets — файл плана → лимит в сутки (0 — без лимита, план не ведётся).
     *
     * @param array<string, int>  $buckets
     * @param array{0:int, 1:int} $window  часы отправки [с, до)
     */
    public static function take(array $buckets, array $window, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $buckets = array_filter($buckets, static fn (int $l): bool => $l > 0);
        if (!$buckets) {
            return $now;
        }
        [$h1, $h2] = $window[1] > $window[0] ? $window : [0, 24];

        $open = $plans = [];
        try {
            foreach ($buckets as $file => $limit) {
                $fp = @fopen($file, 'c+');
                if (!$fp || !flock($fp, LOCK_EX)) {
                    throw new \RuntimeException('План отправки недоступен: '.basename($file)); // без плана не шлём — иначе уйдёт всё сразу
                }
                $open[$file]  = $fp;
                $plans[$file] = (array) json_decode((string) stream_get_contents($fp), true);
            }

            $today = $now->setTime(0, 0);
            $day   = (int) $now->format('G') >= $h2 ? $today->modify('+1 day') : $today;
            for ($i = 0; $i < 400; ++$i, $day = $day->modify('+1 day')) {
                foreach ($buckets as $file => $limit) {
                    if ((int) ($plans[$file][$day->format('Y-m-d')] ?? 0) >= $limit) {
                        continue 2;
                    }
                }
                break;
            }

            $key  = $day->format('Y-m-d');
            $old  = $now->modify('-30 days')->format('Y-m-d');
            $part = 0.0; // доля окна: по самому заполненному из лимитов
            foreach ($buckets as $file => $limit) {
                $n                  = (int) ($plans[$file][$key] ?? 0);
                $part               = max($part, $n / $limit);
                $plans[$file][$key] = $n + 1;
                $plan               = array_filter($plans[$file], static fn ($k): bool => (string) $k >= $old, ARRAY_FILTER_USE_KEY);
                ksort($plan);
                ftruncate($open[$file], 0);
                rewind($open[$file]);
                fwrite($open[$file], (string) json_encode($plan));
                fflush($open[$file]);
            }
        } finally {
            foreach ($open as $fp) {
                flock($fp, LOCK_UN);
                fclose($fp);
            }
        }

        $from = max($day->setTime($h1, 0), $now); // сегодня — по остатку окна, без пачки «за утро»
        $to   = $day->setTime($h2, 0);

        return $from->modify('+'.(int) floor($part * max(0, $to->getTimestamp() - $from->getTimestamp())).' seconds');
    }
}
