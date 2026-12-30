<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\InputHelper;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Model\ListModel;
use Psr\Log\LoggerInterface;

/**
 * Записывает физлиц «САМО-турагент» (тип human) в контакты Mautic.
 *
 * Правила (ТЗ §6.0, правила данных САМО §6):
 *  - ключ — e-mail в нижнем регистре; без корректного e-mail запись пропускается;
 *  - сотрудники (pisuser) и адреса своих доменов (hottour_samo_skip_domains,
 *    по умолчанию @hottour.com) не загружаются;
 *  - пустые значения САМО не затирают заполненные поля Mautic;
 *  - «отказ от рекламы» в САМО (reclamadisclaim) ставит запрет «Не беспокоить»
 *    в Mautic; обратного не делается: отписавшийся в Mautic остаётся
 *    отписанным, даже если в САМО галку сняли;
 *    (в списке human поля нет — его переносит hottour:samo:optout --pull
 *    по карточкам recipient/<id>, а отписки Mautic → САМО — --push);
 *  - число туров и окончание последнего — по заявкам (reservation, команда
 *    sync); без права на заявки — «покупал тур» фильтром ppurchcountmin=1;
 *  - контакт, который был в САМО и пропал, не удаляется — только перестаёт
 *    обновляться (удаление — вручную).
 *
 * Имена полей ответа провайдера уточняются командой
 * hottour:samo:sync --check (печатает имена полей первой строки, без значений).
 */
final class SamoContactSyncer
{
    public const TAG_ALL    = 'САМО';
    public const TAG_BUYER  = 'САМО: покупал тур';
    public const DNC_REASON = 'САМО: отказ от рекламы';

    /** Метка строки «покупал тур» — ставит команда по проходу ppurchcountmin=1. */
    public const BUYER_FLAG = '_samo_buyer';
    public const COUNTRIES  = '_samo_countries';

    /** Короткие имена стран для поля samo_countries (по ним фильтруют сегменты). */
    private const COUNTRY_SHORT = [
        'Объединенные Арабские Эмираты' => 'ОАЭ',
        'Объединённые Арабские Эмираты' => 'ОАЭ',
        'Доминиканская Республика'      => 'Доминикана',
    ];

    /** Свои поля контакта Mautic (создаются при первом запуске). */
    public const FIELDS = [
        'samo_id'        => ['САМО: ID физлица', 'text'],
        'samo_manager'   => ['САМО: менеджер (ID)', 'text'],
        'samo_office'    => ['САМО: офис (ID)', 'text'],
        'samo_tours'     => ['САМО: число туров', 'number'],
        'samo_last_tour' => ['САМО: окончание последнего тура', 'date'],
        'samo_optout_sent' => ['САМО: отказ от рекламы передан', 'date'],
        'samo_countries' => ['САМО: страны поездок', 'text'],
    ];

    /** Сегменты (статические, пополняются синхронизацией). */
    public const SEGMENTS = [
        'all'    => ['alias' => 'samo-clients', 'name' => 'САМО — клиенты с e-mail'],
        'buyers' => ['alias' => 'samo-buyers', 'name' => 'САМО — покупали туры'],
    ];

    /** @var array<string, int> */
    private array $segmentIds = [];

    public function __construct(
        private LeadModel $leadModel,
        private FieldModel $fieldModel,
        private ListModel $listModel,
        private DoNotContact $dnc,
        private EntityManagerInterface $em,
        private CoreParametersHelper $params,
        private LoggerInterface $logger,
    ) {
    }

    public function prepare(bool $dryRun): void
    {
        if ($dryRun) {
            return;
        }

        foreach (self::FIELDS as $alias => [$label, $type]) {
            if ($this->fieldModel->getEntityByAlias($alias)) {
                continue;
            }

            $field = new LeadField();
            $field->setLabel($label);
            $field->setAlias($alias);
            $field->setType($type);
            $field->setObject('lead');
            $field->setGroup('core');
            $field->setIsPublished(true);
            $field->setIsListable(true);
            $field->setIsPubliclyUpdatable(false);
            $this->fieldModel->saveEntity($field);
            $this->logger->info("САМО: создано поле контакта {$alias}");
        }

        foreach (self::SEGMENTS as $key => $segment) {
            $list = $this->listModel->getRepository()->findOneBy(['alias' => $segment['alias']]);

            if (!$list instanceof LeadList) {
                $list = new LeadList();
                $list->setName($segment['name']);
                $list->setPublicName($segment['name']);
                $list->setAlias($segment['alias']);
                $list->setIsGlobal(false);
                $list->setIsPublished(true);
                $list->setFilters([]);
                $list->setDescription('Пополняется автоматически из «САМО-турагент» (hottour:samo:sync).');
                $this->listModel->saveEntity($list);
            }

            $this->segmentIds[$key] = (int) $list->getId();
        }
    }

    /**
     * Нормализует строку списка human. Возвращает null, если писать не нужно;
     * причина пропуска — в $skip ('no_email', 'staff', 'own_domain').
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>|null
     */
    public function fromHuman(array $row, ?string &$skip = null): ?array
    {
        $skip = null;
        $row  = array_change_key_case($row, CASE_LOWER);

        if ($this->truthy($row['isuser'] ?? $row['pisuser'] ?? null)) {
            $skip = 'staff';

            return null;
        }

        $email = $this->pickEmail($row['email'] ?? $row['mail'] ?? '');

        if (null === $email) {
            $skip = 'no_email';

            return null;
        }

        $domain = substr((string) strrchr($email, '@'), 1);

        if (in_array($domain, $this->skipDomains(), true)) {
            $skip = 'own_domain';

            return null;
        }

        [$first, $last] = $this->splitName($row);
        $tours          = $this->firstInt($row, ['buy_tourcount', 'tourcount', 'purchcount', 'reservationcount']);
        $lastTour       = $this->date($row['maxsubclaimdateend'] ?? $row['lasttourdate'] ?? null);

        return [
            'samo_id'  => (string) ($row['id'] ?? ''),
            'email'    => $email,
            'unsub'    => $this->truthy($row['reclamadisclaim'] ?? null),
            'buyer'    => (null !== $tours && $tours > 0) || true === ($row[self::BUYER_FLAG] ?? null),
            'fields'   => array_filter([
                'firstname'      => $first,
                'lastname'       => $last,
                'phone'          => $this->clean($row['phone'] ?? ''),
                'mobile'         => $this->clean($row['mobile'] ?? ''),
                'samo_id'        => (string) ($row['id'] ?? ''),
                'samo_manager'   => $this->clean($row['managerid'] ?? ''),
                'samo_office'    => $this->clean($row['firstofficeid'] ?? $row['officeid'] ?? ''),
                'samo_tours'     => null === $tours ? '' : (string) $tours,
                'samo_last_tour' => $lastTour,
                'samo_countries' => mb_substr($this->clean($row[self::COUNTRIES] ?? ''), 0, 191),
            ], static fn ($v) => '' !== (string) $v),
        ];
    }

    /**
     * @param array<string, mixed> $person результат fromHuman()
     *
     * @return 'created'|'updated'|'dry-new'|'dry-existing'
     */
    public function upsert(array $person, bool $dryRun): string
    {
        // Точное совпадение адреса (getContactsByEmail склеивал бы ivan+x@ и ivan@).
        $existing = $this->leadModel->getRepository()->getLeadsByFieldValue('email', $person['email']);
        $lead     = [] === $existing ? null : reset($existing);

        if ($dryRun) {
            return $lead ? 'dry-existing' : 'dry-new';
        }

        $isNew  = !$lead instanceof Lead;
        $lead   = $lead instanceof Lead ? $lead : new Lead();
        $fields = $person['fields'];

        if ($isNew) {
            $fields['email'] = $person['email'];
        }

        foreach ($fields as $alias => $value) {
            $fields[$alias] = mb_substr((string) $value, 0, 191);
        }

        $tags = [self::TAG_ALL];

        if ($person['buyer']) {
            $tags[] = self::TAG_BUYER;
        }

        $this->leadModel->setFieldValues($lead, $fields, false, false);
        $this->leadModel->modifyTags($lead, $tags, null, false);
        $this->leadModel->saveEntity($lead);

        $lists = [$this->segmentIds['all'] ?? null];

        if ($person['buyer']) {
            $lists[] = $this->segmentIds['buyers'] ?? null;
        }

        $lists = array_values(array_filter($lists));

        if ([] !== $lists) {
            $this->leadModel->addToLists($lead, $lists);
        }

        if ($person['unsub'] && DNC::IS_CONTACTABLE === $this->dnc->isContactable($lead, 'email')) {
            // Не пересылать эту отписку в Битрикс (мост hseipaa): источник — САМО.
            BitrixBridge::$inBridge = true;

            try {
                $this->dnc->addDncForContact($lead->getId(), 'email', DNC::MANUAL, self::DNC_REASON);
            } finally {
                BitrixBridge::$inBridge = false;
            }
        }

        $this->em->detach($lead);

        return $isNew ? 'created' : 'updated';
    }

    /**
     * После ошибки SQL Doctrine закрывает EntityManager — дальше писать нельзя.
     */
    public function isUsable(): bool
    {
        return $this->em->isOpen();
    }

    /**
     * @return array<int, string>
     */
    private function skipDomains(): array
    {
        $domains = $this->params->get('hottour_samo_skip_domains', ['hottour.com']);

        return array_map(static fn ($d) => mb_strtolower(trim((string) $d)), is_array($domains) ? $domains : []);
    }

    /**
     * В карточке САМО одно поле почты; на всякий случай берём первый
     * корректный адрес, если там несколько через запятую/точку с запятой.
     *
     * Адрес, который Mautic при сохранении изменит (вырежет «/»), пропускаем:
     * поиск по исходному адресу не нашёл бы контакт, и каждый запуск заводил бы копию.
     */
    private function pickEmail(mixed $value): ?string
    {
        foreach (preg_split('/[\s,;]+/', mb_strtolower((string) $value)) ?: [] as $email) {
            if ('' !== $email && false !== filter_var($email, FILTER_VALIDATE_EMAIL)
                && InputHelper::email($email) === $email) {
                return $email;
            }
        }

        return null;
    }

    /**
     * Отдельные поля имени, если провайдер их отдаёт; иначе общее «name»
     * в порядке САМО «Фамилия Имя Отчество».
     *
     * @param array<string, mixed> $row
     *
     * @return array{0: string, 1: string} [имя, фамилия]
     */
    private function splitName(array $row): array
    {
        $first = $this->clean($row['firstname'] ?? $row['name1'] ?? '');
        $last  = $this->clean($row['lastname'] ?? $row['surname'] ?? '');

        if ('' !== $first || '' !== $last) {
            return [$first, $last];
        }

        $parts = explode(' ', $this->clean($row['name'] ?? $row['fio'] ?? ''), 2);

        return [$parts[1] ?? '', $parts[0]];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, string>   $keys
     */
    private function firstInt(array $row, array $keys): ?int
    {
        foreach ($keys as $key) {
            if (isset($row[$key]) && is_numeric($row[$key])) {
                return (int) $row[$key];
            }
        }

        return null;
    }

    private function date(mixed $value): string
    {
        $value = trim((string) $value);

        if ('' === $value) {
            return '';
        }

        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return '';
        }

        // пустые даты САМО/Delphi (1899-12-30) не переносим
        return (int) $date->format('Y') < 1990 ? '' : $date->format('Y-m-d');
    }

    private function truthy(mixed $value): bool
    {
        return true === $value || 1 === $value || in_array(mb_strtolower(trim((string) $value)), ['1', 'true', 'да', 'yes'], true);
    }

    /**
     * Страны одной заявки САМО (reservation.countrylist, через запятую).
     * Гоа в САМО — «Индия»; отличаем по названию программы (Гоа/ГОА/Goa).
     *
     * @return list<string>
     */
    public static function countries(string $countryList, string $programName = ''): array
    {
        $out = [];

        foreach (preg_split('/\s*[,;]\s*/u', trim($countryList)) ?: [] as $name) {
            $name = trim($name);

            if ('' === $name || 'Cruise' === $name) {
                continue;
            }

            if ('Индия' === $name && preg_match('/гоа|goa/iu', $programName)) {
                $name = 'Гоа';
            }

            $out[] = self::COUNTRY_SHORT[$name] ?? $name;
        }

        return array_values(array_unique($out));
    }

    private function clean(mixed $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
    }
}
