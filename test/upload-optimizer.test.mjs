import assert from 'node:assert/strict';
import fs from 'node:fs';
import { JSDOM } from 'jsdom';

const source = fs.readFileSync(new URL('../src/public/js/upload-optimizer.js', import.meta.url), 'utf8');
const sourceMirror = fs.readFileSync(new URL('../src/resources/js/upload-optimizer.js', import.meta.url), 'utf8');
const workerSource = fs.readFileSync(new URL('../src/public/js/webp/webp-worker.js', import.meta.url), 'utf8');
const workerMirror = fs.readFileSync(new URL('../src/resources/js/webp-worker.js', import.meta.url), 'utf8');
const webpack = fs.readFileSync(new URL('../src/webpack.mix.js', import.meta.url), 'utf8');
const uploadView = fs.readFileSync(new URL('../src/resources/views/components/upload.blade.php', import.meta.url), 'utf8');

function flush() {
    return new Promise((resolve) => setTimeout(resolve, 0));
}

function harness({
    auto = true,
    decode = true,
    mobile = false,
    resultBytes = 100,
    heapBytes = 16 * 1024 * 1024,
    concurrency,
} = {}) {
    const concurrencyAttribute = concurrency === undefined ? '' : ` data-concurrency="${concurrency}"`;
    const dom = new JSDOM(`<!doctype html><script data-worker-url="/worker.js" data-suffixes="jpg,jpeg,png,bmp,webp"${concurrencyAttribute}></script>`, {
        runScripts: 'outside-only',
        url: 'https://example.test/',
    });
    const { window } = dom;
    const workers = [];
    class FakeWorker {
        constructor(url, options) {
            this.url = url;
            this.options = options;
            this.messages = [];
            this.terminated = false;
            workers.push(this);
            queueMicrotask(() => {
                if (!this.terminated) this.onmessage?.({ data: { type: 'ready', decode, simd: true } });
            });
        }

        postMessage(message) {
            this.messages.push(message);
            if (auto) queueMicrotask(() => this.respond(message));
        }

        respond(message, overrides = {}) {
            this.onmessage?.({
                data: {
                    type: 'result',
                    id: message.id,
                    ok: true,
                    buffer: new ArrayBuffer(resultBytes),
                    heapBytes,
                    ...overrides,
                },
            });
        }

        terminate() {
            this.terminated = true;
        }
    }
    window.matchMedia = () => ({ matches: mobile });
    window.Worker = FakeWorker;
    window.WebAssembly = globalThis.WebAssembly;
    const script = window.document.querySelector('script');
    Object.defineProperty(window.document, 'currentScript', { configurable: true, get: () => script });
    window.eval(source);
    return {
        window,
        workers,
        file(name = 'photo.jpg', size = 600 * 1024) {
            const bytes = new Uint8Array(size);
            bytes[0] = 0xff;
            bytes[1] = 0xd8;
            return new window.File([bytes], name, { type: 'image/jpeg', lastModified: 123 });
        },
    };
}

{
    const h = harness();
    const first = h.file('first.jpg');
    const second = h.file('second.jpg');
    const out = await h.window.optimizeUpload(first);
    await h.window.optimizeUpload(second);
    assert.notEqual(out, first);
    assert.equal(out.name, 'first.webp');
    assert.equal(out.type, 'image/webp');
    assert.equal(out.lastModified, 123);
    assert.equal(h.workers.length, 1);
    assert.deepEqual(h.workers[0].messages.map((message) => message.mode), ['file', 'file']);
    assert.deepEqual(h.workers[0].messages.map((message) => message.maxEdge), [2560, 2560]);
    assert(!h.workers[0].terminated);
}

{
    const h = harness();
    const outputs = [
        await h.window.optimizeUpload(h.file('photo.jpg')),
        await h.window.optimizeUpload(h.file('screen.png')),
        await h.window.optimizeUpload(h.file('again.jpg')),
    ];
    assert(outputs.every((file) => file.name.endsWith('.webp')));
    assert.equal(h.workers.length, 1);
    assert(!h.workers[0].terminated);
    assert.equal(h.workers[0].messages.length, 3);
    for (const message of h.workers[0].messages) {
        assert(!('lossless' in message));
    }
}

{
    const h = harness({ auto: false, mobile: true });
    const promises = [
        h.window.optimizeUpload(h.file('one.png')),
        h.window.optimizeUpload(h.file('two.jpg')),
        h.window.optimizeUpload(h.file('three.bmp')),
        h.window.optimizeUpload(h.file('four.jpg')),
    ];
    await flush();
    assert.equal(h.workers.length, 1);
    assert.equal(h.workers[0].messages.length, 1);
    for (const pending of promises) {
        for (const message of h.workers[0].messages) h.workers[0].respond(message);
        await flush();
    }
    const results = await Promise.all(promises);
    assert(results.every((result) => result.name.endsWith('.webp')));
    assert.equal(h.workers.length, 1);
}

{
    const h = harness({ auto: false, concurrency: 3 });
    const controllers = [];
    const promises = Array.from({ length: 7 }, (_, index) => {
        const controller = new h.window.AbortController();
        controllers.push(controller);
        return h.window.optimizeUpload(h.file(`parallel-${index}.jpg`), { signal: controller.signal });
    });
    await flush();
    assert.equal(h.workers.length, 3);
    assert.equal(h.workers.reduce((count, worker) => count + worker.messages.length, 0), 3);

    h.workers[0].respond(h.workers[0].messages[0]);
    await flush();
    assert.equal(h.workers.reduce((count, worker) => count + worker.messages.length, 0), 4);
    for (const controller of controllers) controller.abort();
    await Promise.all(promises);
}

for (const [mobile, expectedWorkers] of [[false, 3], [true, 2]]) {
    const h = harness({ auto: false, mobile, concurrency: 0 });
    const controllers = [];
    const promises = Array.from({ length: 5 }, (_, index) => {
        const controller = new h.window.AbortController();
        controllers.push(controller);
        return h.window.optimizeUpload(h.file(`unlimited-${index}.jpg`), { signal: controller.signal });
    });
    await flush();
    assert.equal(h.workers.length, expectedWorkers);
    for (const controller of controllers) controller.abort();
    await Promise.all(promises);
}

{
    const h = harness({ auto: false });
    const promises = [
        h.window.optimizeUpload(h.file('one.jpg')),
        h.window.optimizeUpload(h.file('two.png')),
        h.window.optimizeUpload(h.file('three.bmp')),
    ];
    await flush();
    assert.equal(h.workers.length, 2);
    assert.equal(h.workers.reduce((count, worker) => count + worker.messages.length, 0), 2);
    for (const worker of h.workers) {
        for (const message of worker.messages) worker.respond(message);
    }
    await flush();
    for (const worker of h.workers) {
        for (const message of worker.messages.slice(1)) worker.respond(message);
    }
    const results = await Promise.all(promises);
    assert(results.every((result) => result.name.endsWith('.webp')));
    assert(h.workers.every((worker) => !worker.terminated));
}

{
    const h = harness();
    const small = h.file('small.png', 100 * 1024);
    assert.equal((await h.window.optimizeUpload(small)).name, 'small.webp');
    const bytes = new Uint8Array(600 * 1024).fill(1);
    bytes.set([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, 0, 0, 0, 8, 0x61, 0x63, 0x54, 0x4c], 0);
    const paddedApng = new h.window.File([bytes], 'anim.png');
    assert.equal(await h.window.optimizeUpload(paddedApng), paddedApng);
    assert.equal(h.workers.length, 1);
}

{
    const h = harness();
    const out = await h.window.optimizeUpload(h.file('original.png'), { maxEdge: null });
    assert.equal(out.name, 'original.webp');
    assert.equal(h.workers[0].messages[0].maxEdge, null);
}

{
    const h = harness({ auto: false, resultBytes: 700 * 1024 });
    const original = h.file('resized.jpg', 100 * 1024);
    const promise = h.window.optimizeUpload(original);
    await flush();
    h.workers[0].respond(h.workers[0].messages[0], { resized: true });
    assert.equal((await promise).type, 'image/webp', '真正缩过尺寸的图片即使字节更大也应采用');
}

{
    const h = harness({ auto: false });
    const controller = new h.window.AbortController();
    const first = h.file('cancel.jpg');
    const cancelled = h.window.optimizeUpload(first, { signal: controller.signal });
    await flush();
    controller.abort();
    assert.equal(await cancelled, first);
    assert(h.workers[0].terminated);
    const next = h.window.optimizeUpload(h.file('next.jpg'));
    await flush();
    assert.equal(h.workers.length, 2);
    h.workers[1].respond(h.workers[1].messages[0]);
    assert.equal((await next).name, 'next.webp');
}

{
    const h = harness({ resultBytes: 590 * 1024 });
    const original = h.file('barely.jpg');
    assert.equal(await h.window.optimizeUpload(original), original);
}

{
    const h = harness({ auto: false });
    const original = h.file('large.jpg');
    const promise = h.window.optimizeUpload(original);
    await flush();
    h.workers[0].respond(h.workers[0].messages[0], { ok: false, code: 'too-large', buffer: undefined });
    assert.equal(await promise, original);
    assert(!h.workers[0].terminated);
}

{
    const h = harness({ auto: false });
    let failure;
    h.window.addEventListener('lsky:upload-optimizer-fallback', (event) => {
        failure = event.detail;
    });
    const original = h.file('broken.jpg');
    const promise = h.window.optimizeUpload(original);
    await flush();
    h.workers[0].onerror(new h.window.Event('error'));
    assert.equal(await promise, original);
    assert.equal(failure.file, original);
    assert.match(failure.reason, /异常退出/);
}

{
    const h = harness();
    const canvas = {
        width: 2,
        height: 2,
        getContext() {
            return {
                getImageData: () => ({
                    width: 2,
                    height: 2,
                    data: new Uint8ClampedArray(16),
                }),
            };
        },
    };
    const out = await h.window.optimizeUpload(h.file('crop.jpg'), { canvas });
    assert.equal(out.name, 'crop.webp');
    assert.equal(h.workers[0].messages[0].mode, 'pixels');
}

{
    const h = harness({ decode: false });
    h.window.createImageBitmap = async () => ({
        width: 2,
        height: 2,
        close() {},
    });
    const createElement = h.window.document.createElement.bind(h.window.document);
    h.window.document.createElement = (name) => {
        if (name !== 'canvas') return createElement(name);
        return {
            width: 0,
            height: 0,
            getContext() {
                return {
                    drawImage() {},
                    getImageData: () => ({
                        width: this.width,
                        height: this.height,
                        data: new Uint8ClampedArray(this.width * this.height * 4),
                    }),
                };
            },
        };
    };
    const out = await h.window.optimizeUpload(h.file('fallback.jpg'));
    assert.equal(out.name, 'fallback.webp');
    assert.equal(h.workers[0].messages[0].mode, 'pixels');
}

{
    const h = harness({ heapBytes: 128 * 1024 * 1024 });
    await h.window.optimizeUpload(h.file('large-heap.jpg'));
    assert(h.workers[0].terminated);
}

assert(!source.includes('60000'));
assert(!source.includes('lossless'));
assert.equal(source, sourceMirror);
assert.equal(workerSource, workerMirror);
assert(workerSource.includes("'webp_enc_simd'"));
assert(workerSource.includes("'webp_enc'"));
assert(workerSource.includes('fitDimensions'));
assert(workerSource.includes('imageSmoothingQuality = \'high\''));
assert(workerSource.includes('quality: 85'));
assert(workerSource.includes('lossless: 0'));
assert(workerSource.includes('alpha_quality: 100'));
assert(!workerSource.includes('data.lossless'));
assert.match(webpack, /webp_enc_simd\.wasm/);
assert.match(uploadView, /data-concurrency="\{\{ \$concurrent \}\}"/);
assert.match(uploadView, /data-max-edge="2560"/);
assert.match(uploadView, /lsky_keep_original_resolution/);
assert.match(uploadView, /assetVersion\('js\/upload-optimizer\.js'\)/);
assert.match(uploadView, /assetVersion\('js\/webp\/webp-worker\.js'\)/);
const requestStart = uploadView.indexOf('const requestUpload = (data) =>');
const requestEnd = uploadView.indexOf('const removeUpload = (data) =>', requestStart);
const requestBlock = uploadView.slice(requestStart, requestEnd);
assert(requestBlock.includes('window.optimizeUpload(original'));
assert(requestBlock.includes('maxEdge: keepOriginalInput.checked ? null : uploadMaxEdge'));
assert(requestBlock.includes('data.showPreview(optimizedFile)'));
assert(requestBlock.includes('queueUpload(data)'));
const addStart = uploadView.indexOf('add: (e, data) => {');
const addEnd = uploadView.indexOf('send: (e, data) => {', addStart);
const addBlock = uploadView.slice(addStart, addEnd);
assert(!addBlock.includes('window.optimizeUpload'));
assert(addBlock.includes('data.showPreview ='));
assert(addBlock.includes('requestUpload(data)'));
assert(addBlock.includes('data.from === \'paste\''));
assert(uploadView.includes('Object.values(queue).forEach(requestUpload)'));
console.log('Upload optimizer: bounded pool, resize cap, cancellation, fallback, size thresholds and recycling passed');
