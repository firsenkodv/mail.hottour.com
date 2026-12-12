<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\EventListener;

use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\HottourBitrix24Bundle\Service\BitrixBridge;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Повторная проверка запрета В МОМЕНТ ОТПРАВКИ письма рассылки Битрикса.
 *
 * Мост ставит письмо в очередь Mautic, проверив запрет только тогда. Пока письмо ждёт
 * (очередь, повторы), человек может отписаться или его адрес окажется несуществующим —
 * тогда письмо не отправляется (MessageEvent::reject). Касается только «сырых» писем
 * моста (RawMessage, не Email) — свои письма Mautic проверяет сам.
 */
final class SendGuardSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private LeadModel $leadModel,
        private DoNotContact $dnc,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // раньше остальных подписчиков, чтобы отклонённое письмо дальше не обрабатывалось
        return [MessageEvent::class => ['onMessage', 255]];
    }

    public function onMessage(MessageEvent $event): void
    {
        if ($event->getMessage() instanceof Email) {
            return;
        }
        if ($event->isQueued()) {
            // лимит Mail.ru: письмо ждёт в очереди своего места в плане (BitrixBridge::mailruSlot)
            if (BitrixBridge::$pendingDelayMs > 0) {
                $event->addStamp(new DelayStamp(BitrixBridge::$pendingDelayMs));
            }

            return;
        }

        $recipients = array_map(static fn (Address $a): string => mb_strtolower($a->getAddress()), $event->getEnvelope()->getRecipients());

        foreach ($recipients as $email) {
            if (null !== BitrixBridge::heldUntil($email)) {
                $event->reject();
                $this->logger->warning("Bitrix24 bridge: письмо из очереди НЕ отправлено — ящик переполнен, временный запрет {$email}");
                self::note($email.' (переполнен)');

                return;
            }
            // «Не отправлять на Mail.ru / Gmail / …» (страница «Доставка рассылок») — снять письмо из очереди
            if (null !== ($group = BitrixBridge::pausedDomain($email))) {
                $event->reject();
                $this->logger->info("Bitrix24 bridge: отправка на эту почтовую службу выключена — письмо из очереди не отправлено: {$email}");
                self::note($email.' (почтовая служба отключена)');
                BitrixBridge::notePaused($group);

                return;
            }
            $found = $this->leadModel->getRepository()->getLeadsByFieldValue('email', $email);
            foreach ($found as $lead) {
                if (DNC::IS_CONTACTABLE !== $this->dnc->isContactable($lead, 'email')) {
                    $event->reject();
                    $this->logger->warning("Bitrix24 bridge: письмо из очереди НЕ отправлено — запрет на {$email}");
                    self::note($email);

                    return;
                }
            }
        }
    }

    /** Журнал отклонённых при отправке: mautic/var/hottour-send-guard.log. */
    private static function note(string $email): void
    {
        @file_put_contents(dirname(__DIR__, 4).'/var/hottour-send-guard.log', date('Y-m-d H:i:s').' '.$email."\n", FILE_APPEND);
    }
}
