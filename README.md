# mail.hottour.com — рассылки hottour.com (Mautic 7)

Mautic 7.2 (`mautic/recommended-project`) для рассылок по базе CRM
**CRM_HOST_TODO** (какая CRM у hottour — уточняется; код — копия mail.hseipaa.kz, рассчитан на Битрикс24) от имени **hottour@hottour.com**. Письма уходят через
Postfix нашего сервера (Plesk on.hseipaa.kz) через sendmail — с подписью DKIM, с IP 185.111.105.50, порциями
(Mautic ≤30 писем/мин, Postfix ≤1 письмо в 3 с на почтовый домен). Обычная почта ящика
(веб-интерфейс, Битрикс) по-прежнему идёт через Яндекс; SPF/DKIM/DMARC разрешают оба пути.

## Что в git

| Путь | Что это |
|---|---|
| `composer.json`, `composer.lock`, `package*.json`, `patches/`, `importmap.php`, `webpack.config.js` | версии Mautic и сборки интерфейса |
| `docroot/plugins/HottourBitrix24Bundle/` | наш плагин «Битрикс24»: контакты и лиды с e-mail → контакты Mautic |
| `deploy.sh` | выкладка на сервере (composer только при смене lock-файлов, кэш, миграции, плагины) |

Не в git: `vendor/`, `node_modules/`, `var/`, ядро `docroot/app`, штатные плагины
и темы, `docroot/media` (загрузки), **`config/local.php`** (пароли БД, ключ).

## Сервер

- Plesk, подписка hottour.com, поддомен mail.hottour.com (id 76, создан 11.12.2026, клиент Plesk it@hottour.com), IP 185.111.105.50.
- Код: `/var/www/vhosts/hottour.com/mail.hottour.com/mautic`, корень сайта — `mautic/docroot`.
- PHP 8.5 FPM, MariaDB 12.3 (база `mail_hottour`).
- Выкладка: push в `master` → вебхук GitHub (добавлен 12.12.2026) → Plesk Git (домен mail.hottour.com, путь `/mail.hottour.com/mautic`, режим auto) → `bash deploy.sh`. После каждого push — проверить коммит на сервере и сайт.
- Cron: задачи Plesk подписки hottour.com 416–425 через `cron.sh` + root `/etc/cron.d/hottour-bounces` (ТЗ §8).

## Плагин Битрикс24

1. В Битрикс24: Разработчикам → Другое → Входящий вебхук, права **CRM**.
2. В Mautic: Настройки → Плагины → «Битрикс24 (CRM_HOST_TODO)» → адрес вебхука, «Опубликовано: да».
3. Проверка: `php bin/console hottour:bitrix24:sync --check`.
4. Первая загрузка: `php bin/console hottour:bitrix24:sync --full -v`, дальше cron каждые 15 минут
   (изменения с прошлого запуска, состояние в `var/bitrix24-sync-state.json`).

Результат: сегменты «Битрикс24 — контакты CRM» и «Битрикс24 — лиды CRM», теги
«Битрикс24», «Б24: контакт», «Б24: лид», «Б24 тип: …», «Б24 стадия лида: …»,
«Б24 источник: …», поля `b24_contact_id`, `b24_lead_id`, `b24_type`, `b24_source`.
Отписку синхронизация не трогает.

Тест без Битрикса: `php bin/console hottour:bitrix24:sync --from-file=var/b24-sample.json`.

## Локально (Windows)

`composer install` → сборка стилей падает на лимите окружения Windows:
sass собрать вручную (`var/dart-sass/sass.bat …`), остальное —
`LOCAL_SKIP_SASS=1 php bin/console mautic:assets:generate` (с локальной правкой
`vendor/symfonycasts/sass-bundle`). На Linux-сервере всё собирается штатно.
Полное описание — `../mail.hottour.com-ТЗ.md` (вне git). Проект — зеркало mail.hseipaa.kz: функции держать одинаковыми.
