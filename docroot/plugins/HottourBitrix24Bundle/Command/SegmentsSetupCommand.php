<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Command;

use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Model\ListModel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Сегменты рассылок HOT TOUR. Создаёт недостающие (по алиасу); существующие
 * не трогает — их можно править в Mautic. --update перезаписывает название и фильтры.
 * Наполняет сегменты cron «mautic:segments:update».
 *
 * Страны берутся из поля samo_countries (hottour:samo:sync, по заявкам САМО, только
 * заказчик заявки): «Турция, ОАЭ, Гоа». Гоа в САМО записан как «Индия» — отличается
 * по названию программы.
 */
#[AsCommand(name: SegmentsSetupCommand::NAME, description: 'Сегменты рассылок HOT TOUR: клиенты, страны, все, открывают, переходят')]
final class SegmentsSetupCommand extends Command
{
    public const NAME = 'hottour:segments:setup';

    /** Ключ алиаса => страна, как она записана в поле samo_countries. */
    public const COUNTRIES = [
        'turkey'   => 'Турция',
        'maldives' => 'Мальдивы',
        'vietnam'  => 'Вьетнам',
        'goa'      => 'Гоа',
        'thailand' => 'Таиланд',
        'uae'      => 'ОАЭ',
    ];

    public function __construct(private ListModel $listModel)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('update', null, InputOption::VALUE_NONE, 'Перезаписать название и фильтры у существующих')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Только показать');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $update = (bool) $input->getOption('update');
        $dryRun = (bool) $input->getOption('dry-run');
        $repo   = $this->listModel->getRepository();
        $done   = ['создан' => 0, 'обновлён' => 0, 'есть' => 0];

        foreach ($this->definitions() as $alias => [$name, $description, $filters]) {
            $list = $repo->findOneBy(['alias' => $alias]);

            if ($list instanceof LeadList && !$update) {
                ++$done['есть'];
                $output->writeln("  есть: {$name} ({$alias})");

                continue;
            }

            $state = $list instanceof LeadList ? 'обновлён' : 'создан';
            $list ??= new LeadList();
            $list->setName($name);
            $list->setPublicName($name);
            $list->setAlias($alias);
            $list->setDescription($description);
            $list->setIsPublished(true);
            $list->setIsGlobal(true);
            $list->setFilters($filters);

            if (!$dryRun) {
                $this->listModel->saveEntity($list);
            }

            ++$done[$state];
            $output->writeln(sprintf('  %s%s: %s (%s)', $dryRun ? '(проба) ' : '', $state, $name, $alias));
        }

        $output->writeln(sprintf('Сегменты: создано %d, обновлено %d, уже были %d. Наполнит cron mautic:segments:update.', $done['создан'], $done['обновлён'], $done['есть']));

        return self::SUCCESS;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: list<array<string, mixed>>}>
     */
    private function definitions(): array
    {
        $defs = [
            'hottour-clients' => [
                'Клиенты (покупали туры)',
                'Заказчики заявок САМО (не в корзине, не отменены). Поле «САМО: число туров» > 0.',
                [$this->filter('samo_tours', 'number', 'gt', '0')],
            ],
        ];

        foreach (self::COUNTRIES as $key => $title) {
            $defs['hottour-country-'.$key] = [
                'Ездили: '.$title,
                "Заказчики заявок САМО в страну «{$title}» (поле «САМО: страны поездок»).",
                [$this->filter('samo_countries', 'text', 'contains', $title)],
            ];
        }

        return $defs + [
            'hottour-all' => [
                'Все',
                'Все контакты с e-mail. «Не беспокоить» Mautic при отправке пропускает сам.',
                [$this->filter('email', 'email', '!empty', null)],
            ],
            'hottour-openers' => [
                'Открывают',
                'Открывали хотя бы одно письмо рассылки.',
                [$this->filter('lead_email_read_count', 'number', 'gt', '0')],
            ],
            'hottour-clickers' => [
                'Переходят',
                'Переходили по ссылке хотя бы в одном письме.',
                [$this->filter('email_id', 'boolean', '=', '1')],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function filter(string $field, string $type, string $operator, ?string $value): array
    {
        return [
            'glue'       => 'and',
            'field'      => $field,
            'object'     => 'lead',
            'type'       => $type,
            'operator'   => $operator,
            'properties' => ['filter' => $value],
        ];
    }
}
