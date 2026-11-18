import assert from 'node:assert/strict';
import fs from 'node:fs';
import { JSDOM } from 'jsdom';

const source = fs.readFileSync(new URL('../src/public/js/capacity-input.js', import.meta.url), 'utf8');
const dom = new JSDOM(`<form><div data-capacity-input><input type="hidden" name="capacity" value="10485760.00" data-capacity-kb><input type="number" min="0" step="any" required data-capacity-value><select data-capacity-unit>${['KB','MB','GB','TB','unlimited'].map(u => `<option value="${u}">${u}</option>`).join('')}</select></div></form>`, { runScripts: 'outside-only' });
const { window } = dom;
window.eval(source);
const input = window.document.querySelector('[data-capacity-value]');
const hidden = window.document.querySelector('[data-capacity-kb]');
const select = window.document.querySelector('select');
function change(unit) { select.value = unit; select.dispatchEvent(new window.Event('change')); }
function enter(value) { input.value = value; input.dispatchEvent(new window.Event('input')); }
assert.equal(select.value, 'GB');
assert.equal(input.value, '10');
for (let i = 0; i < 20; i++) {
    change('TB'); assert.equal(input.valueAsNumber, 10 / 1024);
    change('KB'); assert.equal(input.valueAsNumber, 10485760);
    change('GB'); assert.equal(hidden.value, '10485760');
}
enter('1.5'); assert.equal(hidden.value, '1572864');
change('MB'); assert.equal(input.value, '1536');
change('unlimited'); assert.equal(hidden.value, '-1'); assert(input.disabled);
assert.equal(new window.FormData(window.document.querySelector('form')).get('capacity'), '-1');
change('GB'); assert.equal(input.value, '1.5'); assert(!input.disabled);
enter('0'); assert.equal(hidden.value, '0');
enter('-2'); assert.equal(hidden.value, ''); assert(!input.checkValidity());
enter(''); assert.equal(hidden.value, ''); assert(!input.checkValidity());
change('GB'); assert.equal(input.value, '0');
enter('0.00000095367431640625'); change('KB'); assert.equal(input.valueAsNumber, 1);
assert.equal(hidden.value, '1');
console.log('Capacity inputs: conversion, repeated switching, fractions, unlimited, zero and validation passed');
window.close();

const displayDom = new JSDOM('<span data-size-bytes="1048576"></span><span data-size-bytes="-1024" data-size-quota="1"></span>', { runScripts: 'outside-only', url: 'https://example.test' });
const page = displayDom.window;
page.eval(fs.readFileSync(new URL('../src/public/js/size-display.js', import.meta.url), 'utf8'));
page.document.dispatchEvent(new page.Event('DOMContentLoaded'));
assert.equal(page.document.querySelector('select'), null);
assert.equal(page.document.querySelector('[data-size-bytes]').textContent, '1.00 MB');
assert.equal(page.document.querySelector('[data-size-quota]').textContent, '无限制');
const dynamic = page.document.createElement('div');
dynamic.innerHTML = page.utils.sizeDisplay(1073741824);
page.document.body.appendChild(dynamic);
await new Promise(resolve => setTimeout(resolve, 0));
assert.equal(dynamic.textContent, '1.00 GB');
assert.equal(dynamic.querySelector('select'), null);
const size = dynamic.querySelector('[data-size-bytes]');
size.setAttribute('data-size-bytes', '2048');
await new Promise(resolve => setTimeout(resolve, 0));
assert.equal(dynamic.textContent, '2.00 KB');
page.localStorage.setItem('lsky.size-display-unit', 'TB');
page.dispatchEvent(new page.StorageEvent('storage', { key: 'lsky.size-display-unit', newValue: 'TB' }));
assert.equal(dynamic.textContent, '2.00 KB');
assert.equal(page.document.querySelector('select'), null);
assert(!page.utils.sizeDisplay(-1024).includes('无限制'));
console.log('Size displays: automatic units, no menus, dynamic updates and unlimited quota passed');
page.close();
