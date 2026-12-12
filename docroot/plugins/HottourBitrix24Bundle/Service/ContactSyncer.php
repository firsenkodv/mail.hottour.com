<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Model\ListModel;
use Psr\Log\LoggerInterface;

/**
 * Записывает людей из Битрикс24 в контакты Mautic.
 *
 * Правила:
 *  - ключ — e-mail (в нижнем регистре); без e-mail запись пропускается;
 *  - данные контакта CRM главнее данных лида: если у человека уже есть
 *    b24_contact_id, лид добавляет только свой номер, теги и сегмент;
 *  - пустые значения из Битрикса не затирают заполненные поля Mautic;
 *  - отписку (Do Not Contact) синхронизация не трогает — отписавшийся
 *    в Mautic остаётся отписанным, сколько бы раз его ни загружали.
 */
final class ContactSyncer
{
    public const TAG_ALL     = 'Битрикс24';
    public const TAG_CONTACT = 'Б24: контакт';
    public const TAG_LEAD    = 'Б24: лид';

    /** Свои поля контакта Mautic (создаются при первом запуске). */
    public const FIELDS = [
        'b24_contact_id' => 'Битрикс24: ID контакта',
        'b24_lead_id'    => 'Битрикс24: ID лида',
        'b24_type'       => 'Битрикс24: тип / стадия',
        'b24_source'     => 'Битрикс24: источник',
    ];

    /** Сегменты (статические, пополняются синхронизацией). */
    public const SEGMENTS = [
        'contacts' => ['alias' => 'b24-contacts', 'name' => 'Битрикс24 — контакты CRM'],
        'leads'    => ['alias' => 'b24-leads', 'name' => 'Битрикс24 — лиды CRM'],
    ];

    /** @var array<string, int> */
    private array $segmentIds = [];

    public function __construct(
        private LeadModel $leadModel,
        private FieldModel $fieldModel,
        private ListModel $listModel,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    public function prepare(bool $dryRun): void
    {
        if ($dryRun) {
            return;
        }

        foreach (self::FIELDS as $alias => $label) {
            if ($this->fieldModel->getEntityByAlias($alias)) {
                continue;
            }

            $field = new LeadField();
            $field->setLabel($label);
            $field->setAlias($alias);
            $field->setType('text');
            $field->setObject('lead');
            $field->setGroup('core');
            $field->setIsPublished(true);
            $field->setIsListable(true);
            $field->setIsPubliclyUpdatable(false);
            $this->fieldModel->saveEntity($field);
            $this->logger->info("Bitrix24: создано поле контакта {$alias}");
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
                $list->setDescription('Пополняется автоматически из CRM_HOST_TODO (hottour:bitrix24:sync).');
                $this->listModel->saveEntity($list);
            }

            $this->segmentIds[$key] = (int) $list->getId();
        }
    }

    /**
     * Нормализует запись контакта CRM (crm.contact.list).
     *
     * @param array<string, mixed>  $row
     * @param array<string, string> $types     CONTACT_TYPE
     * @param array<string, string> $sources   SOURCE
     * @param array<int, string>    $companies ID компании => название
     *
     * @return array<string, mixed>|null
     */
    public function fromContact(array $row, array $types, array $sources, array $companies): ?array
    {
        $email = $this->pickEmail($row['EMAIL'] ?? []);

        if (null === $email) {
            return null;
        }

        [$phone, $mobile] = $this->pickPhones($row['PHONE'] ?? []);
        $type   = $types[(string) ($row['TYPE_ID'] ?? '')] ?? '';
        $source = $sources[(string) ($row['SOURCE_ID'] ?? '')] ?? '';

        return [
            'kind'   => 'contacts',
            'email'  => $email,
            'fields' => array_filter([
                'firstname'      => $this->clean($row['NAME'] ?? ''),
                'lastname'       => $this->clean($row['LAST_NAME'] ?? ''),
                'position'       => $this->clean($row['POST'] ?? ''),
                'company'        => $companies[(int) ($row['COMPANY_ID'] ?? 0)] ?? '',
                'phone'          => $phone,
                'mobile'         => $mobile,
                'b24_contact_id' => (string) $row['ID'],
                'b24_type'       => $type,
                'b24_source'     => $source,
            ], static fn ($v) => '' !== (string) $v),
            'tags' => array_values(array_filter([
                self::TAG_ALL,
                self::TAG_CONTACT,
                '' !== $type ? 'Б24 тип: '.$type : null,
                '' !== $source ? 'Б24 источник: '.$source : null,
            ])),
        ];
    }

    /**
     * Нормализует лид (crm.lead.list).
     *
     * @param array<string, mixed>  $row
     * @param array<string, string> $stages  STATUS
     * @param array<string, string> $sources SOURCE
     *
     * @return array<string, mixed>|null
     */
    public function fromLead(array $row, array $stages, array $sources): ?array
    {
        $email = $this->pickEmail($row['EMAIL'] ?? []);

        if (null === $email) {
            return null;
        }

        [$phone, $mobile] = $this->pickPhones($row['PHONE'] ?? []);
        $stage  = $stages[(string) ($row['STATUS_ID'] ?? '')] ?? '';
        $source = $sources[(string) ($row['SOURCE_ID'] ?? '')] ?? '';

        return [
            'kind'   => 'leads',
            'email'  => $email,
            'fields' => array_filter([
                'firstname'   => $this->clean($row['NAME'] ?? ''),
                'lastname'    => $this->clean($row['LAST_NAME'] ?? ''),
                'position'    => $this->clean($row['POST'] ?? ''),
                'company'     => $this->clean($row['COMPANY_TITLE'] ?? ''),
                'phone'       => $phone,
                'mobile'      => $mobile,
                'b24_lead_id' => (string) $row['ID'],
                'b24_type'    => $stage,
                'b24_source'  => $source,
            ], static fn ($v) => '' !== (string) $v),
            'tags' => array_values(array_filter([
                self::TAG_ALL,
                self::TAG_LEAD,
                '' !== $stage ? 'Б24 стадия лида: '.$stage : null,
                '' !== $source ? 'Б24 источник: '.$source : null,
            ])),
        ];
    }

    /**
     * @param array<string, mixed> $person результат fromContact()/fromLead()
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
        } elseif ('leads' === $person['kind'] && '' !== (string) $lead->getFieldValue('b24_contact_id')) {
            // Человек уже есть как контакт CRM — его данные не переписываем данными лида.
            $fields = array_intersect_key($fields, ['b24_lead_id' => true]);
        }

        // Поля Mautic — varchar(191); название компании ещё пишется в журнал
        // lead_companies_change_log.action_name (191) с префиксом, поэтому короче.
        foreach ($fields as $alias => $value) {
            $fields[$alias] = mb_substr((string) $value, 0, 'company' === $alias ? 150 : 191);
        }

        $this->leadModel->setFieldValues($lead, $fields, false, false);
        $this->leadModel->modifyTags($lead, $person['tags'], null, false);
        $this->leadModel->saveEntity($lead);

        if (isset($this->segmentIds[$person['kind']])) {
            $this->leadModel->addToLists($lead, [$this->segmentIds[$person['kind']]]);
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
     * @param mixed $values [{VALUE, VALUE_TYPE}, ...]
     */
    private function pickEmail(mixed $values): ?string
    {
        if (!is_array($values)) {
            return null;
        }

        foreach ($values as $item) {
            $email = mb_strtolower(trim((string) ($item['VALUE'] ?? '')));

            if ('' !== $email && false !== filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $email;
            }
        }

        return null;
    }

    /**
     * @param mixed $values [{VALUE, VALUE_TYPE}, ...]
     *
     * @return array{0: string, 1: string} [телефон, мобильный]
     */
    private function pickPhones(mixed $values): array
    {
        $phone  = '';
        $mobile = '';

        foreach (is_array($values) ? $values : [] as $item) {
            $value = $this->clean($item['VALUE'] ?? '');

            if ('' === $value) {
                continue;
            }

            if ('MOBILE' === ($item['VALUE_TYPE'] ?? '') && '' === $mobile) {
                $mobile = $value;
            } elseif ('' === $phone) {
                $phone = $value;
            }
        }

        return [$phone, $mobile];
    }

    private function clean(mixed $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
    }
}
