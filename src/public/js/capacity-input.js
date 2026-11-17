/* Capacity values are persisted in KB. -1 is the explicit unlimited quota. */
(function () {
    'use strict';
    const factors = { KB: 1, MB: 1024, GB: 1048576, TB: 1073741824 };
    document.querySelectorAll('[data-capacity-input]').forEach(root => {
        const hidden = root.querySelector('[data-capacity-kb]');
        const input = root.querySelector('[data-capacity-value]');
        const select = root.querySelector('[data-capacity-unit]');
        let kb = Number(hidden.value);
        let finiteKb = kb < 0 ? 0 : kb;
        const bestUnit = value => Object.keys(factors).reverse().find(unit => value >= factors[unit]) || 'KB';
        select.value = kb === -1 ? 'unlimited' : bestUnit(kb);
        function render() {
            const unlimited = select.value === 'unlimited';
            input.disabled = unlimited;
            input.required = !unlimited;
            input.value = unlimited ? '' : String(Number((kb / factors[select.value]).toPrecision(15)));
            input.placeholder = unlimited ? '无限制' : '请输入容量';
            hidden.value = String(kb);
        }
        input.addEventListener('input', () => {
            const value = input.valueAsNumber;
            kb = value * factors[select.value];
            const valid = input.value !== '' && Number.isFinite(kb) && kb >= 0 && kb <= 9999999999999999;
            input.setCustomValidity(valid ? '' : '请输入有效的非负容量，且不超过支持范围');
            hidden.value = valid ? String(kb) : '';
            if (valid) finiteKb = kb;
        });
        select.addEventListener('change', () => {
            if (!Number.isFinite(kb) || kb < -1) kb = finiteKb;
            if (select.value === 'unlimited') {
                if (kb >= 0 && Number.isFinite(kb)) finiteKb = kb;
                kb = -1;
            } else if (kb === -1) {
                kb = finiteKb;
            }
            input.setCustomValidity('');
            render();
        });
        render();
    });
})();
