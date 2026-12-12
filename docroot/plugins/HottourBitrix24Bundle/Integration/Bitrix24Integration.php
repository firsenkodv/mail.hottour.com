<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Integration;

use Mautic\PluginBundle\Integration\AbstractIntegration;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;

/**
 * Настройки в админке: Настройки → Плагины → «Битрикс24».
 *
 * Ключ (хранится в Mautic зашифрованным): адрес входящего вебхука Битрикс24
 * вида https://CRM_HOST_TODO/rest/<id пользователя>/<код>/ с правом «CRM».
 * Синхронизацию выполняет cron: php bin/console hottour:bitrix24:sync
 */
class Bitrix24Integration extends AbstractIntegration
{
    public const NAME = 'Bitrix24';

    public function getName(): string
    {
        return self::NAME;
    }

    public function getDisplayName(): string
    {
        return 'Битрикс24 (CRM_HOST_TODO)';
    }

    public function getAuthenticationType(): string
    {
        return 'none';
    }

    /**
     * @return array<string, string>
     */
    public function getRequiredKeyFields(): array
    {
        return [
            'webhook_url' => 'hottour.bitrix24.webhook_url',
        ];
    }

    /**
     * @return array<string>
     */
    public function getSupportedFeatures(): array
    {
        return [];
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getFormNotes($section)
    {
        if ('authorization' === $section) {
            return ['hottour.bitrix24.notes.authorization', 'info'];
        }

        return parent::getFormNotes($section);
    }

    /**
     * Что загружать из Битрикс24 — галочки на вкладке «Функции».
     */
    public function appendToForm(&$builder, $data, $formArea): void
    {
        if ('features' !== $formArea) {
            return;
        }

        $builder->add(
            'objects',
            ChoiceType::class,
            [
                'choices' => [
                    'Контакты CRM' => 'contacts',
                    'Лиды CRM'     => 'leads',
                ],
                'expanded'    => true,
                'multiple'    => true,
                'label'       => 'Что загружать из Битрикс24',
                'label_attr'  => ['class' => 'control-label'],
                'placeholder' => false,
                'required'    => false,
                'data'        => $data['objects'] ?? ['contacts', 'leads'],
            ]
        );
    }

    public function getWebhookUrl(): ?string
    {
        $keys = $this->getKeys();
        $url  = trim((string) ($keys['webhook_url'] ?? ''));

        return '' === $url ? null : $url;
    }

    /**
     * @return array<string>
     */
    public function getEnabledObjects(): array
    {
        $features = $this->getIntegrationSettings()?->getFeatureSettings() ?? [];

        return $features['objects'] ?? ['contacts', 'leads'];
    }
}
