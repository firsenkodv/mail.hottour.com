<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\EventListener;

use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Event\ChannelSubscriptionChange;
use Mautic\LeadBundle\LeadEvents;
use Mautic\LeadBundle\Model\DoNotContact;
use MauticPlugin\HottourBitrix24Bundle\Service\BitrixBridge;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Запреты, поставленные самим Mautic (разбор ящика IMAP mautic:email:fetch, ручная правка контакта),
 * передаются в Битрикс24: стоп-лист + поле «Email-рассылки».
 *
 * Mautic при разборе ящика ставит запрет на ЛЮБОЙ отказ, в том числе временный (ящик полон,
 * автоответ «в отпуске», задержка). Такие запреты снимаются сразу — иначе живые адреса выпадут
 * из рассылок. В Битрикс уходят только «адреса нет»: unknown, dns_unknown, inactive.
 * Запреты, пришедшие через мост (Битрикс, журнал Postfix), здесь не обрабатываются — без петли.
 */
final class DncSubscriber implements EventSubscriberInterface
{
    private const HARD = ['unknown', 'dns_unknown', 'inactive'];

    public function __construct(
        private BitrixBridge $bridge,
        private DoNotContact $dnc,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [LeadEvents::CHANNEL_SUBSCRIPTION_CHANGED => ['onChange', 0]];
    }

    public function onChange(ChannelSubscriptionChange $event): void
    {
        if (BitrixBridge::$inBridge || 'email' !== $event->getChannel() || DNC::IS_CONTACTABLE !== $event->getOldStatus()) {
            return;
        }

        $lead  = $event->getLead();
        $email = mb_strtolower(trim((string) $lead->getEmail()));
        if ('' === $email) {
            return;
        }

        if (DNC::UNSUBSCRIBED === $event->getNewStatus()) {
            $this->bridge->notifyBitrix('unsub', $email, 'Отписка в Mautic');
            $this->logger->info("Bitrix24 bridge: Mautic unsub → Битрикс {$email}");

            return;
        }

        if (DNC::BOUNCED !== $event->getNewStatus()) {
            return;
        }

        $comment = '';
        foreach ($lead->getDoNotContact() as $entry) {
            if ('email' === $entry->getChannel()) {
                $comment = (string) $entry->getComments();
            }
        }

        if ($this->isHard($comment)) {
            $this->bridge->notifyBitrix('bounce', $email, 'Mautic (ящик IMAP): '.$comment);
            $this->logger->info("Bitrix24 bridge: Mautic bounce → Битрикс {$email} ({$comment})");

            return;
        }

        // временный отказ / автоответ — адрес живой, запрет снимаем
        BitrixBridge::$inBridge = true;
        try {
            $this->dnc->removeDncForContact($lead->getId(), 'email');
        } finally {
            BitrixBridge::$inBridge = false;
        }
        $this->logger->info("Bitrix24 bridge: временный отказ из ящика, запрет снят {$email} ({$comment})");
    }

    private function isHard(string $comment): bool
    {
        foreach (self::HARD as $category) {
            $key = 'mautic.email.bounce.reason.'.$category;
            foreach ([null, 'en_US', 'ru'] as $locale) {
                $text = $this->translator->trans($key, [], null, $locale);
                if ($text !== $key && '' !== $text && str_contains($comment, $text)) {
                    return true;
                }
            }
        }

        return false;
    }
}
