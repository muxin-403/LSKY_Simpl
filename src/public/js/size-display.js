(function () {
    'use strict';

    const units = ['KB', 'MB', 'GB', 'TB'];
    const storageKey = 'lsky.size-display-unit';
    const selector = '[data-size-bytes]';
    let unit = 'MB';
    try {
        const saved = localStorage.getItem(storageKey);
        if (units.includes(saved)) unit = saved;
    } catch (_) {}

    const normalize = (bytes, quota) => {
        const value = Number(bytes);
        return quota && value === -1024 ? -1024 : (Number.isFinite(value) ? Math.max(0, value) : 0);
    };
    const numberText = (bytes) => (bytes / Math.pow(1024, units.indexOf(unit) + 1)).toFixed(2);
    const utils = window.utils = window.utils || {};
    utils.sizeDisplay = function (bytes, quota = false) {
        const value = normalize(bytes, quota);
        const text = quota && value === -1024 ? '无限制' : numberText(value) + ' ' + unit;
        return '<span data-size-bytes="' + value + '" data-size-quota="' + (quota ? '1' : '0') + '">' + text + '</span>';
    };

    function render(element) {
        const quota = element.getAttribute('data-size-quota') === '1';
        const bytes = normalize(element.getAttribute('data-size-bytes'), quota);
        element.classList.add('ls-size-display');
        if (quota && bytes === -1024) {
            if (element.textContent !== '无限制' || element.children.length) element.textContent = '无限制';
            return;
        }
        let value = element.querySelector('[data-size-value]');
        let select = element.querySelector('[data-size-unit]');
        if (!value || !select) {
            value = document.createElement('span');
            value.setAttribute('data-size-value', '');
            select = document.createElement('select');
            select.setAttribute('data-size-unit', '');
            select.setAttribute('aria-label', '容量显示单位');
            select.title = '切换所有容量的显示单位';
            ['click', 'pointerdown', 'mousedown', 'touchstart', 'keydown'].forEach(function (name) {
                select.addEventListener(name, function (event) { event.stopPropagation(); });
            });
            select.addEventListener('change', function (event) {
                event.stopPropagation();
                if (!units.includes(select.value)) return;
                unit = select.value;
                try { localStorage.setItem(storageKey, unit); } catch (_) {}
                sync();
            });
            const segment = element.closest('.ls-seg');
            if (segment && !segment.hasAttribute('tabindex')) segment.tabIndex = 0;
            units.forEach(function (name) {
                const option = document.createElement('option');
                option.value = option.textContent = name;
                select.appendChild(option);
            });
            element.replaceChildren(value, select);
        }
        const text = numberText(bytes);
        if (value.textContent !== text) value.textContent = text;
        if (select.value !== unit) select.value = unit;
    }

    function scan(root) {
        if (root.nodeType !== 1 && root.nodeType !== 9) return;
        if (root.matches && root.matches(selector)) render(root);
        root.querySelectorAll(selector).forEach(render);
    }
    function sync() {
        document.querySelectorAll(selector).forEach(render);
    }

    // 上传和删图仍走原来的进度更新，仅把其纯文本输出恢复成容量标记。
    if (typeof utils.setCapacityProgress === 'function') {
        const original = utils.setCapacityProgress;
        utils.setCapacityProgress = function () {
            const result = original.apply(this, arguments);
            const progress = document.getElementById('capacity-progress');
            if (progress) {
                const used = progress.querySelector('span.used');
                const total = progress.querySelector('span.total');
                if (used) used.innerHTML = utils.sizeDisplay(Number(progress.getAttribute('data-used-kb')) * 1024);
                if (total) total.innerHTML = utils.sizeDisplay(Number(progress.getAttribute('data-capacity-kb')) * 1024, true);
            }
            return result;
        };
    }

    function start() {
        const style = document.createElement('style');
        style.textContent = '.ls-size-display{display:inline-flex;align-items:center;flex-wrap:wrap;gap:4px;max-width:100%;vertical-align:baseline;white-space:normal;line-height:1.5}.ls-size-display [data-size-value]{min-width:0;overflow-wrap:anywhere}.ls-size-display [data-size-unit]{appearance:auto;background:var(--lsky-surface-2,transparent);color:inherit;border:1px solid var(--lsky-border,currentColor);border-radius:4px;padding:1px 2px;width:auto;min-width:48px;max-width:100%;height:auto;font-family:inherit;font-size:12px;font-weight:400;line-height:1.5;cursor:pointer;flex-shrink:0}.ls-size-display [data-size-unit]:focus-visible{outline:2px solid currentColor;outline-offset:2px}.ls-size-display [data-size-unit] option{background:var(--lsky-surface,#fff);color:var(--lsky-text,#222)}.ls-seg__tip:has(.ls-size-display){pointer-events:auto}.ls-seg__tip:has(.ls-size-display):before{content:"";position:absolute;left:0;right:0;top:100%;height:8px}.ls-seg:focus-within .ls-seg__tip{opacity:1;visibility:visible}.truncate:has(.ls-size-display){white-space:normal;overflow:visible;text-overflow:clip}';
        document.head.appendChild(style);
        scan(document);
        window.addEventListener('storage', function (event) {
            if (event.key !== storageKey) return;
            unit = units.includes(event.newValue) ? event.newValue : 'MB';
            sync();
        });
        new MutationObserver(function (records) {
            records.forEach(function (record) {
                if (record.type === 'attributes') render(record.target);
                else record.addedNodes.forEach(scan);
            });
        }).observe(document.body, {childList: true, subtree: true, attributes: true, attributeFilter: ['data-size-bytes', 'data-size-quota']});
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, {once: true});
    else start();
})();
