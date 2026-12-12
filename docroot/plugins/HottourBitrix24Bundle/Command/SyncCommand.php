<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Command;

use Mautic\CoreBundle\Command\ModeratedCommand;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\HottourBitrix24Bundle\Integration\Bitrix24Integration;
use MauticPlugin\HottourBitrix24Bundle\Service\Bitrix24Client;
use MauticPlugin\HottourBitrix24Bundle\Service\ContactSyncer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Загрузка контактов и лидов с e-mail из Битрикс24 в Mautic.
 *
 *   php bin/console hottour:bitrix24:sync            — изменения с прошлого запуска (cron, раз в 15 мин)
 *   php bin/console hottour:bitrix24:sync --full     — все записи заново
 *   php bin/console hottour:bitrix24:sync --check    — только проверить вебхук
 *   php bin/console hottour:bitrix24:sync --dry-run  — посчитать, ничего не записывая
 *   php bin/console hottour:bitrix24:sync --from-file=var/b24-sample.json — тест без Битрикса
 */
#[AsCommand(name: SyncCommand::NAME, description: 'Битрикс24 → Mautic: контакты и лиды с e-mail')]
final class SyncCommand extends ModeratedCommand
{
    public const NAME = 'hottour:bitrix24:sync';

    /** Запас по времени, чтобы не потерять правки, сделанные во время прошлого прогона. */
    private const OVERLAP = 'PT15M';

    public function __construct(
        private IntegrationHelper $integrationHelper,
        private ContactSyncer $syncer,
        private LoggerInterface $logger,
        PathsHelper $pathsHelper,
        CoreParametersHelper $coreParametersHelper,
    ) {
        parent::__construct($pathsHelper, $coreParametersHelper);
    }

    protected function configure(): void
    {
        $this
            ->addOption('full', null, InputOption::VALUE_NONE, 'Загрузить все записи, а не только изменённые')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Проверить вебхук и права, ничего не загружать')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Посчитать, ничего не записывая в Mautic')
            ->addOption('only', null, InputOption::VALUE_REQUIRED, 'contacts или leads')
            ->addOption('from-file', null, InputOption::VALUE_REQUIRED, 'JSON {"contacts":[...],"leads":[...]} вместо Битрикса (тест)');

        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->checkRunStatus($input, $output)) {
            $output->writeln('Синхронизация уже идёт — пропускаю.');

            return self::SUCCESS;
        }

        try {
            return $this->doSync($input, $output);
        } catch (\Throwable $e) {
            $this->logger->error('Bitrix24 sync: '.$e->getMessage());
            $output->writeln('<error>'.$e->getMessage().'</error>');

            return self::FAILURE;
        } finally {
            $this->completeRun();
        }
    }

    private function doSync(InputInterface $input, OutputInterface $output): int
    {
        $dryRun   = (bool) $input->getOption('dry-run');
        $fromFile = $input->getOption('from-file');
        $only     = $input->getOption('only');

        /** @var Bitrix24Integration|false $integration */
        $integration = $this->integrationHelper->getIntegrationObject(Bitrix24Integration::NAME);

        if (!$integration instanceof Bitrix24Integration) {
            $output->writeln('<error>Плагин «Битрикс24» не найден: Настройки → Плагины → «Установить/обновить плагины».</error>');

            return self::FAILURE;
        }

        $objects = $only ? [(string) $only] : $integration->getEnabledObjects();

        if ($fromFile) {
            $source = new FileSource((string) $fromFile);
        } else {
            if (!$integration->getIntegrationSettings()->getIsPublished()) {
                $output->writeln('Интеграция «Битрикс24» выключена в Mautic — нечего делать.');

                return self::SUCCESS;
            }

            $url = $integration->getWebhookUrl();

            if (null === $url) {
                $output->writeln('<error>Не указан адрес входящего вебхука: Настройки → Плагины → Битрикс24.</error>');

                return self::FAILURE;
            }

            $source = new Bitrix24Client($url);
        }

        if ($input->getOption('check')) {
            $fields = $source->call('crm.contact.fields')['result'] ?? [];
            $output->writeln(sprintf('Вебхук работает: crm.contact.fields — %d полей. Загружаются: %s.', count($fields), implode(', ', $objects)));

            return self::SUCCESS;
        }

        $statePath = $this->pathsHelper->getSystemPath('root').'/../var/bitrix24-sync-state.json';
        $state     = is_file($statePath) ? (json_decode((string) file_get_contents($statePath), true) ?: []) : [];
        $startedAt = new \DateTimeImmutable();

        $this->syncer->prepare($dryRun);

        foreach ($objects as $kind) {
            if (!in_array($kind, ['contacts', 'leads'], true)) {
                continue;
            }

            $since  = ($input->getOption('full') || $fromFile || empty($state[$kind])) ? null : new \DateTimeImmutable($state[$kind]);
            $stats  = $this->syncKind($source, $kind, $since, $dryRun, $output);

            $output->writeln(sprintf(
                '%s: получено %d, с e-mail %d, новых %d, обновлено %d, ошибок %d%s',
                'contacts' === $kind ? 'Контакты' : 'Лиды',
                $stats['fetched'], $stats['with_email'], $stats['created'], $stats['updated'], $stats['errors'],
                $since ? ' (изменения с '.$since->format('d.m.Y H:i').')' : ' (полная загрузка)'
            ));
            $this->logger->info('Bitrix24 sync '.$kind.': '.json_encode($stats));

            if (!$dryRun && !$fromFile && 0 === $stats['errors']) {
                $state[$kind] = $startedAt->sub(new \DateInterval(self::OVERLAP))->format(\DateTimeInterface::ATOM);
            }
        }

        if (!$dryRun && !$fromFile) {
            @mkdir(dirname($statePath), 0775, true);
            file_put_contents($statePath, json_encode($state, JSON_PRETTY_PRINT));
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, int>
     */
    private function syncKind(Bitrix24Client|FileSource $source, string $kind, ?\DateTimeImmutable $since, bool $dryRun, OutputInterface $output): array
    {
        $stats   = ['fetched' => 0, 'with_email' => 0, 'created' => 0, 'updated' => 0, 'errors' => 0];
        $sources = $source->statuses('SOURCE');
        $filter  = ['HAS_EMAIL' => 'Y'];

        if ($since) {
            $filter['>=DATE_MODIFY'] = $since->format(\DateTimeInterface::ATOM);
        }

        if ('contacts' === $kind) {
            $types  = $source->statuses('CONTACT_TYPE');
            $select = ['ID', 'NAME', 'SECOND_NAME', 'LAST_NAME', 'POST', 'EMAIL', 'PHONE', 'COMPANY_ID', 'TYPE_ID', 'SOURCE_ID', 'DATE_MODIFY'];
            $method = 'crm.contact.list';
        } else {
            $types  = $source->statuses('STATUS');
            $select = ['ID', 'TITLE', 'NAME', 'SECOND_NAME', 'LAST_NAME', 'POST', 'COMPANY_TITLE', 'EMAIL', 'PHONE', 'STATUS_ID', 'SOURCE_ID', 'DATE_MODIFY'];
            $method = 'crm.lead.list';
        }

        foreach ($source->pages($method, $filter, $select) as $rows) {
            $companies = 'contacts' === $kind ? $source->companyTitles(array_map(static fn ($r) => (int) ($r['COMPANY_ID'] ?? 0), $rows)) : [];

            foreach ($rows as $row) {
                ++$stats['fetched'];
                $person = 'contacts' === $kind
                    ? $this->syncer->fromContact($row, $types, $sources, $companies)
                    : $this->syncer->fromLead($row, $types, $sources);

                if (null === $person) {
                    continue;
                }

                ++$stats['with_email'];

                try {
                    $result = $this->syncer->upsert($person, $dryRun);
                    ++$stats[in_array($result, ['created', 'dry-new'], true) ? 'created' : 'updated'];
                } catch (\Throwable $e) {
                    ++$stats['errors'];
                    $this->logger->error(sprintf('Bitrix24 sync %s #%s: %s', $kind, $row['ID'] ?? '?', $e->getMessage()));

                    if (!$this->syncer->isUsable()) {
                        // Состояние не сохранится (ошибки > 0) — следующий запуск начнёт заново.
                        throw new \RuntimeException(sprintf('Остановлено на %s #%s: %s', $kind, $row['ID'] ?? '?', $e->getMessage()), 0, $e);
                    }
                }
            }

            if ($output->isVerbose()) {
                $output->writeln(sprintf('  … %s: %d', $kind, $stats['fetched']));
            }
        }

        return $stats;
    }
}
