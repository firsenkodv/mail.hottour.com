<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\EventListener;

use MauticPlugin\HottourBitrix24Bundle\Service\WarmupBudget;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\SentMessageEvent;

/**
 * Считает письма рассылок, переданные почтовому серверу, — для суточного лимита (WarmupBudget):
 * письма моста Битрикса и рассылки/кампании Mautic (WarmupBudget::isBulk).
 */
final class SentCounterSubscriber implements EventSubscriberInterface
{
    public function __construct(private WarmupBudget $budget)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [SentMessageEvent::class => ['onSent', 0]];
    }

    public function onSent(SentMessageEvent $event): void
    {
        if (!WarmupBudget::isBulk($event->getMessage()->getOriginalMessage())) {
            return; // служебные письма Mautic не считаем
        }

        $this->budget->increment();
    }
}
