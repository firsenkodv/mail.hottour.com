<?php

declare(strict_types=1);

return [
    'name'        => 'Битрикс24 (CRM_HOST_TODO)',
    'description' => 'Физлица САМО-турагент → Mautic (hottour:samo:sync). Контакты и лиды Битрикс24 → Mautic; отправка email-рассылок Маркетинга Битрикс24 через очередь Mautic; отписки и ошибки адресов → стоп-лист Битрикс24.',
    'version'     => '1.10.0',
    'author'      => 'hottour.com',
    'menu'        => [
        'main' => [
            'Доставка рассылок' => [
                'route'     => 'hottour_delivery',
                'id'        => 'hottour_delivery',
                'iconClass' => 'ri-mail-check-line',
                'priority'  => 15,
            ],
        ],
    ],
    'routes'      => [
        'main' => [
            'hottour_delivery' => [
                'path'       => '/hottour/delivery',
                'controller' => 'MauticPlugin\HottourBitrix24Bundle\Controller\DeliveryController::indexAction',
            ],
            'hottour_delivery_skip' => [
                'path'       => '/hottour/delivery/skip',
                'controller' => 'MauticPlugin\HottourBitrix24Bundle\Controller\DeliveryController::skipAction',
                'method'     => 'POST',
            ],
        ],
        'public' => [
            'hottour_b24_send' => [
                'path'       => '/b24/send',
                'controller' => 'MauticPlugin\HottourBitrix24Bundle\Controller\BridgeController::sendAction',
                'method'     => 'POST',
            ],
            'hottour_b24_dnc' => [
                'path'       => '/b24/dnc',
                'controller' => 'MauticPlugin\HottourBitrix24Bundle\Controller\BridgeController::dncAction',
                'method'     => 'POST',
            ],
            'hottour_b24_bounce' => [
                'path'       => '/b24/bounce',
                'controller' => 'MauticPlugin\HottourBitrix24Bundle\Controller\BridgeController::bounceAction',
                'method'     => 'POST',
            ],
        ],
    ],
    'parameters' => [
        // общий ключ моста Битрикс ↔ Mautic (значение — в config/local.php, не в git)
        'hottour_b24_secret'     => '',
        'hottour_b24_bitrix_url' => 'https://CRM_HOST_TODO/local/tools/hottour_mautic.php',
        // прогрев IP: [дата начала, писем в сутки], 0 — без ограничения. График как у mail.hseipaa.kz
        // (2000 → 3000 → без лимита по неделям); даты сдвинуть на день первой рассылки (ТЗ §6.7)
        'hottour_warmup'         => [
            ['2026-12-12', 2000],
            ['2026-12-19', 3000],
            ['2026-12-26', 0],
        ],
        // собственные рассылки Mautic (сегменты): писем в сутки всего и на Mail.ru, 0 — без лимита (решение владельца 31.12.2026)
        'hottour_mautic_daily_limit'  => 300,
        'hottour_mautic_mailru_limit' => 150, // если на «Доставке рассылок» лимит Mail.ru не задан
        // окно отправки при действующем лимите, часы по Алматы [с, до)
        'hottour_send_window'    => [9, 21],
        'hottour_max_per_minute' => 30,
        // САМО-турагент → Mautic (hottour:samo:sync, ТЗ §6.0): домены, которые не загружаются
        // (свои адреса, правило данных САМО), и фильтр pmail=@ в запросе списка физлиц
        'hottour_samo_skip_domains' => ['hottour.com'],
        'hottour_samo_mail_filter'  => true,
    ],
];
