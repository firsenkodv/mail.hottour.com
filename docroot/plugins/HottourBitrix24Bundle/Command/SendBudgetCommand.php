<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Command;

use MauticPlugin\HottourBitrix24Bundle\Service\WarmupBudget;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Сколько писем рассылки можно отправить в эту минуту (для cron.sh перед messenger:consume).
 *   bin/console hottour:send-budget          → число (0 — ждать)
 *   bin/console hottour:send-budget --info   → лимит, отправлено, окно, причина
 */
#[AsCommand(name: 'hottour:send-budget', description: 'Суточный лимит отправки (прогрев IP): сколько писем можно отправить сейчас')]
final class SendBudgetCommand extends Command
{
    public function __construct(private WarmupBudget $budget)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('info', null, InputOption::VALUE_NONE, 'Подробно');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $a = $this->budget->allowedNow();

        if ($input->getOption('info')) {
            $output->writeln(sprintf(
                'сейчас %s; лимит на сегодня: %s; отправлено: %d; окно: %s; можно в эту минуту: %d (%s)',
                $this->budget->now()->format('d.m.Y H:i'),
                null === $a['limit'] ? 'без ограничения' : $a['limit'],
                $a['sent'],
                $a['window'],
                $a['allowed'],
                $a['reason']
            ));

            return Command::SUCCESS;
        }

        $output->writeln((string) $a['allowed']);

        return Command::SUCCESS;
    }
}
