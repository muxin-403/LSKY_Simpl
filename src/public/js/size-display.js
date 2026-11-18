(function () {
    'use strict';

    // Read-only sizes are text, never unit selectors. Quota editors use capacity-input.js.
    const selector = '[data-size-bytes]';
    const units = ['KB', 'MB', 'GB', 'TB'];
    const normalize = (bytes, quota) => {
        const value = Number(bytes);
        return quota && value === -1024 ? -1024 : (Number.isFinite(value) ? Math.max(0, value) : 0);
    };
    function format(bytes, quota) {
        const value = normalize(bytes, quota);
        if (quota && value === -1024) return '无限制';
        const index = value > 0 ? Math.max(0, Math.min(3, Math.floor(Math.log(value) / Math.log(1024)) - 1)) : 0;
        return (value / Math.pow(1024, index + 1)).toFixed(2) + ' ' + units[index];
    }
    const utils = window.utils = window.utils || {};
    utils.sizeDisplay = function (bytes, quota = false) {
        const value = normalize(bytes, quota);
        return '<span data-size-bytes="' + value + '" data-size-quota="' + (quota ? '1' : '0') + '">' + format(value, quota) + '</span>';
    };
    function render(element) {
        const text = format(element.getAttribute('data-size-bytes'), element.getAttribute('data-size-quota') === '1');
        if (element.textContent !== text || element.children.length) element.textContent = text;
    }
    function scan(root) {
        if (root.nodeType !== 1 && root.nodeType !== 9) return;
        if (root.matches && root.matches(selector)) render(root);
        root.querySelectorAll(selector).forEach(render);
    }
    // Preserve upload/delete progress behavior and unlimited quota labels.
    if (typeof utils.setCapacityProgress === 'function') {
        const original = utils.setCapacityProgress;
        utils.setCapacityProgress = function () {
            const result = original.apply(this, arguments);
            const progress = document.getElementById('capacity-progress');
            if (progress) {
                const used = progress.querySelector('span.used');
                const total = progress.querySelector('span.total');
                if (used) used.textContent = format(Number(progress.getAttribute('data-used-kb')) * 1024, false);
                if (total) total.textContent = format(Number(progress.getAttribute('data-capacity-kb')) * 1024, true);
            }
            return result;
        };
    }
    function start() {
        scan(document);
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
