// 客户端图片转换只在浏览器完成，编码任务运行在独立 Worker 中。
(function () {
    'use strict';

    const script = document.currentScript;
    const workerUrl = script.dataset.workerUrl;
    const allowed = script.dataset.suffixes.split(',');
    const mobile = window.matchMedia('(pointer: coarse), (max-width: 767px)').matches;
    const concurrency = mobile ? 1 : 2;
    const maxPixels = mobile ? 16 * 1024 * 1024 : 24 * 1024 * 1024;
    const pending = [];
    let active = 0;

    // Canvas 只能绘制一帧。PNG 的 acTL 必须在 IDAT 之前，WebP 的 VP8X 标志位声明动画。
    async function isStaticImage(file) {
        const header = new DataView(await file.slice(0, 65536).arrayBuffer());
        const signature = header.getUint32(0);
        if (signature === 0x52494646) { // RIFF
            return header.getUint32(8) === 0x57454250 &&
                (header.getUint32(12) !== 0x56503858 || !(header.getUint8(20) & 0x02));
        }
        if (signature !== 0x89504e47) {
            return header.getUint16(0) === 0xffd8 || header.getUint16(0) === 0x424d;
        }
        let offset = 8;
        while (offset + 8 <= header.byteLength) {
            const type = header.getUint32(offset + 4);
            if (type === 0x6163544c) return false; // acTL
            if (type === 0x49444154) return true; // IDAT
            offset += 12 + header.getUint32(offset);
        }
        return false;
    }

    function decode(file) {
        if (typeof window.loadImage === 'function') {
            return new Promise((resolve, reject) => {
                window.loadImage(file, (image) => {
                    if (!image || image.type === 'error' || !image.getContext) {
                        reject(new Error('图片解码失败'));
                        return;
                    }
                    resolve(image);
                }, { meta: true, orientation: true, canvas: true });
            });
        }

        if (typeof window.createImageBitmap === 'function') {
            return window.createImageBitmap(file, { imageOrientation: 'from-image' }).then((bitmap) => {
                const canvas = document.createElement('canvas');
                canvas.width = bitmap.width;
                canvas.height = bitmap.height;
                canvas.getContext('2d').drawImage(bitmap, 0, 0);
                bitmap.close();
                return canvas;
            });
        }

        return Promise.reject(new Error('图片解码失败'));
    }

    function encode(canvas, file, lossless, signal) {
        return new Promise((resolve) => {
            const context = canvas.getContext('2d', { willReadFrequently: true });
            const pixels = context.getImageData(0, 0, canvas.width, canvas.height);
            const worker = new Worker(workerUrl, { type: 'module' });
            const timeout = setTimeout(cancel, 60000);
            signal?.addEventListener('abort', cancel, { once: true });

            function finish(result) {
                clearTimeout(timeout);
                signal?.removeEventListener('abort', cancel);
                worker.terminate();
                resolve(result);
            }

            function cancel() {
                finish(file);
            }

            worker.onerror = worker.onmessageerror = cancel;
            worker.onmessage = ({ data }) => {
                if (!data?.byteLength || data.byteLength > file.size * 0.95) {
                    cancel();
                    return;
                }
                const name = file.name.replace(/\.[^.]+$/, '.webp');
                finish(new File([data], name, { type: 'image/webp', lastModified: file.lastModified }));
            };

            try {
                worker.postMessage({
                    width: canvas.width,
                    height: canvas.height,
                    pixels: pixels.data.buffer,
                    lossless,
                }, [pixels.data.buffer]);
            } catch {
                cancel();
            }
        });
    }

    function drain() {
        while (active < concurrency && pending.length) {
            const task = pending.shift();
            if (task.signal?.aborted) {
                task.resolve(task.file);
                continue;
            }
            active++;
            task.run().catch(() => task.file).then(task.resolve).finally(() => {
                active--;
                drain();
            });
        }
    }

    window.optimizeUpload = function (file, { signal, canvas } = {}) {
        const extension = file.name.split('.').pop().toLowerCase();
        if (signal?.aborted || file.size <= 500 * 1024 || !window.Worker || !window.WebAssembly ||
            !allowed.includes('webp') || !allowed.includes(extension) ||
            !['jpg', 'jpeg', 'png', 'bmp', 'webp'].includes(extension)) {
            return Promise.resolve(file);
        }

        return new Promise((resolve) => {
            pending.push({
                file,
                signal,
                resolve,
                run: async () => {
                    if (!canvas && !await isStaticImage(file)) return file;
                    if (signal?.aborted) return file;
                    const source = canvas || await decode(file);
                    if (signal?.aborted || !source.width || !source.height || source.width * source.height > maxPixels) {
                        return file;
                    }
                    return encode(source, file, extension === 'png' || extension === 'bmp', signal);
                },
            });
            drain();
        });
    };
})();
