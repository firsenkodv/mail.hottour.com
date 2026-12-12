<?php

declare(strict_types=1);

namespace MauticPlugin\HottourBitrix24Bundle\EventListener;

use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\Event\CustomAssetsEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Замочек на полях паролей страницы «Конфигурация» (/s/config/edit).
 *
 * 29.11.2026 браузер при сохранении «Конфигурации» подставил в пароль входящего ящика hottour@ чужой пароль —
 * IMAP перестал пускать. Теперь все поля паролей формы конфигурации закрыты (только чтение — браузер их
 * не заполняет); изменить можно, нажав на замочек. Если поле осталось закрытым, при сохранении
 * в него возвращается исходное значение, что бы туда ни попало.
 */
final class PasswordLockSubscriber implements EventSubscriberInterface
{
    private const JS = <<<'JS'
(function () {
    function lock(input) {
        if (input.dataset.hottourLock) return;
        input.dataset.hottourLock = '1';
        input.dataset.hottourOrig = input.defaultValue; // значение из разметки сервера, не подставленное браузером
        input.readOnly = true;
        input.setAttribute('autocomplete', 'new-password');
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-default btn-sm hottour-pw-lock';
        btn.title = 'Поле закрыто от случайного изменения. Нажмите, чтобы изменить пароль';
        btn.innerHTML = '<i class="ri-lock-line"></i> Изменить';
        btn.addEventListener('click', function () {
            if (input.readOnly) {
                input.readOnly = false;
                input.dataset.hottourLock = 'open';
                btn.innerHTML = '<i class="ri-lock-unlock-line"></i> Закрыть';
                btn.title = 'Поле открыто. Нажмите, чтобы закрыть и вернуть прежнее значение';
                input.focus();
            } else {
                input.value = input.dataset.hottourOrig;
                input.readOnly = true;
                input.dataset.hottourLock = '1';
                btn.innerHTML = '<i class="ri-lock-line"></i> Изменить';
                btn.title = 'Поле закрыто от случайного изменения. Нажмите, чтобы изменить пароль';
            }
        });
        input.insertAdjacentElement('afterend', btn);
    }
    function scan() {
        document.querySelectorAll('form[name="config"] input[type="password"]').forEach(lock);
    }
    document.addEventListener('submit', function (e) {
        if (!e.target || e.target.name !== 'config') return;
        e.target.querySelectorAll('input[type="password"][data-hottour-lock="1"]').forEach(function (i) {
            i.value = i.dataset.hottourOrig; // закрытое поле — только прежнее значение
        });
    }, true);
    new MutationObserver(scan).observe(document.documentElement, {childList: true, subtree: true});
    document.addEventListener('DOMContentLoaded', scan);
    scan();
})();
JS;

    private const CSS = 'form[name="config"] input[type="password"][readonly]{background:var(--background-disabled,#f3f3f3);cursor:not-allowed}'
        .'.hottour-pw-lock{margin-top:4px}';

    public static function getSubscribedEvents(): array
    {
        return [CoreEvents::VIEW_INJECT_CUSTOM_ASSETS => ['injectAssets', 0]];
    }

    public function injectAssets(CustomAssetsEvent $event): void
    {
        $event->addScriptDeclaration(self::JS, 'bodyClose');
        $event->addStyleDeclaration(self::CSS);
    }
}
