#!/usr/bin/env python3
"""Ошибки адресов рассылки → Mautic (→ стоп-лист Битрикс24).

Сервер on.hseipaa.kz, root, cron /etc/cron.d/hottour-bounces (каждые 5 минут).
Читает /var/log/maillog с места прошлой остановки, берёт строки транспорта
рассылок postfix/hottourmass с окончательным отказом (status=bounced) и признаком
«адреса нет»: код 5.1.x / 5.2.1 / 5.4.4 или текст ответа (No such user, invalid mailbox,
user is terminated, Inactive…). Microsoft 365 «5.4.1 Recipient address rejected: Access denied»
(сотрудника нет в каталоге компании) — kind=fired: в Битриксе поле «Уволен», тоже стоп-лист. Отказы по репутации/политике (blocked, RBL, security
reason) и временные ошибки (4.x) адрес НЕ отключают — пишутся только в журнал.
Разовый перепроход прошлых пропусков: hottour-bounces.py --reprocess-skips
Статистика доставки (страница Mautic «Доставка рассылок») — mautic/var/hottour-delivery.json;
пересборка по уже разобранному журналу: hottour-bounces.py --rebuild-stats
Каждый запуск также удаляет из очереди Postfix (deferred/hold) письма рассылки на адреса,
получившие запрет в Mautic уже после постановки в очередь; вручную — --purge-only.
И разбирает папку Bounces ящика hottour@ (IMAP, по UID, без пометки «прочитано»): отказы из
писем о недоставке — по тем же правилам; состояние /var/lib/hottour-bounces/imap.json; вручную --imap-only.
И разбирает «Входящие» ящика hottour@: отчёты FBL Mail.ru (multipart/report; report-type=feedback-report —
человек нажал «Это спам») → kind=complaint: как отписка (DNC в Mautic + стоп-лист Битрикса). Адрес берётся из
метки отписки Битрикса в копии письма (tag=sender.<base64 JSON с EMAIL>), иначе Original-Rcpt-To / To; только
письма от hottour@hottour.com. Состояние — тот же imap.json (inbox_*); при первом запуске старые письма не трогаются.
Раз в 30 минут — сверка: стоп-лист Маркетинга Битрикса (в т.ч. ручные добавления) → запреты в Mautic
(cron.sh hottour:sync-stoplist от hottour.com; вывод — в журнал cron Mautic); вручную --stoplist-only.

«Ящик переполнен» (4.2.2 / 5.2.2, Mailbox full, out of storage, over quota) — и при повторе (deferred),
и при окончательном отказе, и в папке Bounces — kind=full: ВРЕМЕННЫЙ запрет в Mautic (var/hottour-hold.json,
14 дней, без DNC и без стоп-листа Битрикса); письма на такие адреса тоже убираются из очереди Postfix.

Раз в час — проверка блокировки IP рассылки 185.111.105.50 у Proofpoint, Cisco, Talos: подключение к их MX
с этого IP, чтение приветствия и QUIT (письмо не отправляется). 554 — блокирует, 220 — пускает. Смена
состояния → строка в журнале и письмо на hottour@hottour.com; состояние /var/lib/hottour-bounces/ipblocks.json;
вручную --ipcheck-only (печатает текущий ответ каждого).

Раз в 30 дней — Spamhaus ZEN для IP рассылки: прямой DNS-запрос к серверам Spamhaus (a–e.gns.spamhaus.org),
т.к. публичным резолверам Spamhaus не отвечает (127.255.255.x); в списке — проверка каждый запуск, пока не выйдет;
не удалось — повтор через сутки. Смена состояния → журнал и письмо на hottour@; состояние
/var/lib/hottour-bounces/spamhaus.json; вручную --spamhaus-only (как на mail.generalre.kz). В списке — автопауза:
mautic/var/hottour-pause.json (kind=auto-spamhaus), cron.sh не запускает messenger:consume; вышел — пауза снята.

Раз в час — статистика Постмастера Mail.ru (API, токены /etc/hottour-mailru-postmaster.json, access_token
обновляется refresh_token за 10 минут до истечения): по дням за 60 дней и по выпускам (заголовок
X-Mailru-Msgtype: hottourP<номер>) → mautic/var/hottour-mailru.json для страницы «Доставка рассылок»;
вручную --mailru-only.

Ключ моста — /etc/hottour-bounces.key (600, тот же, что hottour_b24_secret Mautic).
Состояние — /var/lib/hottour-bounces/state.json, журнал — /var/log/hottour-bounces.log.
"""
import base64
import email
import email.header
import email.policy
import gzip
import imaplib
import socket
import json
import subprocess
import os
import re
import sys
import time
import urllib.parse
import urllib.request

LOG = '/var/log/maillog'
ROTATED = '/var/log/maillog.processed'
STATE = '/var/lib/hottour-bounces/state.json'
KEYFILE = '/etc/hottour-bounces.key'
OUTLOG = '/var/log/hottour-bounces.log'
URL = 'https://mail.hottour.com/b24/bounce'
# ящик IMAP с письмами о недоставке (папка Bounces; настройки и пароль приложения — из Mautic config/local.php)
MAUTIC_CONFIG = '/var/www/vhosts/hottour.com/mail.hottour.com/mautic/config/local.php'
PHP = '/opt/plesk/php/8.5/bin/php'
IMAP_FOLDER = 'Bounces'
IMAP_STATE = '/var/lib/hottour-bounces/imap.json'
IMAP_PER_RUN = 300
# статистика доставки для страницы Mautic «Доставка рассылок» (читает Mautic, пишет этот скрипт)
STATS = '/var/www/vhosts/hottour.com/mail.hottour.com/mautic/var/hottour-delivery.json'

LINE = re.compile(r'postfix/hottourmass/smtp\[\d+\]: [0-9A-F]+: to=<([^>]+)>.*? dsn=(\d\.\d+\.\d+), status=(bounced) \((.*)\)\s*$')
HARD = re.compile(r'^5\.(1\.\d+|2\.1|4\.4)$')
# mail.ru (5.0.0), Яндекс (5.7.1 No such user), Рамблер (Inactive) и др. шлют «ящика нет» с другими кодами
HARD_TEXT = re.compile(
    r'#5\.1\.0 address rejected|not stored this user|invalid recipient|user unknown|unknown user|unknown recipient|no such user|no such recipient|does not exist|invalid mailbox|'
    r'user is terminated|mailbox (is )?unavailable|mailbox not found|recipient not found|recipientnotfound|'
    r'account .{0,40}(inactive|disabled)|address rejected: (inactive|invalid-recipient)',
    re.I)
# отказ по репутации/политике — адрес живой, НЕ отключаем
BLOCK_TEXT = re.compile(r'block|black ?list|rbl|spam|security reason|relay access|reputation|restricted|policy', re.I)
ANY = re.compile(r'^(\w{3}\s+\d+ \d\d:\d\d:\d\d) \S+ postfix/hottourmass/smtp\[\d+\]: [0-9A-F]+: to=<([^>]+)>.*? dsn=(\d\.\d+\.\d+), status=(sent|bounced|deferred) \((.*)\)\s*$')
QMGR = re.compile(r'postfix/qmgr\[\d+\]: ([0-9A-F]+): from=<hottour\+bounce_(\w+)@')
QID = re.compile(r'postfix/hottourmass/smtp\[\d+\]: ([0-9A-F]+):')
GROUPS = [
    ('Mail.ru', re.compile(r'^(mail|bk|inbox|list|internet)\.ru$')),
    ('Gmail', re.compile(r'^(gmail|googlemail)\.com$')),
    ('Яндекс', re.compile(r'^(yandex\.(ru|kz|com|by|ua)|ya\.ru|narod\.ru)$')),
    ('Рамблер', re.compile(r'^(rambler\.ru|lenta\.ru|autorambler\.ru|ro\.ru)$')),
    ('Microsoft', re.compile(r'^(outlook|hotmail|live|msn)\.(com|ru)$')),
    ('iCloud', re.compile(r'^(icloud|me|mac)\.com$')),
]
# Microsoft 365 (Exchange Online): «550 5.4.1 Recipient address rejected: Access denied» —
# адреса нет в каталоге компании, обычно сотрудник уволен → в Битриксе поле «Уволен», стоп-лист
FIRED_TEXT = re.compile(r'recipient address rejected: access denied', re.I)
# ящик переполнен — адрес живой, временно не шлём
FULL_TEXT = re.compile(r'mailbox (is )?full|out of storage|over ?quota|quota exceeded|exceeded (its|the|his|her) (storage|quota)|'
                       r'insufficient (system )?storage|mailbox size limit|переполнен', re.I)
HOLD_FILE = '/var/www/vhosts/hottour.com/mail.hottour.com/mautic/var/hottour-hold.json'
SKIPLINE = re.compile(r' skip (\d\.\d+\.\d+) (\S+): (.*)$')


def is_fired(dsn, reason):
    return dsn == '5.4.1' and bool(FIRED_TEXT.search(reason)) and 'outlook.com' in reason.lower()


def is_full(dsn, reason):
    return dsn in ('4.2.2', '5.2.2') or bool(FULL_TEXT.search(reason))


def held_emails():
    """Адреса с действующим временным запретом «ящик переполнен»."""
    try:
        data = json.load(open(HOLD_FILE, encoding='utf-8'))
    except (OSError, ValueError):
        return set()
    now = time.time()
    return {e for e, h in data.items() if float(h.get('until', 0)) > now}


def is_hard(dsn, reason):
    if BLOCK_TEXT.search(reason):
        return False
    return bool(HARD.match(dsn) or HARD_TEXT.search(reason))


def provider(domain):
    for name, rx in GROUPS:
        if rx.match(domain):
            return name
    return 'Корпоративные и прочие'


def reason_key(reason):
    """Короткая подпись причины отказа: сервер получателя + текст без адресов и номеров."""
    if re.search(r'pphosted|proofpoint', reason, re.I):
        return 'Proofpoint (блокировка IP)'
    if 'uceprotect' in reason.lower():
        return 'UCEPROTECT (чёрный список сети хостера)'
    host = re.search(r'host (\S+?)\[', reason) or re.search(r'connect to (\S+?)\[', reason)
    h = '.'.join(host.group(1).split('.')[-2:]) if host else ''
    said = reason.split('said:', 1)[-1] if 'said:' in reason else reason
    said = re.sub(r'<[^>]*>|\S+@\S+|\[[^\]]*\]|\b[0-9A-Za-z-]{20,}\b|\d{5,}', '', said)
    said = re.sub(r'\(in reply to.*', '', said)
    said = re.sub(r'connect to \S+', 'connect', said)
    said = re.sub(r'\s+', ' ', said).strip(' :-)')[:90]
    return (h + ': ' if h else '') + said


def year_of(mon):
    t = time.localtime()
    return t.tm_year - 1 if (mon == 'Dec' and t.tm_mon == 1) else t.tm_year


def stats_load():
    try:
        return json.load(open(STATS, encoding='utf-8'))
    except Exception:
        return {'days': {}, 'recent': []}


def stats_add(st, lines):
    zero = lambda: {'sent': 0, 'hard': 0, 'fired': 0, 'blocked': 0, 'other': 0, 'deferred': 0}
    qids = st.setdefault('qids', {})      # номер письма в Postfix → метка письма Mautic (email_stats.tracking_hash)
    letters = st.setdefault('letters', {})  # метка → [последний итог, день]; точная доставка по каждой рассылке
    for line in lines:
        q = QMGR.search(line)
        if q:
            qids.pop(q.group(1), None)
            qids[q.group(1)] = q.group(2)
            continue
        m = ANY.search(line)
        if not m:
            continue
        ts, email, dsn, status, reason = m.groups()
        try:
            t = time.strptime(f'{year_of(ts[:3])} {ts}', '%Y %b %d %H:%M:%S')
        except ValueError:
            continue
        day = time.strftime('%Y-%m-%d', t)
        if status == 'bounced':
            kind = 'fired' if is_fired(dsn, reason) else 'hard' if is_hard(dsn, reason) else ('blocked' if BLOCK_TEXT.search(reason) else 'other')
        else:
            kind = status  # sent | deferred
        q = QID.search(line)
        if q and q.group(1) in qids:
            letters[qids[q.group(1)]] = [kind, day]
        d = st['days'].setdefault(day, dict(zero(), providers={}, domains={}, reasons={}))
        d[kind] = d.get(kind, 0) + 1
        hr = d.setdefault('hours', {}).setdefault(time.strftime('%H', t), zero())  # для разбивки по рассылкам
        hr[kind] = hr.get(kind, 0) + 1
        dom = email.rsplit('@', 1)[-1].lower()
        for bucket, key in (('providers', provider(dom)), ('domains', dom)):
            row = d[bucket].setdefault(key, zero())
            row[kind] = row.get(kind, 0) + 1
        if kind in ('blocked', 'other', 'deferred'):
            rk = reason_key(reason)
            r = d['reasons'].setdefault(kind + '|' + rk, {'kind': kind, 'text': rk, 'count': 0})
            r['count'] += 1
        if kind in ('hard', 'fired', 'blocked', 'other'):
            st['recent'].append({'time': time.strftime('%Y-%m-%d %H:%M:%S', t), 'email': email.lower(),
                                 'kind': kind, 'dsn': dsn, 'reason': reason[:220]})
    st['recent'] = st['recent'][-200:]
    st['qids'] = dict(list(qids.items())[-3000:])
    old = time.strftime('%Y-%m-%d', time.localtime(time.time() - 120 * 86400))
    st['letters'] = {k: v for k, v in letters.items() if v[1] >= old}
    for d in st['days'].values():  # ограничить объём файла
        if len(d['domains']) > 300:
            d['domains'] = dict(sorted(d['domains'].items(), key=lambda kv: -sum(kv[1].values()))[:300])
        if len(d['reasons']) > 60:
            d['reasons'] = dict(sorted(d['reasons'].items(), key=lambda kv: -kv[1]['count'])[:60])


def stats_save(st):
    try:
        q = os.popen('postqueue -j 2>/dev/null').read().splitlines()
        st['postfix_queue'] = sum(1 for x in q if re.search(r'"sender": "hottour(\+bounce_\w+)?@hottour\.com"', x))
    except Exception:
        pass
    st['updated'] = time.strftime('%Y-%m-%d %H:%M:%S')
    tmp = STATS + '.tmp'
    with open(tmp, 'w', encoding='utf-8') as f:
        json.dump(st, f, ensure_ascii=False)
    owner = os.stat(os.path.dirname(STATS))
    os.chown(tmp, owner.st_uid, owner.st_gid)
    os.chmod(tmp, 0o640)
    os.replace(tmp, STATS)


def rebuild_stats():
    """Пересобрать статистику по уже разобранной части журнала (до отметки state)."""
    state = json.load(open(STATE))
    lines = []
    for n in range(9, 0, -1):  # старые недели, от давних к новым
        if os.path.exists(f'{ROTATED}.{n}.gz'):
            lines += gzip.open(f'{ROTATED}.{n}.gz', 'rb').read().decode('utf-8', 'replace').splitlines()
    if os.path.exists(ROTATED) and os.stat(ROTATED).st_ino != state['inode']:
        lines += read_from(ROTATED, 0)[0]
    with open(LOG, 'rb') as f:
        if os.fstat(f.fileno()).st_ino == state['inode']:
            lines += f.read(state['offset']).decode('utf-8', 'replace').splitlines()
    st = {'days': {}, 'recent': []}
    stats_add(st, lines)
    stats_save(st)
    print({k: {x: v[x] for x in ('sent', 'hard', 'fired', 'blocked', 'other', 'deferred')} for k, v in st['days'].items()})
    return 0


def log(msg):
    with open(OUTLOG, 'a', encoding='utf-8') as f:
        f.write(time.strftime('%Y-%m-%d %H:%M:%S ') + msg + '\n')


def read_from(path, offset):
    with open(path, 'rb') as f:
        f.seek(offset)
        data = f.read()
        data = data[:data.rfind(b'\n') + 1]  # недописанную строку — в следующий раз
        return data.decode('utf-8', 'replace').splitlines(), offset + len(data)


def read_after(path, tail):
    """Строки файла после строки tail; None — такой строки нет."""
    with open(path, 'rb') as f:
        data = f.read()
    i = data.rfind(tail.encode('utf-8') + b'\n') if tail else -1
    return None if i < 0 else data[i:].decode('utf-8', 'replace').splitlines()[1:]


def post(key, email, comment, kind='bounce'):
    body = json.dumps({'email': email, 'comment': comment[:240], 'kind': kind}).encode()
    req = urllib.request.Request(URL, data=body, method='POST', headers={'Content-Type': 'application/json', 'X-Hottour-Key': key})
    with urllib.request.urlopen(req, timeout=30) as r:
        return json.loads(r.read().decode()).get('ok') is True


def reprocess_skips(key):
    """Разово: пройти прошлые «skip» журнала по новым правилам (повтор безопасен)."""
    done = 0
    for line in open(OUTLOG, encoding='utf-8').read().splitlines():
        m = SKIPLINE.search(line)
        if not m:
            continue
        dsn, email, reason = m.groups()
        fired = is_fired(dsn, reason)
        if not fired and not is_hard(dsn, reason):
            continue
        ok = post(key, email.lower(), f'Postfix {dsn}: {reason}', 'fired' if fired else 'bounce')
        log(f'{("fired" if fired else "bounce") if ok else "FAILED"} (reprocess) {dsn} {email}: {reason[:160]}')
        done += ok
    print(f'reprocessed: {done}')
    return 0


EMAIL_OK = re.compile(r"^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$")


def purge_postfix_dnc():
    """Письма рассылки, ждущие повтора в очереди Postfix, на адреса с запретом в Mautic
    (отписка, «адреса нет», «уволен» — пришедшие уже после постановки в очередь) — удалить."""
    out = subprocess.run(['postqueue', '-j'], capture_output=True, text=True, timeout=60).stdout
    items = []
    for line in out.splitlines():
        try:
            q = json.loads(line)
        except ValueError:
            continue
        if q.get('sender') != 'hottour@hottour.com' or q.get('queue_name') not in ('deferred', 'hold'):
            continue
        rcpts = [r.get('address', '').lower() for r in q.get('recipients', [])]
        if len(rcpts) == 1 and EMAIL_OK.match(rcpts[0]):
            items.append((q['queue_id'], rcpts[0]))
    if not items:
        return 0
    emails = sorted({e for _, e in items})
    blocked = held_emails() & set(emails)
    for i in range(0, len(emails), 500):
        chunk = ','.join("'" + e + "'" for e in emails[i:i + 500])
        res = subprocess.run(['mariadb', '-N', '-B', 'mail_hottour', '-e',
                              "SELECT DISTINCT LOWER(l.email) FROM leads l JOIN lead_donotcontact d ON d.lead_id = l.id "
                              "WHERE d.channel = 'email' AND LOWER(l.email) IN (" + chunk + ")"],
                             capture_output=True, text=True, timeout=60)
        if res.returncode != 0:
            log(f'purge ERROR mariadb: {res.stderr.strip()[:200]}')
            return 0
        blocked |= set(res.stdout.split())
    n = 0
    for qid, email in items:
        if email in blocked:
            r = subprocess.run(['postsuper', '-d', qid, 'deferred'], capture_output=True, text=True, timeout=30)
            if r.returncode == 0:
                log(f'purge {qid} {email}: запрет в Mautic (или ящик переполнен) — письмо удалено из очереди Postfix')
                n += 1
    return n


def imap_settings():
    code = ('include "' + MAUTIC_CONFIG + '"; $g = $parameters["monitored_email"]["general"] ?? []; '
            'echo json_encode(["host" => $g["host"] ?? "", "port" => (int) ($g["port"] ?? 993), '
            '"user" => $g["user"] ?? "", "password" => $g["password"] ?? "", '
            '"folder" => $parameters["monitored_email"]["EmailBundle_bounces"]["folder"] ?? ""]);')
    out = subprocess.run([PHP, '-r', code], capture_output=True, text=True, timeout=30).stdout
    return json.loads(out or '{}')


def dsn_failures(msg):
    """[(адрес, статус, диагностика)] из уведомления о недоставке (RFC 3464 message/delivery-status)."""
    res = []
    for part in msg.walk():
        if part.get_content_type() != 'message/delivery-status':
            continue
        payload = part.get_payload()
        blocks = payload if isinstance(payload, list) else []
        if not blocks:  # не разобрано как список — разбираем текст
            raw = part.get_payload(decode=True) or b''
            text = raw.decode('utf-8', 'replace') if isinstance(raw, bytes) else str(raw)
            blocks = [email.message_from_string(b) for b in re.split(r'\n\s*\n', text) if b.strip()]
        for b in blocks:
            action = (b.get('Action') or '').strip().lower()
            rcpt = (b.get('Final-Recipient') or b.get('Original-Recipient') or '')
            status = (b.get('Status') or '').strip()
            diag = re.sub(r'\s+', ' ', b.get('Diagnostic-Code') or '').strip()
            m = re.search(r'([A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,})', rcpt)
            if action == 'failed' and m and re.match(r'^\d\.\d+\.\d+$', status):
                addr = m.group(1).lower()
                # письмо ушло на адрес с мусором после домена (gmail.com_, «mail.ru »): отказ относится
                # к испорченному адресу, а не к правильному — правильный не запрещаем
                raw_rcpt = rcpt.split(';', 1)[-1].strip().strip('<>').lower()
                named = re.search(r'name=(\S+?)\s+type=', diag)
                if (raw_rcpt and raw_rcpt != addr) or (named and named.group(1).lower().rstrip('.') != addr.split('@')[1]):
                    continue
                res.append((addr, status, diag))
    return res


def _part_text(part):
    """Текст части письма (в т.ч. message/* — email разбирает их как вложенные письма)."""
    pl = part.get_payload()
    if isinstance(pl, list):
        return '\n'.join(m.as_string() if hasattr(m, 'as_string') else str(m) for m in pl)
    raw = part.get_payload(decode=True)
    return raw.decode('utf-8', 'replace') if isinstance(raw, bytes) else str(pl or '')


def tag_email(text):
    """Адрес из метки отписки Битрикса: tag=sender.<base64(json)>[.<подпись>]."""
    text = re.sub(r'=\r?\n', '', text)  # мягкие переносы quoted-printable
    for m in re.finditer(r'[?&;]tag=([A-Za-z0-9._%+/=\-]+)', text):
        for b in urllib.parse.unquote(m.group(1)).split('.')[1:]:
            try:
                data = json.loads(base64.b64decode(b + '=' * (-len(b) % 4)).decode())
            except Exception:
                continue
            e = str((data or {}).get('EMAIL') or '').strip().lower() if isinstance(data, dict) else ''
            if EMAIL_OK.match(e):
                return e
    return None


def fbl_complaint(msg):
    """(адрес, выпуск, источник адреса) из отчёта FBL (ARF) на наше письмо, иначе None."""
    if msg.get_content_type() != 'multipart/report' or 'feedback-report' not in (msg.get('Content-Type') or '').lower():
        return None
    fields, orig = '', ''
    for part in msg.walk():
        ct = part.get_content_type()
        if ct == 'message/feedback-report':
            fields = _part_text(part)
        elif ct in ('message/rfc822', 'text/rfc822-headers') and not orig:
            orig = _part_text(part)
    if not orig or 'hottour@hottour.com' not in orig.lower():
        return None  # не наше письмо
    if fields and re.search(r'^Feedback-Type:', fields, re.I | re.M) and not re.search(r'^Feedback-Type:\s*abuse', fields, re.I | re.M):
        return None
    mt = re.search(r'^X-Mailru-Msgtype:\s*(\S+)', orig, re.I | re.M)
    posting = mt.group(1) if mt else ''
    e = tag_email(orig)
    if e:
        return e, posting, 'метка отписки'
    for rx, src in ((r'^Original-Rcpt-To:\s*<?([^>\s]+)', 'Original-Rcpt-To'), (r'^Removal-Recipient:\s*<?([^>\s]+)', 'Removal-Recipient')):
        m = re.search(rx, fields, re.I | re.M)
        if m and EMAIL_OK.match(m.group(1).lower()):
            return m.group(1).lower(), posting, src
    hdr = re.split(r'\r?\n\r?\n', orig, 1)[0]
    m = re.search(r'^To:.*?([A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,})', hdr, re.I | re.M)
    if m and not m.group(1).lower().endswith('@hottour.com'):
        return m.group(1).lower(), posting, 'To'
    return None


def process_fbl(box, key, state):
    """«Входящие»: новые письма по UID (без пометки «прочитано»); отчёты FBL → kind=complaint."""
    typ, _ = box.select('INBOX', readonly=True)
    if typ != 'OK':
        log('fbl ERROR: INBOX не открывается')
        return state
    validity = box.response('UIDVALIDITY')[1][0].decode()
    if state.get('inbox_uidvalidity') != validity:  # первый запуск — только письма с 29.11.2026 (FBL включён тогда)
        typ, data = box.uid('search', None, 'SINCE', '29-Nov-2026')
        since = [int(u) for u in (data[0] or b'').split()]
        if since:
            start = min(since) - 1
        else:
            typ, data = box.uid('search', None, 'ALL')
            ids = [int(u) for u in (data[0] or b'').split()]
            start = max(ids) if ids else 0
        state['inbox_uidvalidity'], state['inbox_last_uid'] = validity, start
    last = int(state.get('inbox_last_uid', 0))
    typ, data = box.uid('search', None, f'UID {last + 1}:*')
    uids = [int(u) for u in (data[0] or b'').split() if int(u) > last][:IMAP_PER_RUN]
    for uid in uids:
        typ, parts = box.uid('fetch', str(uid), '(BODY.PEEK[HEADER.FIELDS (CONTENT-TYPE)])')
        head = next((p[1] for p in parts if isinstance(p, tuple)), b'').decode('utf-8', 'replace').lower()
        if 'feedback-report' in head:
            typ, parts = box.uid('fetch', str(uid), '(BODY.PEEK[])')
            raw = next((p[1] for p in parts if isinstance(p, tuple)), b'')
            res = fbl_complaint(email.message_from_bytes(raw, policy=email.policy.compat32))
            if res:
                addr, posting, src = res
                note = f'FBL Mail.ru{", " + posting if posting else ""}'
                ok = post(key, addr, f'Жалоба «Это спам» ({note})', 'complaint')
                log(f'fbl {"complaint" if ok else "FAILED"} {addr} (адрес: {src}; {note})')
            else:
                log(f'fbl skip uid {uid}: отчёт не про наше письмо или без адреса')
        state['inbox_last_uid'] = uid
    return state


def process_imap(key):
    """Папка Bounces ящика hottour@ (туда владелец перекладывает письма о недоставке).
    Читает новые письма по UID без пометки «прочитано» (BODY.PEEK), отказы — по тем же правилам,
    что журнал Postfix: «адреса нет» → bounce, Microsoft 365 Access denied → fired; блокировки,
    «ящик полон», временные — только в журнал."""
    cfg = imap_settings()
    if not cfg.get('host') or not cfg.get('password'):
        return 0
    folder = cfg.get('folder') or IMAP_FOLDER
    state = json.load(open(IMAP_STATE)) if os.path.exists(IMAP_STATE) else {}
    if time.time() < float(state.get('backoff_until', 0)):
        return 0  # Яндекс отклонил вход — пауза, чтобы частые попытки не продлевали блокировку
    box = imaplib.IMAP4_SSL(cfg['host'], cfg['port'] or 993, timeout=60)
    try:
        try:
            box.login(cfg['user'], cfg['password'])
        except imaplib.IMAP4.error as e:
            if 'AUTHENTICATIONFAILED' in str(e):
                fails = int(state.get('auth_fails', 0)) + 1
                state.update({'auth_fails': fails, 'backoff_until': time.time() + 3600})
                json.dump(state, open(IMAP_STATE, 'w'))
                if fails == 3:
                    notify('Рассылка: ящик hottour@ не пускает по IMAP',
                           'Яндекс отклоняет вход по IMAP в hottour@hottour.com (пароль приложения из Mautic).\n'
                           'Письма о недоставке (папка Bounces) и отчёты о жалобах (FBL Mail.ru) не разбираются.\n'
                           'Проверьте пароль приложения и доступ по IMAP в настройках ящика.\nОтвет: ' + str(e)[:300])
            raise
        if state.pop('auth_fails', None):
            state.pop('backoff_until', None)
        typ, _ = box.select('"' + folder + '"', readonly=True)
        if typ != 'OK':
            log(f'imap ERROR: папка {folder} не открывается')
            return 0
        validity = box.response('UIDVALIDITY')[1][0].decode()
        last = int(state.get('last_uid', 0)) if state.get('uidvalidity') == validity else 0
        typ, data = box.uid('search', None, f'UID {last + 1}:*')
        uids = [int(u) for u in (data[0] or b'').split() if int(u) > last][:IMAP_PER_RUN]
        n = 0
        for uid in uids:
            typ, parts = box.uid('fetch', str(uid), '(BODY.PEEK[])')
            raw = next((p[1] for p in parts if isinstance(p, tuple)), b'')
            msg = email.message_from_bytes(raw, policy=email.policy.compat32)
            for addr, dsn, diag in dsn_failures(msg):
                if addr.endswith('@hottour.com'):
                    continue
                if is_full(dsn, diag):
                    ok = post(key, addr, f'Ящик Bounces {dsn}: {diag}', 'full')
                    log(f'imap {"full" if ok else "FAILED"} {dsn} {addr}: {diag[:150]}')
                    continue
                fired = is_fired(dsn, diag)
                if not fired and not is_hard(dsn, diag):
                    log(f'imap skip {dsn} {addr}: {diag[:150]}')
                    continue
                ok = post(key, addr, f'Ящик Bounces {dsn}: {diag}', 'fired' if fired else 'bounce')
                log(f'imap {("fired" if fired else "bounce") if ok else "FAILED"} {dsn} {addr}: {diag[:150]}')
                n += ok
            last = uid
            state.update({'uidvalidity': validity, 'last_uid': last})
            json.dump(state, open(IMAP_STATE, 'w'))
        try:
            state = process_fbl(box, key, state)
            json.dump(state, open(IMAP_STATE, 'w'))
        except Exception as e:
            log(f'fbl ERROR: {e}')
        return n
    finally:
        try:
            box.logout()
        except Exception:
            pass


def main():
    key = open(KEYFILE, encoding='utf-8').read().strip()
    if '--reprocess-skips' in sys.argv:
        return reprocess_skips(key)
    if '--rebuild-stats' in sys.argv:
        return rebuild_stats()
    if '--imap-only' in sys.argv:
        print('imap disabled addresses:', process_imap(key))
        return 0
    if '--stoplist-only' in sys.argv:
        print('stoplist rc:', sync_stoplist(force=True))
        return 0
    if '--mailru-only' in sys.argv:
        r = fetch_mailru(force=True)
        print(json.dumps({'error': r['error'], 'days': len(r['days']), 'postings': r['postings']}, ensure_ascii=False))
        return 0
    if '--spamhaus-only' in sys.argv:
        check_spamhaus(force=True, verbose=True)
        return 0
    if '--ipcheck-only' in sys.argv:
        check_ip_blocks(force=True, verbose=True)
        return 0
    if '--purge-only' in sys.argv:
        print('purged:', purge_postfix_dnc())
        return 0
    os.makedirs(os.path.dirname(STATE), exist_ok=True)
    state = json.load(open(STATE)) if os.path.exists(STATE) else None
    st = os.stat(LOG)

    if state is None:  # первый запуск: начинаем с конца, старое не разбираем
        json.dump({'inode': st.st_ino, 'offset': st.st_size}, open(STATE, 'w'))
        log('start at end of maillog')
        return

    lines = []
    if state['inode'] == st.st_ino and state['offset'] > st.st_size:
        # журнал повернули копированием: копия ушла в ROTATED, сам файл обрезан, inode прежний (31.12.2026)
        if os.path.exists(ROTATED):
            # журнал ДОПИСАН к ROTATED, смещение там другое: ищем последнюю разобранную строку (01.01.2027 —
            # по смещению часть строк прочлась дважды и доставка за 31.12 удвоилась)
            old = read_after(ROTATED, state.get('tail', ''))
            if old is None:
                log('rotate: последняя разобранная строка не найдена — проверьте --rebuild-stats')
            lines += old or []
        state = {'inode': st.st_ino, 'offset': 0, 'tail': state.get('tail', '')}
    elif state['inode'] != st.st_ino:
        # журнал повернули: дочитать старый файл (если это он) и начать новый с нуля
        if os.path.exists(ROTATED) and os.stat(ROTATED).st_ino == state['inode']:
            old, _ = read_from(ROTATED, state['offset'])
            lines += old
        state = {'inode': st.st_ino, 'offset': 0}

    new, offset = read_from(LOG, state['offset'])
    lines += new

    sent = 0
    held_now = held_emails()
    for line in lines:
        mf = ANY.search(line)
        if mf and mf.group(4) in ('deferred', 'bounced') and is_full(mf.group(3), mf.group(5)):
            addr = mf.group(2).lower()
            if addr not in held_now:
                try:
                    ok = post(key, addr, f'Postfix {mf.group(3)}: {mf.group(5)}', 'full')
                    log(f'{"full" if ok else "FAILED"} {mf.group(3)} {addr}: {mf.group(5)[:160]}')
                    held_now.add(addr)
                except Exception as e:
                    log(f'ERROR {addr}: {e}')
                    return 1
            continue
        m = LINE.search(line)
        if not m:
            continue
        email, dsn, _, reason = m.groups()
        fired = is_fired(dsn, reason)
        if not fired and not is_hard(dsn, reason):
            log(f'skip {dsn} {email}: {reason[:160]}')
            continue
        try:
            ok = post(key, email.lower(), f'Postfix {dsn}: {reason}', 'fired' if fired else 'bounce')
            log(f'{("fired" if fired else "bounce") if ok else "FAILED"} {dsn} {email}: {reason[:160]}')
            sent += ok
        except Exception as e:  # Mautic недоступен — повторим в следующий раз с того же места
            log(f'ERROR {email}: {e}')
            return 1

    try:
        stats = stats_load()
        stats_add(stats, lines)
        stats_save(stats)
    except Exception as e:  # статистика не должна мешать отключению адресов
        log(f'stats ERROR: {e}')

    tail = new[-1] if new else state.get('tail', '')
    json.dump({'inode': st.st_ino, 'offset': offset, 'tail': tail}, open(STATE, 'w'))

    try:
        purge_postfix_dnc()
    except Exception as e:  # чистка очереди не должна мешать отключению адресов
        log(f'purge ERROR: {e}')
    try:
        process_imap(key)
    except Exception as e:
        log(f'imap ERROR: {e}')
    try:
        sync_stoplist()
    except Exception as e:
        log(f'stoplist ERROR: {e}')
    try:
        check_ip_blocks()
    except Exception as e:
        log(f'ipcheck ERROR: {e}')
    try:
        check_spamhaus()
    except Exception as e:
        log(f'spamhaus ERROR: {e}')
    try:
        fetch_mailru()
    except Exception as e:
        log(f'mailru ERROR: {e}')
    return 0


IP_STATE = '/var/lib/hottour-bounces/ipblocks.json'
MASS_IP = '185.111.105.50'
NOTIFY_TO = 'hottour@hottour.com'
# MX, где 29.11.2026 видели блокировку (отказ уже в приветствии); проверяем по очереди до первого ответа
IP_CHECKS = [
    ('Proofpoint', ['mxa-00234701.gslb.pphosted.com', 'mxa-0019ad02.gslb.pphosted.com', 'mxb-00120b03.gslb.pphosted.com']),
    ('Cisco (iphmx)', ['mx1.hc2860-13.iphmx.com', 'mx2.hc2860-13.iphmx.com']),
    ('Talos (eurochem.ru)', ['smtp1.eurochem.ru']),
]


def smtp_greeting(host):
    s = socket.create_connection((host, 25), timeout=20, source_address=(MASS_IP, 0))
    try:
        s.settimeout(20)
        data = b''
        while True:  # многострочный ответ: «554-…» … «554 …»
            chunk = s.recv(1024)
            if not chunk:
                break
            data += chunk
            last = data.decode('utf-8', 'replace').strip().splitlines()[-1:]
            if last and re.match(r'^\d{3} ', last[0]):
                break
        try:
            s.sendall(b'QUIT\r\n')
        except OSError:
            pass
        return re.sub(r'\s+', ' ', data.decode('utf-8', 'replace')).strip()
    finally:
        s.close()


def notify(subject, text):
    subject = email.header.Header(subject, 'utf-8').encode()
    msg = (f'From: hottour@hottour.com\nTo: {NOTIFY_TO}\nSubject: {subject}\n'
           'Content-Type: text/plain; charset=utf-8\nContent-Transfer-Encoding: 8bit\n\n' + text + '\n')
    subprocess.run(['/usr/sbin/sendmail', '-f', 'hottour@hottour.com', NOTIFY_TO], input=msg.encode(), timeout=60)


SPAMHAUS_STATE = '/var/lib/hottour-bounces/spamhaus.json'
SPAMHAUS_ZONE = 'zen.spamhaus.org'
SPAMHAUS_NS = ['a.gns.spamhaus.org', 'b.gns.spamhaus.org', 'c.gns.spamhaus.org', 'd.gns.spamhaus.org', 'e.gns.spamhaus.org']
SPAMHAUS_EVERY = 30 * 86400


def spamhaus_direct(ip):
    """Прямой DNS-запрос A <ip>.zen.spamhaus.org к серверам Spamhaus → ('clean'|'listed'|'unknown', [коды])."""
    import random
    import struct
    qname = '.'.join(reversed(ip.split('.'))) + '.' + SPAMHAUS_ZONE
    qid = random.randint(0, 65535)
    packet = struct.pack('>HHHHHH', qid, 0, 1, 0, 0, 0)  # без рекурсии
    packet += b''.join(bytes([len(x)]) + x.encode() for x in qname.split('.')) + b'\0' + struct.pack('>HH', 1, 1)
    for ns in SPAMHAUS_NS:
        try:
            addr = socket.gethostbyname(ns)
            with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as sock:
                sock.settimeout(5)
                sock.sendto(packet, (addr, 53))
                data = sock.recv(4096)
        except Exception:
            continue
        rid, flags, qd, an = struct.unpack('>HHHH', data[:8])
        if rid != qid:
            continue
        rcode = flags & 0xF
        if rcode == 3:  # NXDOMAIN — не в списке
            return 'clean', []
        if rcode != 0:
            continue
        pos = 12
        for _ in range(qd):
            while data[pos] != 0:
                pos += data[pos] + 1
            pos += 5
        codes = []
        for _ in range(an):
            if data[pos] & 0xC0 == 0xC0:
                pos += 2
            else:
                while data[pos] != 0:
                    pos += data[pos] + 1
                pos += 1
            rtype, _cls, _ttl, rdlen = struct.unpack('>HHIH', data[pos:pos + 10])
            pos += 10
            if rtype == 1 and rdlen == 4:
                codes.append('.'.join(str(b) for b in data[pos:pos + 4]))
            pos += rdlen
        if not codes:
            return 'clean', []
        if all(c.startswith('127.255.255.') for c in codes):
            continue  # отказ этому серверу — следующий
        return 'listed', [c for c in codes if c.startswith('127.')]
    return 'unknown', []


SPAMHAUS_CODES = {'127.0.0.2': 'SBL', '127.0.0.3': 'SBL CSS', '127.0.0.4': 'XBL', '127.0.0.9': 'SBL DROP',
                  '127.0.0.10': 'PBL (провайдер)', '127.0.0.11': 'PBL (Spamhaus)'}


# Пауза рассылки: файл есть — cron.sh не запускает messenger:consume, письма ждут в очереди Mautic.
# kind=auto-spamhaus ставит и снимает этот скрипт; ручную паузу (любой другой kind) скрипт не трогает.
PAUSE_FILE = os.path.join(os.path.dirname(STATS), 'hottour-pause.json')


def get_pause():
    try:
        return json.load(open(PAUSE_FILE, encoding='utf-8'))
    except (OSError, ValueError):
        return None


def set_pause(kind, reason):
    tmp = PAUSE_FILE + '.tmp'
    with open(tmp, 'w', encoding='utf-8') as f:
        json.dump({'kind': kind, 'reason': reason, 'since': time.strftime('%Y-%m-%d %H:%M')}, f, ensure_ascii=False)
    owner = os.stat(os.path.dirname(PAUSE_FILE))
    os.chown(tmp, owner.st_uid, owner.st_gid)
    os.chmod(tmp, 0o644)
    os.replace(tmp, PAUSE_FILE)
    log(f'PAUSE {kind}: {reason}')


def clear_pause():
    if os.path.exists(PAUSE_FILE):
        os.remove(PAUSE_FILE)
        log('PAUSE снята')


def check_spamhaus(force=False, verbose=False):
    """Раз в 30 дней (в списке — каждый запуск, ошибка — через сутки): IP рассылки в Spamhaus ZEN.
    В списке — автопауза рассылки (PAUSE_FILE, kind=auto-spamhaus), вышел — пауза снимается."""
    st = json.load(open(SPAMHAUS_STATE)) if os.path.exists(SPAMHAUS_STATE) else {}
    every = {'listed': 0, 'unknown': 86400}.get(st.get('status'), SPAMHAUS_EVERY)
    if not force and time.time() - float(st.get('_at', 0)) < every:
        return st
    status, codes = spamhaus_direct(MASS_IP)
    now = time.strftime('%d.%m.%Y %H:%M')
    names = ', '.join(f'{c} {SPAMHAUS_CODES.get(c, "")}'.strip() for c in codes)
    if verbose:
        print(f'Spamhaus ZEN {MASS_IP}: {status} {names}')
    old = st.get('status')
    pause = get_pause()
    paused_now = False
    if status == 'listed' and not pause:
        set_pause('auto-spamhaus', f'IP {MASS_IP} в Spamhaus ZEN: {names}. Отправка остановлена до выхода из списка.')
        paused_now = True
    elif status == 'clean' and pause and pause.get('kind') == 'auto-spamhaus':
        clear_pause()
        if old != 'listed':  # пауза осталась от прошлого раза, а статус уже чистый — сообщить отдельно
            notify('Рассылка возобновлена',f'{now}: IP {MASS_IP} не в Spamhaus — автопауза снята, очередь писем снова уходит.')
    if status != 'unknown' and status != old:
        log(f'spamhaus {old or "—"} → {status} {names}')
        if status == 'listed':
            state_text = ('Рассылка поставлена на паузу: письма ждут в очереди Mautic и уйдут сами после выхода из списка.'
                          if paused_now or (pause and pause.get('kind') == 'auto-spamhaus')
                          else f'Рассылка уже на паузе ({pause.get("kind")}), её скрипт не трогает.')
            notify(f'IP рассылки {MASS_IP} в Spamhaus — рассылка на паузе',
                   f'{now}: Spamhaus ZEN отвечает для {MASS_IP}: {names}.\n'
                   f'Многие получатели будут отклонять письма рассылки mail.hottour.com.\n{state_text}\n'
                   f'Проверить и подать заявку на удаление: https://check.spamhaus.org/ (IP {MASS_IP}).')
        elif old == 'listed':
            resumed = bool(pause and pause.get('kind') == 'auto-spamhaus')
            notify(f'IP рассылки {MASS_IP} вышел из Spamhaus' + (' — рассылка возобновлена' if resumed else ''),
                   f'{now}: Spamhaus ZEN больше не перечисляет {MASS_IP}.\n'
                   + ('Автопауза снята, очередь писем снова уходит.' if pause and pause.get('kind') == 'auto-spamhaus'
                      else 'Ручная пауза (если стоит) остаётся.'))
    elif status == 'unknown':
        log('spamhaus: не удалось проверить (серверы Spamhaus не ответили) — повтор через сутки')
    st.update({'_at': time.time(), 'checked': now, 'codes': codes})
    if status != 'unknown' or not old:
        st['status'] = status
    json.dump(st, open(SPAMHAUS_STATE, 'w'), ensure_ascii=False, indent=1)
    return st


def check_ip_blocks(force=False, verbose=False):
    """Раз в час: пускают ли Proofpoint/Cisco/Talos IP рассылки; при смене состояния — журнал и письмо."""
    state = json.load(open(IP_STATE)) if os.path.exists(IP_STATE) else {}
    if not force and time.time() - state.get('_at', 0) < 3600:
        return None
    state['_at'] = time.time()
    now = time.strftime('%d.%m.%Y %H:%M')
    for name, hosts in IP_CHECKS:
        text = None
        for h in hosts:
            try:
                text = h + ': ' + smtp_greeting(h)
                break
            except OSError as e:
                text = text or f'{h}: нет связи ({e})'
        code = re.search(r': (\d{3})', text or '')
        status = 'ok' if code and code.group(1) == '220' else 'blocked' if code and code.group(1).startswith('5') else 'unknown'
        if verbose:
            print(f'{name}: {status} | {text[:200]}')
        old = state.get(name, {})
        if status == 'unknown':
            continue  # нет связи / непонятный ответ — состояние не меняем
        if old.get('status') != status:
            state[name] = {'status': status, 'since': now, 'text': text[:300]}
            log(f'ipcheck {name}: {old.get("status", "—")} → {status} | {text[:200]}')
            if old.get('status') and status == 'ok':
                notify(f'{name} снял блокировку IP рассылки {MASS_IP}',
                       f'{now}: {name} снова принимает почту с {MASS_IP} (рассылки mail.hottour.com).\n'
                       f'Ответ сервера: {text}\n\nПисьма из очереди на этих получателей уйдут при следующей попытке.')
            elif old.get('status') == 'ok' and status == 'blocked':
                notify(f'{name} снова блокирует IP рассылки {MASS_IP}',
                       f'{now}: {name} отказывает {MASS_IP}.\nОтвет сервера: {text}')
        else:
            old['checked'] = now
    json.dump(state, open(IP_STATE, 'w'), ensure_ascii=False, indent=1)
    return state


MAILRU_TOKENS = '/etc/hottour-mailru-postmaster.json'
MAILRU_OUT = '/var/www/vhosts/hottour.com/mail.hottour.com/mautic/var/hottour-mailru.json'
MAILRU_DOMAIN = 'hottour.com'
MAILRU_MSGTYPES = '/var/www/vhosts/hottour.com/mail.hottour.com/mautic/var/hottour-msgtypes.json'
MAILRU_FIELDS = ('messages_sent', 'delivered', 'read', 'deleted_read', 'deleted_unread', 'spam', 'probably_spam', 'complaints')


def mailru_token():
    t = json.load(open(MAILRU_TOKENS))
    if time.time() < float(t.get('expires_at', 0)) - 600:
        return t['access_token']
    body = urllib.parse.urlencode({'client_id': t.get('client_id', 'postmaster_api_client'),
                                   'grant_type': 'refresh_token', 'refresh_token': t['refresh_token']}).encode()
    with urllib.request.urlopen(urllib.request.Request('https://o2.mail.ru/token', data=body, method='POST'), timeout=30) as r:
        new = json.loads(r.read().decode())
    if not new.get('access_token'):
        raise RuntimeError('o2.mail.ru не выдал токен: ' + json.dumps(new)[:200])
    t['access_token'] = new['access_token']
    t['refresh_token'] = new.get('refresh_token') or t['refresh_token']
    t['expires_at'] = time.time() + int(new.get('expires_in', 3600))
    tmp = MAILRU_TOKENS + '.tmp'
    with open(os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600), 'w') as f:
        json.dump(t, f)
    os.replace(tmp, MAILRU_TOKENS)
    return t['access_token']


def mailru_get(path, params):
    url = 'https://postmaster.mail.ru/ext-api/' + path + '/?' + urllib.parse.urlencode(params)
    req = urllib.request.Request(url, headers={'Bearer': mailru_token()})
    with urllib.request.urlopen(req, timeout=60) as r:
        data = json.loads(r.read().decode())
    if not data.get('ok'):
        raise RuntimeError(f'{path}: ' + json.dumps(data)[:200])
    return data.get('data') or []


def mailru_row(d):
    return {k: int(d.get(k) or 0) for k in MAILRU_FIELDS}


def fetch_mailru(force=False):
    """Раз в час: статистика Постмастера Mail.ru → mautic/var/hottour-mailru.json."""
    old = {}
    if os.path.exists(MAILRU_OUT):
        try:
            old = json.load(open(MAILRU_OUT, encoding='utf-8'))
        except ValueError:
            old = {}
    if not force and time.time() - float(old.get('_at', 0)) < 3600:
        return None
    out = {'_at': time.time(), 'updated': time.strftime('%Y-%m-%d %H:%M:%S'), 'days': {}, 'postings': old.get('postings', {}), 'error': None,
           'connected': os.path.exists(MAILRU_TOKENS)}
    try:
        if not out['connected']:  # домен ещё не подключён к Постмастеру — это не сбой
            raise FileNotFoundError
        frm = time.strftime('%Y-%m-%d', time.localtime(time.time() - 60 * 86400))
        to = time.strftime('%Y-%m-%d')
        for dom in mailru_get('stat-list-detailed', {'domain': MAILRU_DOMAIN, 'date_from': frm, 'date_to': to}):
            for d in dom.get('data', []):
                out['days'][d['date']] = mailru_row(d)
        # выпуски: номера (заголовок X-Mailru-Msgtype: hottourP<n>) пишет мост Mautic при постановке письма в очередь
        try:
            seen = json.load(open(MAILRU_MSGTYPES, encoding='utf-8'))
        except (OSError, ValueError):
            seen = {}
        for pid in sorted(int(k) for k in seen)[-30:]:
            rows = mailru_get('stat-list-detailed', {'domain': MAILRU_DOMAIN, 'date_from': frm, 'date_to': to, 'msgtype': f'hottourP{pid}'})
            tot = {k: 0 for k in MAILRU_FIELDS}
            for dom in rows:
                for d in dom.get('data', []):
                    for k, v in mailru_row(d).items():
                        tot[k] += v
            if tot['messages_sent']:
                out['postings'][str(pid)] = tot
    except FileNotFoundError:
        out['days'] = old.get('days', {})
    except Exception as e:
        out['error'] = str(e)[:300]
        out['days'] = out['days'] or old.get('days', {})
        log(f'mailru ERROR: {e}')
    tmp = MAILRU_OUT + '.tmp'
    with open(tmp, 'w', encoding='utf-8') as f:
        json.dump(out, f, ensure_ascii=False)
    owner = os.stat(os.path.dirname(MAILRU_OUT))
    os.chown(tmp, owner.st_uid, owner.st_gid)
    os.chmod(tmp, 0o640)
    os.replace(tmp, MAILRU_OUT)
    return out




SYNC_STATE = '/var/lib/hottour-bounces/stoplist.json'
CRON_SH = '/var/www/vhosts/hottour.com/mail.hottour.com/mautic/cron.sh'


def sync_stoplist(force=False):
    """Раз в 30 минут: стоп-лист Маркетинга Битрикса → запреты в Mautic (команда hottour:sync-stoplist, от hottour.com)."""
    last = json.load(open(SYNC_STATE)).get('at', 0) if os.path.exists(SYNC_STATE) else 0
    if not force and time.time() - last < 1800:
        return None
    r = subprocess.run(['runuser', '-u', 'hottour.com', '--', 'bash', CRON_SH, 'hottour:sync-stoplist'],
                       capture_output=True, text=True, timeout=600)
    json.dump({'at': time.time(), 'rc': r.returncode}, open(SYNC_STATE, 'w'))
    if r.returncode:
        log(f'stoplist rc={r.returncode} {(r.stderr or "")[:200]}')
    return r.returncode


if __name__ == '__main__':
    sys.exit(main() or 0)
