import { defaultOptions } from './meta.js';

const simdProbe = new Uint8Array([
    0, 97, 115, 109, 1, 0, 0, 0, 1, 5, 1, 96, 0, 1, 123, 3, 2, 1, 0,
    10, 10, 1, 8, 0, 65, 0, 253, 15, 253, 98, 11,
]);
const canDecode = typeof createImageBitmap === 'function' && typeof OffscreenCanvas === 'function';
let encoderPromise;
let encoderKind;
let simdAvailable = WebAssembly.validate(simdProbe);

function loadEncoder(kind) {
    const name = kind === 'simd' ? 'webp_enc_simd' : 'webp_enc';
    return import(`./${name}.js`).then((module) => module.default({
        locateFile: (file) => new URL(file, import.meta.url).href,
    }));
}

function encoder() {
    const kind = simdAvailable ? 'simd' : 'scalar';
    if (!encoderPromise) {
        encoderKind = kind;
        encoderPromise = loadEncoder(kind).catch((error) => {
            if (kind === 'simd') {
                simdAvailable = false;
                encoderKind = 'scalar';
                return loadEncoder('scalar');
            }
            throw error;
        }).then((module) => ({
            module,
            kind: encoderKind,
            simdAvailable,
        })).catch((error) => {
            encoderPromise = undefined;
            encoderKind = undefined;
            throw error;
        });
    }
    return encoderPromise;
}

function codedError(code, message) {
    const error = new Error(message);
    error.code = code;
    return error;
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

async function decodeFile(file, maxPixels, maxEdge) {
    if (!canDecode) throw codedError('decode-unavailable', '当前浏览器不支持 Worker 解码');
    let bitmap;
    try {
        bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    } catch {
        bitmap = await createImageBitmap(file);
    }
    if (!bitmap?.width || !bitmap?.height) throw codedError('decode-failed', '图片解码失败');
    if (bitmap.width * bitmap.height > maxPixels) {
        bitmap.close();
        throw codedError('too-large', '图片超过像素上限');
    }
    try {
        const target = fitDimensions(bitmap.width, bitmap.height, maxEdge);
        const canvas = new OffscreenCanvas(target.width, target.height);
        const context = canvas.getContext('2d', { willReadFrequently: true });
        if (!context) throw codedError('decode-failed', '图片解码失败');
        context.imageSmoothingEnabled = true;
        context.imageSmoothingQuality = 'high';
        context.drawImage(bitmap, 0, 0, target.width, target.height);
        bitmap.close();
        return {
            data: context.getImageData(0, 0, canvas.width, canvas.height).data,
            width: canvas.width,
            height: canvas.height,
            resized: target.resized,
        };
    } catch (error) {
        bitmap.close();
        throw error;
    }
}

self.addEventListener('message', async (event) => {
    const data = event.data;
    if (data?.type !== 'job') return;
    try {
        let image;
        if (data.mode === 'file') {
            image = await decodeFile(data.file, data.maxPixels, data.maxEdge);
        } else {
            image = {
                width: data.width,
                height: data.height,
                data: new Uint8ClampedArray(data.pixels),
                resized: false,
            };
        }
        const encoderState = await encoder();
        const result = encoderState.module.encode(image.data, image.width, image.height, {
            ...defaultOptions,
            quality: 85,
            method: 4,
            alpha_quality: 100,
            lossless: 0,
            target_size: 0,
            pass: 1,
        });
        if (!result) throw codedError('encode-failed', 'WebP 编码失败');
        const heapBytes = encoderState.module.HEAPU8?.byteLength || 0;
        self.postMessage({
            type: 'result',
            id: data.id,
            ok: true,
            buffer: result.buffer,
            heapBytes,
            width: image.width,
            height: image.height,
            resized: image.resized === true,
            encoderKind: encoderState.kind,
            simdAvailable: encoderState.simdAvailable,
        }, [result.buffer]);
    } catch (error) {
        self.postMessage({
            type: 'result',
            id: data.id,
            ok: false,
            code: error?.code || 'encode-failed',
            message: error instanceof Error ? error.message : String(error),
        });
    }
});

self.postMessage({ type: 'ready', decode: canDecode, simd: simdAvailable });
