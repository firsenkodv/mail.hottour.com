#!/bin/bash
# Обёртка для задач cron Mautic (Plesk → Запланированные задачи подписки hottour.com):
#   bash /var/www/vhosts/hottour.com/mail.hottour.com/mautic/cron.sh mautic:segments:update --batch-limit=900
# - пока Mautic не установлен (нет site_url в config/local.php), ничего не делает;
# - вывод пишет в var/logs/cron-ГГГГ-ММ-ДД.log, логи старше 14 дней удаляет;
# - messenger:consume — с поминутным лимитом прогрева (hottour:send-budget).
cd "$(dirname "$0")" || exit 1

grep -q "'site_url'" config/local.php 2>/dev/null || exit 0

mkdir -p var/logs
find var/logs -maxdepth 1 -name 'cron-*.log' -mtime +14 -delete 2>/dev/null

LOG="var/logs/cron-$(date +%F).log"
PHP=/opt/plesk/php/8.5/bin/php

# Очередь писем: сколько можно отправить в эту минуту решает суточный лимит прогрева
# (bin/console hottour:send-budget; график — параметр hottour_warmup). 0 — ждём следующей минуты.
if [ "$1" = "messenger:consume" ]; then
    # пауза рассылки (var/hottour-pause.json; автопауза — hottour-bounces.py при попадании IP в Spamhaus): письма ждут в очереди
    [ -f var/hottour-pause.json ] && exit 0
    N=$($PHP -d memory_limit=1G bin/console hottour:send-budget --no-interaction 2>>"$LOG" | tail -1)
    case "$N" in ''|*[!0-9]*) N=30 ;; esac   # ошибка расчёта — не останавливать отправку
    [ "$N" -eq 0 ] && exit 0
    NEW=()
    for a in "$@"; do case "$a" in --limit=*) NEW+=("--limit=$N") ;; *) NEW+=("$a") ;; esac; done
    set -- "${NEW[@]}"
fi
echo "[$(date '+%F %T')] $*" >> "$LOG"
# одна копия каждой задачи: если прошлый запуск (например, разбор ящика IMAP) ещё идёт — пропустить
mkdir -p var/locks
exec flock -n "var/locks/${1//[^a-z0-9]/_}.lock" $PHP -d memory_limit=1G bin/console "$@" --no-interaction >> "$LOG" 2>&1
