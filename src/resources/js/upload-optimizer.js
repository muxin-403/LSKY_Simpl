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
    const configuredMaxEdge = Number(script.dataset.maxEdge);
    const defaultMaxEdge = Number.isInteger(configuredMaxEdge) && configuredMaxEdge > 0
        ? configuredMaxEdge
        : 2560;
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

    function fitDimensions(width, height, maxEdge) {
        if (!maxEdge || (width <= maxEdge && height <= maxEdge)) {
            return { width, height, resized: false };
        }
        const scale = Math.min(maxEdge / width, maxEdge / height);
        return {
            width: Math.max(1, Math.round(width * scale)),
            height: Math.max(1, Math.round(height * scale)),
            resized: true,
        };
    }

    function resizeCanvas(source, maxEdge) {
        const target = fitDimensions(source.width, source.height, maxEdge);
        if (!target.resized) return { canvas: source, ...target };

        const canvas = document.createElement('canvas');
        canvas.width = target.width;
        canvas.height = target.height;
        const context = canvas.getContext('2d', { willReadFrequently: true });
        if (!context) return null;
        context.imageSmoothingEnabled = true;
        context.imageSmoothingQuality = 'high';
        context.drawImage(source, 0, 0, target.width, target.height);
        return { canvas, ...target };
    }

    function decode(file, maxEdge) {
        if (typeof window.loadImage === 'function') {
            return new Promise((resolve, reject) => {
                window.loadImage(file, (image) => {
                    if (!image || image.type === 'error' || !image.getContext) {
                        reject(new Error('图片解码失败'));
                        return;
                    }
                    const sourceWidth = image.originalWidth || image.width;
                    const sourceHeight = image.originalHeight || image.height;
                    resolve({
                        canvas: image,
                        width: image.width,
                        height: image.height,
                        resized: Boolean(maxEdge && (sourceWidth > maxEdge || sourceHeight > maxEdge)),
                    });
                }, {
                    maxWidth: maxEdge || undefined,
                    maxHeight: maxEdge || undefined,
                    meta: true,
                    orientation: true,
                    canvas: true,
                });
            });
        }

        if (typeof window.createImageBitmap === 'function') {
            return window.createImageBitmap(file, { imageOrientation: 'from-image' }).then((bitmap) => {
                const target = fitDimensions(bitmap.width, bitmap.height, maxEdge);
                const canvas = document.createElement('canvas');
                canvas.width = target.width;
                canvas.height = target.height;
                const context = canvas.getContext('2d', { willReadFrequently: true });
                if (!context) {
                    bitmap.close();
                    throw new Error('图片解码失败');
                }
                context.imageSmoothingEnabled = true;
                context.imageSmoothingQuality = 'high';
                context.drawImage(bitmap, 0, 0, target.width, target.height);
                bitmap.close();
                return { canvas, ...target };
            });
        }

        return Promise.reject(new Error('图片解码失败'));
    }

    function resultFile(file, buffer, resized) {
        if (!buffer?.byteLength || (!resized && buffer.byteLength > file.size * 0.95)) {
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

    async function encodePixels(slot, file, image, signal, resized) {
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
        return resultFile(file, response.buffer, resized);
    }

    async function runTask(task, slot) {
        const file = task.file;
        if (task.signal?.aborted) return file;

        const capabilities = await slot.ready();
        if (task.canvas) {
            if (!task.canvas.width || !task.canvas.height) {
                return file;
            }
            const resized = resizeCanvas(task.canvas, task.maxEdge);
            if (!resized) return file;
            const context = resized.canvas.getContext('2d', { willReadFrequently: true });
            if (!context) return file;
            return encodePixels(
                slot,
                file,
                context.getImageData(0, 0, resized.width, resized.height),
                task.signal,
                resized.resized,
            );
        }

        if (capabilities.decodeInWorker) {
            const response = await slot.run({
                type: 'job',
                id: nextJobId++,
                mode: 'file',
                file,
                maxPixels,
                maxEdge: task.maxEdge,
            }, [], task.signal);
            if (response.ok) return resultFile(file, response.buffer, response.resized === true);
            if (response.code === 'too-large') return file;
            if (response.code !== 'decode-unavailable' && response.code !== 'decode-failed') {
                throw new Error(response.message || 'WebP 编码失败');
            }
        }

        const source = await decode(file, task.maxEdge);
        if (task.signal?.aborted || !source.width || !source.height ||
            source.width * source.height > maxPixels) {
            return file;
        }
        const context = source.canvas.getContext('2d', { willReadFrequently: true });
        if (!context) return file;
        return encodePixels(
            slot,
            file,
            context.getImageData(0, 0, source.width, source.height),
            task.signal,
            source.resized,
        );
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

    window.optimizeUpload = function (file, { signal, canvas, maxEdge = defaultMaxEdge } = {}) {
        const extension = file.name.split('.').pop().toLowerCase();
        if (signal?.aborted || !window.Worker || !window.WebAssembly ||
            !allowed.includes('webp') || !allowed.includes(extension) ||
            !['jpg', 'jpeg', 'png', 'bmp', 'webp'].includes(extension)) {
            return Promise.resolve(file);
        }

        const normalizedMaxEdge = maxEdge === null ? null : (
            Number.isInteger(Number(maxEdge)) && Number(maxEdge) > 0 ? Number(maxEdge) : defaultMaxEdge
        );

        return new Promise((resolve) => {
            const task = {
                file,
                canvas,
                maxEdge: normalizedMaxEdge,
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
