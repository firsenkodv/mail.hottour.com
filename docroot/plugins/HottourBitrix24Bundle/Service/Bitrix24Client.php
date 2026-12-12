<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Service;

/**
 * Минимальный клиент REST Битрикс24 через входящий вебхук.
 *
 * Адрес вебхука: https://CRM_HOST_TODO/rest/<user>/<code>/ — метод
 * дописывается в конец: .../crm.contact.list.json
 */
final class Bitrix24Client
{
    private const PAGE_SIZE = 50;

    private string $baseUrl;

    public function __construct(string $webhookUrl, private int $pauseMicroseconds = 500_000)
    {
        $webhookUrl = trim($webhookUrl);

        if (!preg_match('~^https://[^/]+/rest/\d+/[^/]+/?$~', $webhookUrl)) {
            throw new \InvalidArgumentException('Адрес вебхука должен иметь вид https://CRM_HOST_TODO/rest/<номер>/<код>/');
        }

        $this->baseUrl = rtrim($webhookUrl, '/').'/';
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed> весь ответ Битрикса (result, total, next, time)
     */
    public function call(string $method, array $params = []): array
    {
        $attempt = 0;

        while (true) {
            ++$attempt;
            $ch = curl_init($this->baseUrl.$method.'.json');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query($params),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT        => 90,
                CURLOPT_HTTPHEADER     => ['Accept: application/json'],
                CURLOPT_USERAGENT      => 'mail.hottour.com Mautic Bitrix24 sync',
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err  = curl_error($ch);
            curl_close($ch);

            if (false === $body) {
                if ($attempt < 4) {
                    sleep(2 * $attempt);
                    continue;
                }
                throw new \RuntimeException("Битрикс24 {$method}: нет ответа ({$err})");
            }

            $data = json_decode((string) $body, true);

            if (!is_array($data)) {
                throw new \RuntimeException("Битрикс24 {$method}: HTTP {$code}, ответ не JSON");
            }

            if (isset($data['error'])) {
                // QUERY_LIMIT_EXCEEDED — слишком часто, подождать и повторить
                if ('QUERY_LIMIT_EXCEEDED' === $data['error'] && $attempt < 6) {
                    sleep(2 * $attempt);
                    continue;
                }
                throw new \RuntimeException(sprintf('Битрикс24 %s: %s — %s', $method, $data['error'], $data['error_description'] ?? ''));
            }

            if ($this->pauseMicroseconds > 0) {
                usleep($this->pauseMicroseconds);
            }

            return $data;
        }
    }

    /**
     * Перебор больших списков без «start=N»: сортировка по ID и фильтр >ID
     * (рекомендация Битрикса для быстрых выгрузок, start=-1 без подсчёта total).
     *
     * @param array<string, mixed> $filter
     * @param array<string>        $select
     *
     * @return \Generator<int, array<int, array<string, mixed>>> страницы по 50 записей
     */
    public function pages(string $listMethod, array $filter, array $select): \Generator
    {
        $lastId = 0;

        while (true) {
            $response = $this->call($listMethod, [
                'order'  => ['ID' => 'ASC'],
                'filter' => $filter + ['>ID' => $lastId],
                'select' => $select,
                'start'  => -1,
            ]);

            $rows = $response['result'] ?? [];

            if (!is_array($rows) || [] === $rows) {
                return;
            }

            yield $rows;

            $lastId = (int) end($rows)['ID'];

            if (count($rows) < self::PAGE_SIZE) {
                return;
            }
        }
    }

    /**
     * Справочник crm.status (типы контактов, источники, стадии лидов): STATUS_ID => NAME.
     *
     * @return array<string, string>
     */
    public function statuses(string $entityId): array
    {
        $out = [];

        foreach ($this->call('crm.status.list', ['filter' => ['ENTITY_ID' => $entityId]])['result'] ?? [] as $row) {
            $out[(string) $row['STATUS_ID']] = (string) $row['NAME'];
        }

        return $out;
    }

    /**
     * Названия компаний по ID (одним запросом на страницу контактов).
     *
     * @param array<int> $ids
     *
     * @return array<int, string>
     */
    public function companyTitles(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        if ([] === $ids) {
            return [];
        }

        $out = [];

        foreach (array_chunk($ids, self::PAGE_SIZE) as $chunk) {
            $rows = $this->call('crm.company.list', [
                'filter' => ['ID' => $chunk],
                'select' => ['ID', 'TITLE'],
                'start'  => -1,
            ])['result'] ?? [];

            foreach ($rows as $row) {
                $out[(int) $row['ID']] = (string) $row['TITLE'];
            }
        }

        return $out;
    }
}
