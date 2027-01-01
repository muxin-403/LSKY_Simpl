import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';

const here = path.dirname(fileURLToPath(import.meta.url));
const jquerySource = fs.readFileSync(path.join(here, 'node_modules/jquery/dist/jquery.js'), 'utf8');
const blade = fs.readFileSync(new URL('../src/resources/views/components/upload.blade.php', import.meta.url), 'utf8');
const inline = [...blade.matchAll(/<script>([\s\S]*?)<\/script>/g)]
    .map((match) => match[1])
    .find((script) => script.includes('const queueUpload = (data)'));
assert(inline, '未找到上传队列脚本');

function flush() {
    return new Promise((resolve) => setTimeout(resolve, 0));
}

function boot({ pastedAction = 1, concurrency = 3 } = {}) {
    let script = inline
        .replace("{{ route('upload') }}", '/upload')
        .replace('{{ $hostedImageCount }}', '0')
        .replace('{{ $concurrent }}', String(concurrency))
        .replace('{{ \\App\\Enums\\PastedAction::Upload }}', '2');
    script = script.split('\n').map((line) => (
        line.includes('IsAutoClearPreview') ? '                    if (0) {' : line
    )).join('\n');
    assert(!script.includes('{{'), '上传队列脚本仍有未替换的 Blade 表达式');

    const dom = new JSDOM(`<!doctype html>
        <input id="picker" type="file">
        <button id="choose-files"></button>
        <button id="upload-all" class="hidden"></button>
        <input id="keep-original-resolution" type="checkbox">
        <span id="upload-resize-hint"></span>
        <section id="upload-queue" class="hidden">
            <button id="clear"></button>
            <div id="upload-preview"></div>
        </section>
        <div id="links-container" class="hidden"><div id="links"></div></div>
        <script type="text/html" id="image-preview-tpl">
            <div data-id="__id__">
                <p class="upload-name"></p>
                <span class="upload-size"></span>
                <span class="upload-info"></span>
                <div class="upload-progress"></div>
                <img data-operate="preview">
                <button data-operate="upload"></button>
                <button data-operate="remove"></button>
            </div>
        </script>`, {
        runScripts: 'outside-only',
        url: 'https://lsky.test/',
    });
    const { window } = dom;
    window.eval(jquerySource);
    const $ = window.jQuery;
    let fileuploadOptions;
    $.fn.fileupload = function (options) {
        fileuploadOptions = options;
        return this;
    };

    let nextGuid = 1;
    const notifications = [];
    const optimizations = [];
    window.utils = {
        guid: () => `upload-${nextGuid++}`,
        sizeDisplay: () => '1 KB',
        setCapacityProgress() {},
    };
    window.loadImage = () => {};
    window.toastr = {
        warning: (message) => notifications.push(message),
        error: (message) => notifications.push(message),
    };
    window.Alpine = { store: () => ({ open() {} }) };
    window.optimizeUpload = (file, { signal, maxEdge }) => new Promise((resolve) => {
        optimizations.push({ file, signal, maxEdge, resolve });
    });

    window.eval(`
        let allowSuffixes = ['jpg', 'jpeg', 'png'];
        let maxSize = -1024;
        let pastedAction = '${pastedAction}';
        ${script}
    `);

    function addFile(name, from = 'select') {
        const file = new window.File([new Uint8Array([1, 2, 3])], name, { type: 'image/jpeg' });
        const data = {
            files: [file],
            from,
            submitCount: 0,
            abortCount: 0,
            submit() {
                this.submitCount += 1;
                this.jqXHR = { status: 0 };
                return this.jqXHR;
            },
            abort() {
                this.abortCount += 1;
                this.jqXHR = null;
            },
        };
        fileuploadOptions.add(null, data);
        return data;
    }

    return {
        $,
        window,
        fileuploadOptions,
        notifications,
        optimizations,
        addFile,
    };
}

{
    const app = boot();
    const items = ['one.jpg', 'two.jpg', 'three.jpg', 'four.jpg'].map((name) => app.addFile(name));
    assert.equal(app.fileuploadOptions.limitConcurrentUploads, 3);
    assert.equal(app.optimizations.length, 4, '选入文件后应立即开始压缩');
    assert(app.optimizations.every((item) => item.maxEdge === 2560));
    assert(items.every((item) => item.submitCount === 0));

    app.optimizations[0].resolve(app.optimizations[0].file);
    await flush();
    assert.equal(items[0].submitCount, 1);
    assert.equal(items[1].submitCount, 0);
    const sending = { ...items[0], jqXHR: { status: 0 } };
    assert.notEqual(app.fileuploadOptions.send(null, sending), false, 'send 回调收到配置副本时也必须允许上传');
    assert.equal(items[0].phase, 'uploading');

    app.optimizations[1].resolve(app.optimizations[1].file);
    await flush();
    assert.equal(items[0].submitCount, 1, '前一张上传未完成时也应立即上传下一张');
    assert.equal(items[1].submitCount, 1);

    app.$('#upload-all').trigger('click');
    assert.equal(app.optimizations.length, 4, '重试入口不应重复压缩');
    assert.equal(items[0].submitCount, 1, '重复点击不应重复提交上传中的文件');

    const failed = { ...items[0], errorThrown: 'error', jqXHR: { status: 500 } };
    app.fileuploadOptions.fail(null, failed);
    assert.equal(items[0].phase, 'error');
    assert(!app.$('#upload-all').hasClass('hidden'), '有失败项时应显示重试全部');
    app.$('#upload-all').trigger('click');
    assert.equal(app.optimizations.length, 4, '上传重试不应重新压缩');
    assert.equal(items[0].submitCount, 2);

    items[2].$preview.find('[data-operate="remove"]').trigger('click');
    assert(app.optimizations[2].signal.aborted, '移除压缩中的文件应取消压缩');
    app.optimizations[2].resolve(app.optimizations[2].file);
    await flush();
    assert.equal(items[2].submitCount, 0);

    app.$('#clear').trigger('click');
    assert(items[0].abortCount >= 1);
    assert(items[1].abortCount >= 1);
}

{
    const app = boot({ pastedAction: 2 });
    const pasted = app.addFile('paste.jpg', 'paste');
    assert.equal(app.optimizations.length, 1, '粘贴后自动上传应直接启动压缩');
    app.optimizations[0].resolve(app.optimizations[0].file);
    await flush();
    assert.equal(pasted.submitCount, 1);
}

{
    const app = boot({ pastedAction: 1 });
    const waiting = app.addFile('paste-waiting.jpg', 'paste');
    assert.equal(app.optimizations.length, 0, '粘贴等待设置不应自动压缩');
    assert(!app.$('#upload-all').hasClass('hidden'), '等待项应提供上传全部入口');
    app.$('#upload-all').trigger('click');
    assert.equal(app.optimizations.length, 1);
    app.optimizations[0].resolve(app.optimizations[0].file);
    await flush();
    assert.equal(waiting.submitCount, 1);
}

{
    const app = boot();
    const keepOriginal = app.window.document.getElementById('keep-original-resolution');
    keepOriginal.checked = true;
    keepOriginal.dispatchEvent(new app.window.Event('change'));
    app.addFile('keep-original.jpg');
    assert.equal(app.optimizations[0].maxEdge, null, '保留原分辨率时应关闭最长边限制');
    assert.equal(app.window.localStorage.getItem('lsky_keep_original_resolution'), '1');
}

console.log('Upload pipeline: automatic compression/upload, paste waiting, retries and cancellation passed');
