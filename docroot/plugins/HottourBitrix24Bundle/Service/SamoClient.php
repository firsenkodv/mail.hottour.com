<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Service;

/**
 * Клиент API провайдера данных «САМО-турагент» v1 (коробочная версия).
 *
 *   POST {base}/api/v1/_service/login  с Authorization: Basic → sid
 *   дальше все запросы с Cookie sid=<sid>
 *   списки: GET {base}/api/v1/<тип>?ptakerecords=N&pskiprecords=M&<фильтры>
 *   POST {base}/api/v1/_service/logout
 *
 * Доступ к провайдеру ограничен списком IP самого САМО (HTTPAccess=htaSomeIP);
 * 185.111.105.50 в списке есть. Пароль идёт по HTTP в Basic — пользователь
 * mautic имеет роль только на чтение физлиц (ТЗ §6.0).
 */
final class SamoClient
{
    public const PAGE_SIZE = 500;

    private string $base;

    private ?string $sid = null;

    public function __construct(
        string $baseUrl,
        private string $login,
        private string $password,
        private int $pauseMicroseconds = 1_000_000,
    ) {
        $baseUrl = rtrim(trim($baseUrl), '/');
        $baseUrl = preg_replace('~/api/v1$~', '', $baseUrl) ?? $baseUrl;

        if (!preg_match('~^https?://[^/\s]+$~', $baseUrl)) {
            throw new \InvalidArgumentException('Адрес провайдера САМО должен иметь вид http://185.111.106.11:8800');
        }

        $this->base = $baseUrl.'/api/v1/';
    }

    public function __destruct()
    {
        $this->logout();
    }

    /**
     * @return array<string, mixed> ответ входа без sid (name, userid, officeid, version …)
     */
    public function login(): array
    {
        $response = $this->request('POST', '_service/login', [], [
            'Authorization: Basic '.base64_encode($this->login.':'.$this->password),
        ], false);

        $sid = (string) ($response['sid'] ?? $response['packet']['sid'] ?? '');

        if ('' === $sid) {
            throw new \RuntimeException('САМО: вход не выполнен, в ответе нет sid (проверьте логин и пароль пользователя mautic).');
        }

        $this->sid = $sid;
        unset($response['sid']);

        return $response;
    }

    public function logout(): void
    {
        if (null === $this->sid) {
            return;
        }

        try {
            $this->request('POST', '_service/logout');
        } catch (\Throwable) {
            // сессия всё равно истечёт сама
        }

        $this->sid = null;
    }

    /**
     * @param array<string, scalar> $query
     *
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = []): array
    {
        if (null === $this->sid) {
            $this->login();
        }

        return $this->request('GET', $path, $query);
    }

    /**
     * Постранично отдаёт строки списка, пока не придёт неполная страница.
     *
     * @param array<string, scalar> $filters
     *
     * @return \Generator<int, array<int, array<string, mixed>>>
     */
    public function pages(string $type, array $filters = [], int $limit = 0): \Generator
    {
        $skip = 0;

        while (true) {
            $take = self::PAGE_SIZE;

            if ($limit > 0) {
                $take = min($take, $limit - $skip);

                if ($take <= 0) {
                    return;
                }
            }

            $rows = self::rows($this->get($type, $filters + ['ptakerecords' => $take, 'pskiprecords' => $skip]));

            if ([] !== $rows) {
                yield $rows;
            }

            if (count($rows) < $take) {
                return;
            }

            $skip += count($rows);
            usleep($this->pauseMicroseconds);
        }
    }

    /**
     * Строки списка из ответа провайдера: {"packet":[...]} или сразу [...].
     *
     * @param array<mixed> $response
     *
     * @return array<int, array<string, mixed>>
     */
    public static function rows(array $response): array
    {
        $rows = $response['packet'] ?? $response;

        if (!is_array($rows) || !array_is_list($rows)) {
            return [];
        }

        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * @param array<string, scalar> $query
     * @param array<int, string>    $headers
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, array $query = [], array $headers = [], bool $withSid = true): array
    {
        $url = $this->base.ltrim($path, '/').([] === $query ? '' : '?'.http_build_query($query));

        if ($withSid && null !== $this->sid) {
            $headers[] = 'Cookie: sid='.$this->sid;
        }

        $headers[] = 'Accept: application/json';
        $attempt   = 0;

        while (true) {
            ++$attempt;
            $ch      = curl_init($url);
            $options = [
                CURLOPT_CUSTOMREQUEST  => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT        => 120,
                CURLOPT_HTTPHEADER     => $headers,
            ];

            if ('POST' === $method) {
                $options[CURLOPT_POSTFIELDS] = '';
            }

            curl_setopt_array($ch, $options);

            $body  = curl_exec($ch);
            $code  = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            // сбой связи или перегрузка провайдера — до 3 попыток с паузой
            if ((false === $body || $code >= 500) && $attempt < 3) {
                sleep(5 * $attempt);

                continue;
            }

            if (false === $body) {
                throw new \RuntimeException("САМО: нет ответа от {$this->base} ({$error})");
            }

            if (401 === $code || 403 === $code) {
                throw new \RuntimeException("САМО: доступ запрещён ({$code}) к {$path} — логин/пароль или права роли «API Mautic».");
            }

            if ($code >= 400) {
                throw new \RuntimeException(sprintf('САМО: %d на %s %s: %s', $code, $method, $path, mb_substr(trim((string) $body), 0, 300)));
            }

            if ('' === trim((string) $body)) {
                return [];
            }

            $data = json_decode((string) $body, true);

            if (!is_array($data)) {
                throw new \RuntimeException(sprintf('САМО: ответ на %s — не JSON: %s', $path, mb_substr(trim((string) $body), 0, 200)));
            }

            return $data;
        }
    }
}
