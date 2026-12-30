<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\EventListener;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\HottourBitrix24Bundle\Service\BitrixBridge;
use MauticPlugin\HottourBitrix24Bundle\Service\MassPlan;
use MauticPlugin\HottourBitrix24Bundle\Service\WarmupBudget;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Повторная проверка запрета В МОМЕНТ ОТПРАВКИ письма рассылки.
 *
 * Мост Битрикса и рассылки Mautic ставят письмо в очередь, проверив запрет только тогда.
 * Пока письмо ждёт (очередь, лимит прогрева, повторы), человек может отписаться, адрес
 * может оказаться несуществующим или ящик переполненным — тогда письмо не отправляется
 * (MessageEvent::reject). Касается писем рассылок (WarmupBudget::isBulk): «сырых» писем
 * моста и писем Mautic по сегментам/кампаниям; служебные письма Mautic не трогаются.
 */
final class SendGuardSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private LeadModel $leadModel,
        private DoNotContact $dnc,
        private LoggerInterface $logger,
        private CoreParametersHelper $params,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // раньше остальных подписчиков, чтобы отклонённое письмо дальше не обрабатывалось
        return [MessageEvent::class => ['onMessage', 255]];
    }

    public function onMessage(MessageEvent $event): void
    {
        if (!WarmupBudget::isBulk($event->getMessage())) {
            return;
        }
        if ($event->isQueued()) {
            $message = $event->getMessage();
            if ($message instanceof Email) {
                // «Precedence: Bulk» Mautic ставит только сегментным рассылкам (EmailModel::sendEmailToLists)
                if (0 === strcasecmp('Bulk', (string) $message->getHeaders()->get('Precedence')?->getBodyAsString())) {
                    $this->planMass($event);
                }

                return;
            }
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

    /** Рассылка самого Mautic: место в плане — общий лимит в сутки и лимит Mail.ru (MassPlan). */
    private function planMass(MessageEvent $event): void
    {
        $mailru = false;
        foreach ($event->getEnvelope()->getRecipients() as $a) {
            $mailru = $mailru || BitrixBridge::isMailru($a->getAddress());
        }
        $buckets = [MassPlan::file() => (int) $this->params->get('hottour_mautic_daily_limit', 300)];
        if ($mailru) {
            $buckets[BitrixBridge::mailruPlanFile()] = BitrixBridge::skipSettings()['mailru_limit'] ?: (int) $this->params->get('hottour_mautic_mailru_limit', 150);
        }
        $now    = new \DateTimeImmutable('now', new \DateTimeZone(WarmupBudget::TZ));
        $window = array_map('intval', (array) $this->params->get('hottour_send_window', [9, 21])) + [9, 21];
        $wait   = MassPlan::take($buckets, [$window[0], $window[1]], $now)->getTimestamp() - $now->getTimestamp();
        if ($wait > 0) {
            $event->addStamp(new DelayStamp($wait * 1000));
        }
    }

    /** Журнал отклонённых при отправке: mautic/var/hottour-send-guard.log. */
    private static function note(string $email): void
    {
        @file_put_contents(dirname(__DIR__, 4).'/var/hottour-send-guard.log', date('Y-m-d H:i:s').' '.$email."\n", FILE_APPEND);
    }
}
