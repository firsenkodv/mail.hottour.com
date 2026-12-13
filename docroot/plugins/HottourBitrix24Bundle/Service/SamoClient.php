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
 * mautic (роль «API Mautic», расширена 13.12.2026): чтение и изменение физлиц,
 * чтение заявок (ТЗ §6.0).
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
     * Карточка контрагента (физлица) целиком: recipient/<id> → packet.
     * «Отказ от рекламы» — в packet.human[0].reclamadisclaim (в списке human
     * этого поля нет, а тип human в API не открывается по id — 403).
     *
     * @return array<string, mixed>
     */
    public function card(int $id): array
    {
        $data = $this->get('recipient/'.$id);

        return is_array($data['packet'] ?? null) ? $data['packet'] : [];
    }

    public static function reclamaDisclaim(array $card): ?bool
    {
        $human = $card['human'] ?? null;
        $human = is_array($human) && array_is_list($human) ? ($human[0] ?? null) : $human;

        if (!is_array($human) || !array_key_exists('reclamadisclaim', $human) || null === $human['reclamadisclaim']) {
            return null;
        }

        return (bool) $human['reclamadisclaim'];
    }

    /**
     * Ставит/снимает «отказ от рекламы» в карточке САМО. Чтобы не затереть
     * другие поля, отправляется полная карточка из ответа блокировки
     * (lock → PUT с __hash__), изменено только одно поле; при ошибке — unlock.
     *
     * @return bool true — изменено, false — уже было так
     */
    public function setReclamaDisclaim(int $id, bool $value): bool
    {
        if (null === $this->sid) {
            $this->login();
        }

        $locked = $this->request('GET', 'recipient/'.$id.'/lock');
        $packet = $locked['packet'] ?? null;
        $hash   = $locked['__hash__'] ?? null;

        if (!is_array($packet) || null === $hash) {
            throw new \RuntimeException("САМО: карточка {$id} не заблокирована для изменения (нет packet/__hash__).");
        }

        try {
            if ($value === self::reclamaDisclaim($packet)) {
                $this->request('PUT', 'recipient/'.$id.'/unlock');

                return false;
            }

            if (is_array($packet['human'] ?? null) && array_is_list($packet['human']) && isset($packet['human'][0])) {
                $packet['human'][0]['reclamadisclaim'] = $value;
            } elseif (is_array($packet['human'] ?? null)) {
                $packet['human']['reclamadisclaim'] = $value;
            } else {
                throw new \RuntimeException("САМО: у карточки {$id} нет данных физлица.");
            }

            $this->request('PUT', 'recipient/'.$id, [], [], true, ['packet' => $packet, '__hash__' => $hash]);
        } catch (\Throwable $e) {
            try {
                $this->request('PUT', 'recipient/'.$id.'/unlock');
            } catch (\Throwable) {
                // блокировка снимется сама по таймауту сессии
            }

            throw $e;
        }

        return true;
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
     * @param array<string, scalar>     $query
     * @param array<int, string>        $headers
     * @param array<string, mixed>|null $body    JSON-тело (PUT)
     *
     * @return array<mixed>
     */
    private function request(string $method, string $path, array $query = [], array $headers = [], bool $withSid = true, ?array $body = null): array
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

            if (null !== $body) {
                $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
            } elseif ('POST' === $method || 'PUT' === $method) {
                $options[CURLOPT_POSTFIELDS] = '';
            }

            curl_setopt_array($ch, $options);

            $resp  = curl_exec($ch);
            $code  = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            // сбой связи или перегрузка провайдера — до 3 попыток с паузой
            if ((false === $resp || $code >= 500) && $attempt < 3 && 'GET' === $method) {
                sleep(5 * $attempt);

                continue;
            }

            if (false === $resp) {
                throw new \RuntimeException("САМО: нет ответа от {$this->base} ({$error})");
            }

            if (401 === $code || 403 === $code) {
                throw new \RuntimeException("САМО: доступ запрещён ({$code}) к {$path} — логин/пароль или права роли «API Mautic».");
            }

            if ($code >= 400) {
                throw new \RuntimeException(sprintf('САМО: %d на %s %s: %s', $code, $method, $path, mb_substr(trim((string) $resp), 0, 300)));
            }

            if ('' === trim((string) $resp)) {
                return [];
            }

            $data = json_decode((string) $resp, true);

            if (!is_array($data)) {
                throw new \RuntimeException(sprintf('САМО: ответ на %s — не JSON: %s', $path, mb_substr(trim((string) $resp), 0, 200)));
            }

            return $data;
        }
    }
}
