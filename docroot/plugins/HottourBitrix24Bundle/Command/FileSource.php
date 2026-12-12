<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Command;

/**
 * Подмена Битрикс24 для проверки без вебхука: JSON-файл
 * {"contacts":[...], "leads":[...], "statuses":{"SOURCE":{...}}, "companies":{"1":"..."}}
 * в формате ответов crm.contact.list / crm.lead.list.
 */
final class FileSource
{
    /** @var array<string, mixed> */
    private array $data;

    public function __construct(string $path)
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException("Нет файла {$path}");
        }

        $this->data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    public function call(string $method, array $params = []): array
    {
        return ['result' => ['ID' => ['title' => 'ID']]];
    }

    /**
     * @return \Generator<int, array<int, array<string, mixed>>>
     */
    public function pages(string $listMethod, array $filter, array $select): \Generator
    {
        $rows = 'crm.contact.list' === $listMethod ? ($this->data['contacts'] ?? []) : ($this->data['leads'] ?? []);

        foreach (array_chunk($rows, 50) as $chunk) {
            yield $chunk;
        }
    }

    /**
     * @return array<string, string>
     */
    public function statuses(string $entityId): array
    {
        return $this->data['statuses'][$entityId] ?? [];
    }

    /**
     * @param array<int> $ids
     *
     * @return array<int, string>
     */
    public function companyTitles(array $ids): array
    {
        $out = [];

        foreach ($ids as $id) {
            if (isset($this->data['companies'][(string) $id])) {
                $out[$id] = (string) $this->data['companies'][(string) $id];
            }
        }

        return $out;
    }
}
