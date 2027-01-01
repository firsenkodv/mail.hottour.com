<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Command;

use MauticPlugin\HottourBitrix24Bundle\Service\BitrixBridge;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Сверка стоп-листов: всё, что в стоп-листе Маркетинга Битрикса (в т.ч. добавлено туда вручную),
 * получает запрет email в Mautic. Обратно в Битрикс ничего не шлёт и запретов не снимает
 * (снимать — полем «Email-рассылки» = «Получает» в карточке).
 *   bin/console hottour:sync-stoplist            — выполнить
 *   bin/console hottour:sync-stoplist --dry-run  — только посчитать
 * Запуск — из /usr/local/bin/hottour-bounces.py раз в 30 минут (от hottour.com через cron.sh).
 */
#[AsCommand(name: 'hottour:sync-stoplist', description: 'Стоп-лист Маркетинга Битрикс24 → запреты email в Mautic')]
final class SyncStoplistCommand extends Command
{
    private string $varDir;

    public function __construct(private BitrixBridge $bridge, KernelInterface $kernel)
    {
        parent::__construct();
        $this->varDir = $kernel->getProjectDir().'/var';
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Только посчитать');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->bridge->hasBitrix()) {
            return Command::SUCCESS; // Битрикса нет (база из САМО) — сверять не с чем
        }
        $emails = $this->bridge->fetchBitrixBlacklist();
        if (null === $emails) {
            $output->writeln('Битрикс не отдал стоп-лист');

            return Command::FAILURE;
        }

        // адреса, которые Mautic сохраняет в изменённом виде (например, «o/name@…» → «oname@…»):
        // после запрета их не найти по исходному адресу — запоминаем, чтобы не плодить контакты каждые 30 минут
        $skipFile = $this->varDir.'/hottour-stoplist-skip.json';
        $skip     = is_file($skipFile) ? (array) json_decode((string) file_get_contents($skipFile), true) : [];

        $dry   = (bool) $input->getOption('dry-run');
        $added = [];
        foreach ($emails as $email) {
            if (false === filter_var($email, FILTER_VALIDATE_EMAIL) || in_array($email, $skip, true) || $this->bridge->isBlocked($email)) {
                continue;
            }
            $added[] = $email;
            if (!$dry) {
                $this->bridge->block($email, 'unsub', 'Стоп-лист Маркетинга Битрикс24 (сверка)', false);
                if (!$this->bridge->isBlocked($email)) {
                    $skip[] = $email;
                    file_put_contents($skipFile, json_encode(array_values(array_unique($skip)), JSON_UNESCAPED_UNICODE));
                }
            }
        }

        $output->writeln(sprintf('стоп-лист Битрикса: %d; %s запретов в Mautic: %d; пропуск (адрес в Mautic изменён): %d',
            count($emails), $dry ? 'нужно добавить' : 'добавлено', count($added), count($skip)));

        return Command::SUCCESS;
    }
}
