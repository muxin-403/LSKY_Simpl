// 客户端图片转换只在浏览器完成，编码任务运行在独立 Worker 中。
(function () {
    'use strict';

    const script = document.currentScript;
    const workerUrl = script.dataset.workerUrl;
    const allowed = script.dataset.suffixes.split(',');
    const mobile = window.matchMedia('(pointer: coarse), (max-width: 767px)').matches;
    const configuredConcurrency = Number(script.dataset.concurrency);
    const concurrency = script.dataset.concurrency === undefined
        ? (mobile ? 1 : 2)
        : (Number.isInteger(configuredConcurrency) && configuredConcurrency > 0
            ? configuredConcurrency
            : (mobile ? 2 : 3));
    const maxPixels = mobile ? 16 * 1024 * 1024 : 24 * 1024 * 1024;
    const heapRecycleBytes = 96 * 1024 * 1024;
    const pending = [];
    const slots = new Set();
    let nextJobId = 1;
    let unavailable = false;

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

    function resultFile(file, buffer) {
        if (!buffer?.byteLength || buffer.byteLength > file.size * 0.95) {
            return file;
        }
        const name = file.name.replace(/\.[^.]+$/, '.webp');
        return new File([buffer], name, { type: 'image/webp', lastModified: file.lastModified });
    }

    function settle(task, result) {
        if (task.done) return;
        task.done = true;
        task.signal?.removeEventListener('abort', task.abort);
        task.resolve(result);
    }

    function removeSlot(slot) {
        if (!slot) return;
        slot.dispose();
        slots.delete(slot);
    }

    function reportFallback(task, reason) {
        if (task.done || task.signal?.aborted || typeof window.dispatchEvent !== 'function') return;
        window.dispatchEvent(new window.CustomEvent('lsky:upload-optimizer-fallback', {
            detail: { file: task.file, reason },
        }));
    }

    function workerFailed(slot) {
        const task = slot.task;
        slots.delete(slot);
        if (task && !task.done) {
            reportFallback(task, '图片编码进程异常退出');
            settle(task, task.file);
        }
        pump();
    }

    function createSlot() {
        const worker = new Worker(workerUrl, { type: 'module' });
        const slot = {
            task: null,
            recycleAfterJob: false,
            disposed: false,
            readyState: false,
            simd: false,
        };
        let ready = false;
        let decodeInWorker = false;
        let activeJob = null;
        let resolveReady;
        const readyPromise = new Promise((resolve) => {
            resolveReady = resolve;
        });

        function stop(error) {
            if (slot.disposed) return;
            slot.disposed = true;
            worker.terminate();
            if (!ready) resolveReady();
            if (activeJob) {
                const job = activeJob;
                activeJob = null;
                job.reject(error);
            }
        }

        worker.onmessage = ({ data }) => {
            if (data?.type === 'ready') {
                ready = true;
                slot.readyState = true;
                slot.simd = data.simd === true;
                decodeInWorker = data.decode === true;
                resolveReady();
                return;
            }
            if (data?.type !== 'result' || !activeJob || data.id !== activeJob.id) {
                return;
            }
            const job = activeJob;
            activeJob = null;
            slot.recycleAfterJob = Number(data.heapBytes) >= heapRecycleBytes;
            if (data.simdAvailable === false) slot.simd = false;
            job.resolve(data);
        };
        worker.onerror = worker.onmessageerror = () => {
            stop(new Error('图片编码进程异常退出'));
            workerFailed(slot);
        };

        slot.ready = async () => {
            await readyPromise;
            if (slot.disposed) throw new Error('图片编码进程已停止');
            return { decodeInWorker, simd: slot.simd };
        };
        slot.run = (message, transfer, signal) => new Promise((resolve, reject) => {
            if (slot.disposed) {
                reject(new Error('图片编码进程已停止'));
                return;
            }
            if (signal?.aborted) {
                reject(new DOMException('任务已取消', 'AbortError'));
                return;
            }
            slot.recycleAfterJob = false;
            activeJob = { id: message.id, resolve, reject };
            try {
                worker.postMessage(message, transfer);
            } catch (error) {
                activeJob = null;
                reject(error);
            }
        });
        slot.dispose = () => stop(new Error('图片编码进程已停止'));
        return slot;
    }

    async function encodePixels(slot, file, image, signal) {
        const pixels = image.data;
        const response = await slot.run({
            type: 'job',
            id: nextJobId++,
            mode: 'pixels',
            pixels: pixels.buffer,
            width: image.width,
            height: image.height,
        }, [pixels.buffer], signal);
        if (!response.ok) throw new Error(response.message || 'WebP 编码失败');
        return resultFile(file, response.buffer);
    }

    async function runTask(task, slot) {
        const file = task.file;
        if (task.signal?.aborted) return file;

        const capabilities = await slot.ready();
        if (task.canvas) {
            const canvas = task.canvas;
            if (!canvas.width || !canvas.height || canvas.width * canvas.height > maxPixels) {
                return file;
            }
            const context = canvas.getContext('2d', { willReadFrequently: true });
            if (!context) return file;
            return encodePixels(slot, file, context.getImageData(0, 0, canvas.width, canvas.height), task.signal);
        }

        if (capabilities.decodeInWorker) {
            const response = await slot.run({
                type: 'job',
                id: nextJobId++,
                mode: 'file',
                file,
                maxPixels,
            }, [], task.signal);
            if (response.ok) return resultFile(file, response.buffer);
            if (response.code === 'too-large') return file;
            if (response.code !== 'decode-unavailable' && response.code !== 'decode-failed') {
                throw new Error(response.message || 'WebP 编码失败');
            }
        }

        const source = await decode(file);
        if (task.signal?.aborted || !source.width || !source.height || source.width * source.height > maxPixels) {
            return file;
        }
        const context = source.getContext('2d', { willReadFrequently: true });
        if (!context) return file;
        return encodePixels(slot, file, context.getImageData(0, 0, source.width, source.height), task.signal);
    }

    function finishTask(slot, task, result) {
        if (slot.recycleAfterJob) removeSlot(slot);
        settle(task, result);
        if (!slot.disposed) slot.task = null;
        pump();
    }

    function startTask(slot, task) {
        slot.task = task;
        task.slot = slot;
        Promise.resolve().then(() => task.run(task, slot)).then((result) => {
            finishTask(slot, task, result);
        }, (error) => {
            reportFallback(task, error instanceof Error ? error.message : '图片压缩失败');
            finishTask(slot, task, task.file);
        });
    }

    function nextTask() {
        while (pending.length) {
            const task = pending.shift();
            if (!task.signal?.aborted) return task;
            settle(task, task.file);
        }
        return null;
    }

    function pump() {
        if (unavailable) {
            while (pending.length) {
                const task = pending.shift();
                settle(task, task.file);
            }
            return;
        }
        while (pending.length) {
            const task = nextTask();
            if (!task) return;
            let slot = Array.from(slots).find((candidate) => !candidate.disposed && !candidate.task);
            if (!slot) {
                if (slots.size >= concurrency) {
                    pending.unshift(task);
                    return;
                }
                try {
                    slot = createSlot();
                    slots.add(slot);
                } catch {
                    unavailable = true;
                    settle(task, task.file);
                    while (pending.length) {
                        const queued = pending.shift();
                        settle(queued, queued.file);
                    }
                    return;
                }
            }
            startTask(slot, task);
        }
    }

    function cancel(task) {
        if (task.done) return;
        if (task.slot) removeSlot(task.slot);
        settle(task, task.file);
        pump();
    }

    window.optimizeUpload = function (file, { signal, canvas } = {}) {
        const extension = file.name.split('.').pop().toLowerCase();
        if (signal?.aborted || file.size <= 500 * 1024 || !window.Worker || !window.WebAssembly ||
            !allowed.includes('webp') || !allowed.includes(extension) ||
            !['jpg', 'jpeg', 'png', 'bmp', 'webp'].includes(extension)) {
            return Promise.resolve(file);
        }

        return new Promise((resolve) => {
            const task = {
                file,
                canvas,
                signal,
                resolve,
                done: false,
                slot: null,
                run: runTask,
            };
            task.abort = () => cancel(task);
            signal?.addEventListener('abort', task.abort, { once: true });
            const ready = task.canvas ? Promise.resolve(true) : isStaticImage(file);
            ready.then((compressible) => {
                if (task.done) return;
                if (!compressible) {
                    settle(task, file);
                    return;
                }
                pending.push(task);
                pump();
            }, (error) => {
                reportFallback(task, error instanceof Error ? error.message : '图片压缩失败');
                settle(task, file);
            });
        });
    };
})();
