<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Command;

use Doctrine\DBAL\Connection;
use Mautic\CoreBundle\Command\ModeratedCommand;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\HottourBitrix24Bundle\Integration\SamoIntegration;
use MauticPlugin\HottourBitrix24Bundle\Service\BitrixBridge;
use MauticPlugin\HottourBitrix24Bundle\Service\SamoClient;
use MauticPlugin\HottourBitrix24Bundle\Service\SamoContactSyncer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * «Отказ от рекламы» между САМО (human.reclamadisclaim) и Mautic («Не беспокоить»).
 *
 *   hottour:samo:optout --push   — отписки Mautic → галка в карточке САМО (cron каждую ночь).
 *                                  Передаются запреты «отписался» (сам или жалоба «Это спам»)
 *                                  и ручные, кроме пришедших из САМО; отказы почты (адреса нет)
 *                                  — не отказ от рекламы, не передаются. Передано — дата в поле
 *                                  samo_optout_sent, повторно не шлётся.
 *   hottour:samo:optout --pull   — галки САМО → «Не беспокоить» в Mautic. Поля нет в списке
 *                                  human, поэтому читается каждая карточка recipient/<id>
 *                                  (≈16 тыс. × 0,3 с ≈ 1–1,5 ч) — cron раз в неделю.
 *   --dry-run — только посчитать; --limit=N — не больше N карточек.
 *
 * Снять галку в САМО Mautic не может и не пытается: повторная подписка — вручную в САМО.
 */
#[AsCommand(name: SamoOptoutCommand::NAME, description: 'САМО ↔ Mautic: отказ от рекламы')]
final class SamoOptoutCommand extends ModeratedCommand
{
    public const NAME = 'hottour:samo:optout';

    public function __construct(
        private IntegrationHelper $integrationHelper,
        private SamoContactSyncer $syncer,
        private DoNotContact $dnc,
        private Connection $db,
        private LoggerInterface $logger,
        CoreParametersHelper $params,
        PathsHelper $pathsHelper,
    ) {
        parent::__construct($pathsHelper, $params);
    }

    protected function configure(): void
    {
        $this
            ->addOption('push', null, InputOption::VALUE_NONE, 'Отписки Mautic → САМО')
            ->addOption('pull', null, InputOption::VALUE_NONE, 'Отказ от рекламы САМО → Mautic (обход всех карточек)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Только посчитать')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Не больше N карточек', '0');

        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $push = (bool) $input->getOption('push');
        $pull = (bool) $input->getOption('pull');

        if (!$push && !$pull) {
            $output->writeln('<error>Укажите --push и/или --pull.</error>');

            return self::FAILURE;
        }

        if (!$this->checkRunStatus($input, $output)) {
            $output->writeln('Обмен отказами с САМО уже идёт — пропускаю.');

            return self::SUCCESS;
        }

        try {
            /** @var SamoIntegration|false $integration */
            $integration = $this->integrationHelper->getIntegrationObject(SamoIntegration::NAME);

            if (!$integration instanceof SamoIntegration || !$integration->getIntegrationSettings()->getIsPublished()) {
                $output->writeln('Интеграция «САМО-турагент» выключена — нечего делать.');

                return self::SUCCESS;
            }

            $credentials = $integration->getCredentials();

            if (null === $credentials) {
                $output->writeln('<error>Не заданы адрес, логин или пароль: Настройки → Плагины → САМО-турагент.</error>');

                return self::FAILURE;
            }

            $dryRun = (bool) $input->getOption('dry-run');
            $limit  = max(0, (int) $input->getOption('limit'));
            $client = new SamoClient($credentials['url'], $credentials['username'], $credentials['password'], 100_000);
            $this->syncer->prepare($dryRun);
            $errors = 0;

            if (!$this->hasColumn('leads', 'samo_id')) {
                $output->writeln('Контактов из САМО в Mautic ещё нет (поле samo_id не создано) — сначала hottour:samo:sync.');

                return self::SUCCESS;
            }

            if ($push) {
                $errors += $this->push($client, $dryRun, $limit, $output);
            }

            if ($pull) {
                $errors += $this->pull($client, $dryRun, $limit, $output);
            }

            $client->logout();

            return 0 === $errors ? self::SUCCESS : self::FAILURE;
        } catch (\Throwable $e) {
            $this->logger->error('САМО optout: '.$e->getMessage());
            $output->writeln('<error>'.$e->getMessage().'</error>');

            return self::FAILURE;
        } finally {
            $this->completeRun();
        }
    }

    private function push(SamoClient $client, bool $dryRun, int $limit, OutputInterface $output): int
    {
        $leads   = $this->table('leads');
        $dncT    = $this->table('lead_donotcontact');
        $hasSent = $this->hasColumn('leads', 'samo_optout_sent');

        $sql = "SELECT DISTINCT l.id, l.samo_id FROM {$leads} l
                JOIN {$dncT} d ON d.lead_id = l.id AND d.channel = 'email' AND d.reason IN (:unsub, :manual)
                     AND (d.comments IS NULL OR d.comments NOT LIKE :samo)
                WHERE l.samo_id IS NOT NULL AND l.samo_id <> ''".($hasSent ? ' AND l.samo_optout_sent IS NULL' : '').'
                ORDER BY l.id'.($limit > 0 ? ' LIMIT '.$limit : '');

        $rows  = $this->db->fetchAllAssociative($sql, ['unsub' => DNC::UNSUBSCRIBED, 'manual' => DNC::MANUAL, 'samo' => 'САМО:%']);
        $stats = ['found' => count($rows), 'set' => 0, 'already' => 0, 'errors' => 0];

        foreach ($rows as $row) {
            if ($dryRun) {
                continue;
            }

            try {
                $changed = $client->setReclamaDisclaim((int) $row['samo_id'], true);
                ++$stats[$changed ? 'set' : 'already'];
                $this->db->executeStatement("UPDATE {$leads} SET samo_optout_sent = CURDATE() WHERE id = ?", [(int) $row['id']]);
            } catch (\Throwable $e) {
                ++$stats['errors'];
                $this->logger->error(sprintf('САМО optout push #%s (контакт %d): %s', $row['samo_id'], $row['id'], $e->getMessage()));
            }

            usleep(200_000);
        }

        $output->writeln(sprintf('Mautic → САМО%s: отписок к передаче %d, отмечено в САМО %d, уже было %d, ошибок %d',
            $dryRun ? ' (проба)' : '', $stats['found'], $stats['set'], $stats['already'], $stats['errors']));
        $this->logger->info('САМО optout push: '.json_encode($stats));

        return $stats['errors'];
    }

    private function pull(SamoClient $client, bool $dryRun, int $limit, OutputInterface $output): int
    {
        $leads = $this->table('leads');
        $dncT  = $this->table('lead_donotcontact');

        // только те, кому сейчас можно писать: у остальных запрет уже стоит
        $sql = "SELECT l.id, l.samo_id FROM {$leads} l
                WHERE l.samo_id IS NOT NULL AND l.samo_id <> ''
                  AND NOT EXISTS (SELECT 1 FROM {$dncT} d WHERE d.lead_id = l.id AND d.channel = 'email')
                ORDER BY l.id".($limit > 0 ? ' LIMIT '.$limit : '');

        $rows  = $this->db->fetchAllAssociative($sql);
        $stats = ['checked' => 0, 'optout' => 0, 'errors' => 0];

        foreach ($rows as $row) {
            try {
                $flag = SamoClient::reclamaDisclaim($client->card((int) $row['samo_id']));
                ++$stats['checked'];

                if (true === $flag) {
                    ++$stats['optout'];

                    if (!$dryRun) {
                        BitrixBridge::$inBridge = true;

                        try {
                            $this->dnc->addDncForContact((int) $row['id'], 'email', DNC::MANUAL, SamoContactSyncer::DNC_REASON);
                        } finally {
                            BitrixBridge::$inBridge = false;
                        }
                    }
                }
            } catch (\Throwable $e) {
                ++$stats['errors'];
                $this->logger->error(sprintf('САМО optout pull #%s: %s', $row['samo_id'], $e->getMessage()));

                if ($stats['errors'] > 50) {
                    throw new \RuntimeException('САМО optout pull: больше 50 ошибок, остановлено. Последняя: '.$e->getMessage(), 0, $e);
                }
            }

            usleep(100_000);
        }

        $output->writeln(sprintf('САМО → Mautic%s: проверено карточек %d из %d, отказ от рекламы %d, ошибок %d',
            $dryRun ? ' (проба)' : '', $stats['checked'], count($rows), $stats['optout'], $stats['errors']));
        $this->logger->info('САМО optout pull: '.json_encode($stats));

        return $stats['errors'];
    }

    private function table(string $name): string
    {
        return (defined('MAUTIC_TABLE_PREFIX') ? MAUTIC_TABLE_PREFIX : '').$name;
    }

    private function hasColumn(string $table, string $column): bool
    {
        return in_array($column, array_keys($this->db->createSchemaManager()->listTableColumns($this->table($table))), true);
    }
}
