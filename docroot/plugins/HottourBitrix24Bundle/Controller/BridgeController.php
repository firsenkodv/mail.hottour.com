<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Controller;

use MauticPlugin\HottourBitrix24Bundle\Service\BitrixBridge;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Публичные адреса моста (ключ — заголовок X-Hottour-Key):
 *   POST /b24/send    {"to": "...", "raw": "заголовки\r\n\r\nтело"}  — письмо рассылки Битрикса в очередь
 *   POST /b24/dnc     {"email": "...", "action": "unsub|bounce|unblock", "comment": "..."} — из Битрикса
 *   POST /b24/bounce  {"email": "...", "comment": "...", "kind": "bounce|fired"} — несуществующий адрес из журнала Postfix
 *                     (fired — Microsoft 365 «сотрудника нет»: в Битриксе поле «Уволен»;
 *                      full — ящик переполнен: временный запрет на BitrixBridge::HOLD_DAYS дней, ответ status=held;
 *                      complaint — жалоба «Это спам» из FBL-отчёта Mail.ru: как отписка, DNC + стоп-лист Битрикса)
 */
final class BridgeController
{
    public function __construct(private BitrixBridge $bridge, private LoggerInterface $logger)
    {
    }

    public function sendAction(Request $request): JsonResponse
    {
        return $this->handle($request, function (array $in) {
            return ['status' => $this->bridge->enqueue((string) ($in['to'] ?? ''), (string) ($in['raw'] ?? ''))];
        });
    }

    public function dncAction(Request $request): JsonResponse
    {
        return $this->handle($request, function (array $in) {
            $email  = (string) ($in['email'] ?? '');
            $action = (string) ($in['action'] ?? '');

            if ('unblock' === $action) {
                $this->bridge->unblock($email);
            } elseif (in_array($action, ['unsub', 'bounce'], true)) {
                // пришло из Битрикса — обратно в Битрикс не отправляем
                $this->bridge->block($email, $action, (string) ($in['comment'] ?? 'Битрикс24'), false);
            } else {
                throw new \InvalidArgumentException('action: unsub|bounce|unblock');
            }

            return ['status' => $action];
        });
    }

    public function bounceAction(Request $request): JsonResponse
    {
        return $this->handle($request, function (array $in) {
            if ('full' === ($in['kind'] ?? '')) { // ящик переполнен — временный запрет, без DNC и стоп-листа Битрикса
                $until = $this->bridge->hold((string) ($in['email'] ?? ''), (string) ($in['comment'] ?? 'Postfix'));

                return ['status' => 'held', 'until' => date('Y-m-d', $until)];
            }
            if ('complaint' === ($in['kind'] ?? '')) { // жалоба на спам (FBL) — как отписка
                $this->bridge->block((string) ($in['email'] ?? ''), 'unsub', (string) ($in['comment'] ?? 'FBL'), true, 'unsub');

                return ['status' => 'complaint'];
            }
            $kind = 'fired' === ($in['kind'] ?? '') ? 'fired' : 'bounce';
            $this->bridge->block((string) ($in['email'] ?? ''), 'bounce', (string) ($in['comment'] ?? 'Postfix'), true, $kind);

            return ['status' => $kind];
        });
    }

    private function handle(Request $request, callable $fn): JsonResponse
    {
        if (!$this->bridge->isAuthorized($request->headers->get('X-Hottour-Key'))) {
            return new JsonResponse(['ok' => false, 'error' => 'forbidden'], 403);
        }

        $in = json_decode((string) $request->getContent(), true);
        if (!is_array($in)) {
            $in = $request->request->all();
        }

        try {
            return new JsonResponse(['ok' => true] + $fn($in));
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            $this->logger->error('Bitrix24 bridge: '.$e->getMessage());

            return new JsonResponse(['ok' => false, 'error' => 'internal'], 500);
        }
    }
}
