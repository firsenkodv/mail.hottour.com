<?php
// Копия как config.php (НЕ в git). Ключ — тот же, что hottour_b24_secret в config/local.php Mautic.
return [
    'enabled'    => true,                       // false — рассылки снова идут через обычную почту Битрикса
    'mautic_url' => 'https://mail.hottour.com',
    'secret'     => 'ключ из SECRETS.md',
    'from_name'  => 'Hottour',                 // имя отправителя, если в рассылке Битрикса оно не задано ('' — не добавлять)
];
