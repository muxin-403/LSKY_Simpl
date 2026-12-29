import createWebpModule from './webp_enc.js';
import { defaultOptions } from './meta.js';

let encoderPromise;

function encoder() {
    if (!encoderPromise) {
        encoderPromise = createWebpModule({
            locateFile: (file) => new URL(file, import.meta.url).href,
        });
    }
    return encoderPromise;
}

self.addEventListener('message', async (event) => {
    try {
        const { width, height, pixels, lossless } = event.data;
        const module = await encoder();
        const result = module.encode(new Uint8ClampedArray(pixels), width, height, {
            ...defaultOptions,
            quality: lossless ? 100 : 90,
            method: 4,
            alpha_quality: 100,
            lossless: lossless ? 1 : 0,
        });
        if (!result) throw new Error('WebP 编码失败');
        self.postMessage(result.buffer, [result.buffer]);
    } catch (error) {
        self.postMessage({ error: error instanceof Error ? error.message : String(error) });
    }
});
