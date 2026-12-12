<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\Integration;

use Mautic\PluginBundle\Integration\AbstractIntegration;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;

/**
 * Настройки в админке: Настройки → Плагины → «САМО-турагент».
 *
 * Ключи хранятся в Mautic зашифрованными; пароль — поле со звёздочками,
 * пустое при сохранении оставляет прежний. Загрузку делает cron:
 * php bin/console hottour:samo:sync
 */
class SamoIntegration extends AbstractIntegration
{
    public const NAME = 'Samo';

    public function getName(): string
    {
        return self::NAME;
    }

    public function getDisplayName(): string
    {
        return 'САМО-турагент';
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
            'api_url'  => 'hottour.samo.api_url',
            'username' => 'hottour.samo.username',
            'password' => 'hottour.samo.password',
        ];
    }

    /**
     * @return array<int, string>
     */
    public function getSecretKeys(): array
    {
        return ['password'];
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
            return ['hottour.samo.notes.authorization', 'info'];
        }

        return parent::getFormNotes($section);
    }

    /**
     * Кого загружать — вкладка «Функции».
     */
    public function appendToForm(&$builder, $data, $formArea): void
    {
        if ('features' !== $formArea) {
            return;
        }

        $builder->add(
            'audience',
            ChoiceType::class,
            [
                'choices' => [
                    'Все физлица с e-mail'         => 'all',
                    'Только покупавшие туры'       => 'buyers',
                ],
                'expanded'    => true,
                'multiple'    => false,
                'label'       => 'Кого загружать из САМО',
                'label_attr'  => ['class' => 'control-label'],
                'placeholder' => false,
                'required'    => false,
                'data'        => $data['audience'] ?? 'all',
            ]
        );
    }

    /**
     * @return array{url: string, username: string, password: string}|null
     */
    public function getCredentials(): ?array
    {
        $keys = $this->getKeys();
        $url  = trim((string) ($keys['api_url'] ?? ''));
        $user = trim((string) ($keys['username'] ?? ''));
        $pass = (string) ($keys['password'] ?? '');

        if ('' === $url || '' === $user || '' === $pass) {
            return null;
        }

        return ['url' => $url, 'username' => $user, 'password' => $pass];
    }

    public function getAudience(): string
    {
        $features = $this->getIntegrationSettings()?->getFeatureSettings() ?? [];

        return 'buyers' === ($features['audience'] ?? 'all') ? 'buyers' : 'all';
    }
}
