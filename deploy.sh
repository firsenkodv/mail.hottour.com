#!/bin/bash
# Выкладка Mautic на mail.hottour.com (Plesk, подписка hottour.com).
# Запускается действием после выкладки Plesk Git (или вручную от пользователя hottour.com):
#   cd /var/www/vhosts/hottour.com/mail.hottour.com/mautic && bash deploy.sh
# Зависимости (composer + npm + сборка интерфейса) ставятся только когда
# поменялись composer.lock / package-lock.json — иначе выкладка занимает секунды.
set -euo pipefail

cd "$(dirname "$0")"

PHP=/opt/plesk/php/8.5/bin/php
# /usr/local/bin/composer — shell-обёртка Plesk, через php её не запустить
COMPOSER=/opt/psa/var/modules/composer/composer.phar
export PATH=/opt/plesk/node/24/bin:$PATH
export COMPOSER_HOME="${COMPOSER_HOME:-$HOME/.composer}"

mkdir -p var/logs var/cache var/tmp var/spool

HASH=$(cat composer.lock package-lock.json | sha1sum | cut -c1-40)
if [ ! -d vendor ] || [ ! -f var/.deps-hash ] || [ "$(cat var/.deps-hash)" != "$HASH" ]; then
    echo "== composer install (зависимости изменились)"
    $PHP -d memory_limit=-1 $COMPOSER install --no-dev --no-interaction --optimize-autoloader --no-progress
    [ -f vendor/autoload.php ] || { echo "composer не поставил vendor" >&2; exit 1; }
    echo "$HASH" > var/.deps-hash
fi

echo "== кэш"
rm -rf var/cache/prod
$PHP -d memory_limit=1G bin/console cache:warmup --no-interaction >/dev/null

# Пока Mautic не установлен (нет site_url в config/local.php) — дальше нечего делать.
if [ -f config/local.php ] && grep -q "'site_url'" config/local.php; then
    echo "== миграции и плагины"
    $PHP -d memory_limit=1G bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
    $PHP -d memory_limit=1G bin/console mautic:plugins:reload --no-interaction
    $PHP -d memory_limit=1G bin/console cache:clear --no-interaction >/dev/null
else
    echo "Mautic ещё не установлен: откройте https://mail.hottour.com/installer"
fi

echo "== готово: $(git log -1 --format='%h %s' 2>/dev/null || echo 'нет git')"
