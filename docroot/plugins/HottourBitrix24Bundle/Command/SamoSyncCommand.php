<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Command;

use Mautic\CoreBundle\Command\ModeratedCommand;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use MauticPlugin\HottourBitrix24Bundle\Integration\SamoIntegration;
use MauticPlugin\HottourBitrix24Bundle\Service\SamoClient;
use MauticPlugin\HottourBitrix24Bundle\Service\SamoContactSyncer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Загрузка физлиц с e-mail из «САМО-турагент» (API провайдера v1) в Mautic.
 *
 * API не умеет «изменённые после даты», поэтому каждый запуск — полная
 * постраничная сверка (≈17 тыс. строк, пачки по 500 с паузой 1 с).
 *
 *   php bin/console hottour:samo:sync             — полная сверка (cron, ночью)
 *   php bin/console hottour:samo:sync --check     — вход, имена полей ответа, проверка фильтра pmail
 *   php bin/console hottour:samo:sync --dry-run   — посчитать, ничего не записывая
 *   php bin/console hottour:samo:sync --limit=50  — только первые N строк (проба)
 *   php bin/console hottour:samo:sync --from-file=var/samo-sample.json — тест без САМО
 */
#[AsCommand(name: SamoSyncCommand::NAME, description: 'САМО-турагент → Mautic: физлица с e-mail')]
final class SamoSyncCommand extends ModeratedCommand
{
    public const NAME = 'hottour:samo:sync';

    public function __construct(
        private IntegrationHelper $integrationHelper,
        private SamoContactSyncer $syncer,
        private LoggerInterface $logger,
        private CoreParametersHelper $params,
        PathsHelper $pathsHelper,
    ) {
        parent::__construct($pathsHelper, $params);
    }

    protected function configure(): void
    {
        $this
            ->addOption('check', null, InputOption::VALUE_NONE, 'Проверить вход и формат ответа, ничего не загружать')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Посчитать, ничего не записывая в Mautic')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Не больше N строк из САМО', '0')
            ->addOption('from-file', null, InputOption::VALUE_REQUIRED, 'JSON {"packet":[...]} вместо САМО (тест)');

        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->checkRunStatus($input, $output)) {
            $output->writeln('Синхронизация САМО уже идёт — пропускаю.');

            return self::SUCCESS;
        }

        try {
            return $this->doSync($input, $output);
        } catch (\Throwable $e) {
            $this->logger->error('САМО sync: '.$e->getMessage());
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
        $limit    = max(0, (int) $input->getOption('limit'));

        /** @var SamoIntegration|false $integration */
        $integration = $this->integrationHelper->getIntegrationObject(SamoIntegration::NAME);

        if (!$integration instanceof SamoIntegration) {
            $output->writeln('<error>Плагин «САМО-турагент» не найден: Настройки → Плагины → «Установить/обновить плагины».</error>');

            return self::FAILURE;
        }

        $filters = $this->filters($integration->getAudience());

        if ($fromFile) {
            $data  = json_decode((string) file_get_contents((string) $fromFile), true, 512, JSON_THROW_ON_ERROR);
            $pages = (static function () use ($data, $limit): \Generator {
                $rows = SamoClient::rows($data);
                yield $limit > 0 ? array_slice($rows, 0, $limit) : $rows;
            })();
        } else {
            if (!$integration->getIntegrationSettings()->getIsPublished()) {
                $output->writeln('Интеграция «САМО-турагент» выключена в Mautic — нечего делать.');

                return self::SUCCESS;
            }

            $credentials = $integration->getCredentials();

            if (null === $credentials) {
                $output->writeln('<error>Не заданы адрес, логин или пароль: Настройки → Плагины → САМО-турагент.</error>');

                return self::FAILURE;
            }

            $client = new SamoClient($credentials['url'], $credentials['username'], $credentials['password']);

            if ($input->getOption('check')) {
                return $this->check($client, $filters, $output);
            }

            // В строке списка human нет числа туров. Считаем их по заявкам
            // (reservation, ≈3 тыс. строк; право «Заявки: чтение» у роли с 13.12.2026):
            // заказчик заявки = recipientid. Без права на заявки — запасной путь:
            // покупатели фильтром ppurchcountmin=1 (без числа и дат).
            $tours = $this->tours($client, $output);

            if (null !== $tours) {
                $buyers = [];
            } elseif ('buyers' === $integration->getAudience()) {
                $buyers = true;
            } else {
                $buyers = [];

                foreach ($client->pages('human', $filters + ['ppurchcountmin' => 1]) as $rows) {
                    foreach ($rows as $row) {
                        $buyers[(string) ($row['id'] ?? '')] = true;
                    }
                }

                unset($buyers['']);

                if ($output->isVerbose()) {
                    $output->writeln(sprintf('  … покупателей в САМО: %d', count($buyers)));
                }
            }

            $pages = $client->pages('human', $filters, $limit);
        }

        $buyers ??= [];
        $tours  ??= null;

        $stats = ['fetched' => 0, 'with_email' => 0, 'created' => 0, 'updated' => 0, 'unsub' => 0, 'buyers' => 0,
            'skip_no_email' => 0, 'skip_staff' => 0, 'skip_own_domain' => 0, 'duplicates' => 0, 'errors' => 0];
        $seen  = [];

        $this->syncer->prepare($dryRun);

        foreach ($pages as $rows) {
            foreach ($rows as $row) {
                ++$stats['fetched'];

                $rowId = (string) ($row['id'] ?? '');

                if (null !== $tours) {
                    $row['buy_tourcount']      = $tours[$rowId]['count'] ?? 0;
                    $row['maxsubclaimdateend'] = $tours[$rowId]['last'] ?? '';
                    $row[SamoContactSyncer::COUNTRIES] = implode(', ', array_keys($tours[$rowId]['countries'] ?? []));
                }

                if (true === $buyers || isset($buyers[$rowId])) {
                    $row[SamoContactSyncer::BUYER_FLAG] = true;
                }

                $person = $this->syncer->fromHuman($row, $skip);

                if (null === $person) {
                    ++$stats['skip_'.$skip];

                    continue;
                }

                // одна почта у нескольких карточек САМО — пишем первую, остальные считаем
                if (isset($seen[$person['email']])) {
                    ++$stats['duplicates'];

                    continue;
                }

                $seen[$person['email']] = true;
                ++$stats['with_email'];
                $stats['unsub']  += $person['unsub'] ? 1 : 0;
                $stats['buyers'] += $person['buyer'] ? 1 : 0;

                try {
                    $result = $this->syncer->upsert($person, $dryRun);
                    ++$stats[in_array($result, ['created', 'dry-new'], true) ? 'created' : 'updated'];
                } catch (\Throwable $e) {
                    ++$stats['errors'];
                    $this->logger->error(sprintf('САМО sync #%s: %s', $person['samo_id'], $e->getMessage()));

                    if (!$this->syncer->isUsable()) {
                        throw new \RuntimeException(sprintf('Остановлено на физлице САМО #%s: %s', $person['samo_id'], $e->getMessage()), 0, $e);
                    }
                }
            }

            if ($output->isVerbose()) {
                $output->writeln(sprintf('  … получено %d', $stats['fetched']));
            }
        }

        $output->writeln(sprintf(
            'САМО%s: получено %d, с e-mail %d (новых %d, обновлено %d), отказ от рекламы %d, покупали %d; пропущено: без e-mail %d, сотрудники %d, свой домен %d, повтор почты %d; ошибок %d',
            $dryRun ? ' (проба, без записи)' : '',
            $stats['fetched'], $stats['with_email'], $stats['created'], $stats['updated'], $stats['unsub'], $stats['buyers'],
            $stats['skip_no_email'], $stats['skip_staff'], $stats['skip_own_domain'], $stats['duplicates'], $stats['errors']
        ));
        $this->logger->info('САМО sync: '.json_encode($stats));

        return 0 === $stats['errors'] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Туры по заказчикам из списка заявок: recipientid → число заявок (без
     * корзины и отменённых) и дата окончания последнего тура. null — заявки
     * роли недоступны (тогда запасной путь через ppurchcountmin).
     *
     * @return array<string, array{count: int, last: string}>|null
     */
    private function tours(SamoClient $client, OutputInterface $output): ?array
    {
        $tours = [];

        try {
            foreach ($client->pages('reservation') as $rows) {
                foreach ($rows as $r) {
                    $id = (string) ($r['recipientid'] ?? '');

                    if ('' === $id || !empty($r['trash']) || !empty($r['canceldate'])) {
                        continue;
                    }

                    $end = substr((string) ($r['dateend'] ?? ''), 0, 10);
                    $tours[$id]['count'] = ($tours[$id]['count'] ?? 0) + 1;
                    $tours[$id]['last']  = max($tours[$id]['last'] ?? '', $end);

                    foreach (SamoContactSyncer::countries((string) ($r['countrylist'] ?? ''), (string) ($r['programname'] ?? '')) as $country) {
                        $tours[$id]['countries'][$country] = true;
                    }
                }
            }
        } catch (\RuntimeException $e) {
            $this->logger->warning('САМО sync: заявки недоступны, покупатели по ppurchcountmin: '.$e->getMessage());

            return null;
        }

        if ($output->isVerbose()) {
            $output->writeln(sprintf('  … заказчиков с турами по заявкам: %d', count($tours)));
        }

        return $tours;
    }

    /**
     * Фильтры списка human (sta:api_info). pmail отбирает по подстроке;
     * отключается параметром hottour_samo_mail_filter=false, если провайдер
     * его не понимает (--check покажет).
     *
     * @return array<string, scalar>
     */
    private function filters(string $audience): array
    {
        $filters = [];

        if ($this->params->get('hottour_samo_mail_filter', true)) {
            $filters['pmail'] = '@';
        }

        if ('buyers' === $audience) {
            $filters['ppurchcountmin'] = 1;
        }

        return $filters;
    }

    /**
     * Печатает только служебное: версию, имена полей и количества — без личных данных.
     *
     * @param array<string, scalar> $filters
     */
    private function check(SamoClient $client, array $filters, OutputInterface $output): int
    {
        $info = $client->login();
        $output->writeln(sprintf('Вход в САМО выполнен: пользователь %s, офис %s, версия %s.',
            (string) ($info['name'] ?? $info['packet']['name'] ?? '?'),
            (string) ($info['officeid'] ?? $info['packet']['officeid'] ?? '?'),
            (string) ($info['version'] ?? $info['packet']['version'] ?? '?')));

        $plain = SamoClient::rows($client->get('human', ['ptakerecords' => 20, 'pskiprecords' => 0]));
        $output->writeln(sprintf('Список human без фильтров: %d строк из 20 запрошенных.', count($plain)));

        if ([] !== $plain) {
            $output->writeln('Поля строки: '.implode(', ', array_keys($plain[0])));
        }

        $filtered = SamoClient::rows($client->get('human', $filters + ['ptakerecords' => 20, 'pskiprecords' => 0]));
        $withMail = count(array_filter($filtered, fn ($r) => null !== $this->syncer->fromHuman($r)));
        $output->writeln(sprintf('С фильтрами %s: %d строк, из них годных к загрузке %d.',
            json_encode($filters, JSON_UNESCAPED_UNICODE), count($filtered), $withMail));

        $buyers = SamoClient::rows($client->get('human', $filters + ['ppurchcountmin' => 1, 'ptakerecords' => 20, 'pskiprecords' => 0]));
        $output->writeln(sprintf('Фильтр «покупал тур» (ppurchcountmin=1): %d строк из 20 запрошенных.', count($buyers)));

        try {
            $res = SamoClient::rows($client->get('reservation', ['ptakerecords' => 5, 'pskiprecords' => 0]));
            $output->writeln(sprintf('Заявки (reservation): доступны, %d строк из 5; поля заказчика и дат: %s.', count($res),
                [] === $res ? '—' : (isset($res[0]['recipientid'], $res[0]['dateend']) ? 'есть' : 'НЕТ')));
        } catch (\RuntimeException $e) {
            $output->writeln('<comment>Заявки недоступны роли: '.$e->getMessage().'</comment>');
        }

        if ([] !== $plain) {
            try {
                $flag = SamoClient::reclamaDisclaim($client->card((int) $plain[0]['id']));
                $output->writeln('Карточка recipient/<id>: доступна, поле «отказ от рекламы» '.(null === $flag ? 'пустое' : 'есть').'.');
            } catch (\RuntimeException $e) {
                $output->writeln('<comment>Карточка recipient/<id> недоступна: '.$e->getMessage().'</comment>');
            }
        }

        if ([] === $filtered && [] !== $plain) {
            $output->writeln('<comment>Фильтр ничего не вернул — поставьте hottour_samo_mail_filter=false в config/local.php.</comment>');
        }

        $client->logout();

        return self::SUCCESS;
    }
}
