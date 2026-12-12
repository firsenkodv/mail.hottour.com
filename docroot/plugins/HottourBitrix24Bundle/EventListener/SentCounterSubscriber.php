<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\EventListener;

use MauticPlugin\HottourBitrix24Bundle\Service\WarmupBudget;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mime\Email;

/**
 * Считает письма моста Битрикса, переданные почтовому серверу, — для суточного лимита (WarmupBudget).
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
        if ($event->getMessage()->getOriginalMessage() instanceof Email) {
            return; // свои письма Mautic (служебные) не считаем
        }

        $this->budget->increment();
    }
}
