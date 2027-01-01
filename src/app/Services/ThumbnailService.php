<?php

namespace App\Services;

use Intervention\Image\Facades\Image as InterventionImage;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Throwable;

class ThumbnailService
{
    public const MAX_SIZE = 400;

    public const QUALITY = 80;

    public function relativePath(string $md5): string
    {
        return sprintf('thumbnails/%s-%d-q%d.webp', $md5, self::MAX_SIZE, self::QUALITY);
    }

    /**
     * Generate a WebP thumbnail from a local source file. The destination is
     * replaced atomically, so readers never observe a partially written file.
     */
    public function generate(string $sourcePath, string $relativePath): bool
    {
        $destination = public_path($relativePath);
        $directory = dirname($destination);
        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            Log::warning('无法创建缩略图目录', ['path' => $directory]);

            return false;
        }

        $temporary = $destination.'.'.bin2hex(random_bytes(8)).'.tmp.webp';
        $vipsError = null;
        $imagickError = null;

        try {
            if ($this->generateWithVips($sourcePath, $temporary)) {
                return $this->publish($temporary, $destination);
            }
        } catch (Throwable $e) {
            $vipsError = $e->getMessage();
        } finally {
            @unlink($temporary);
        }

        try {
            if ($this->generateWithImagick($sourcePath, $temporary)) {
                return $this->publish($temporary, $destination);
            }
        } catch (Throwable $e) {
            $imagickError = $e->getMessage();
        } finally {
            @unlink($temporary);
        }

        Log::warning('生成 WebP 缩略图失败', [
            'vips_error' => $vipsError,
            'imagick_error' => $imagickError,
        ]);

        return false;
    }

    private function generateWithVips(string $sourcePath, string $temporary): bool
    {
        $process = new Process([
            'vipsthumbnail',
            sprintf('--size=%dx%d>', self::MAX_SIZE, self::MAX_SIZE),
            '--rotate',
            sprintf('--output=%s[Q=%d,strip]', $temporary, self::QUALITY),
            $sourcePath,
        ]);
        $process->setTimeout(30);
        $process->setIdleTimeout(30);
        $environment = getenv();
        $process->setEnv(array_merge(is_array($environment) ? $environment : [], [
            'VIPS_CONCURRENCY' => '1',
        ]));
        $process->run();

        if (! $process->isSuccessful()) {
            throw new \RuntimeException(trim($process->getErrorOutput()) ?: 'vipsthumbnail 执行失败');
        }

        return $this->isValidWebp($temporary);
    }

    private function generateWithImagick(string $sourcePath, string $temporary): bool
    {
        $dimensions = @getimagesize($sourcePath);
        if (! is_array($dimensions) || $dimensions[0] < 1 || $dimensions[1] < 1) {
            return false;
        }

        $scale = min(1, self::MAX_SIZE / $dimensions[0], self::MAX_SIZE / $dimensions[1]);
        $width = max(1, (int) round($dimensions[0] * $scale));
        $height = max(1, (int) round($dimensions[1] * $scale));

        $previousMemoryLimit = ini_get('memory_limit');
        @ini_set('memory_limit', '512M');
        try {
            $image = InterventionImage::make($sourcePath);
            $image->orientate();
            $image->resize($width, $height);
            $image->encode('webp', self::QUALITY)->save($temporary);
            $image->destroy();
        } finally {
            if ($previousMemoryLimit !== false) {
                @ini_set('memory_limit', (string) $previousMemoryLimit);
            }
        }

        return $this->isValidWebp($temporary);
    }

    private function isValidWebp(string $path): bool
    {
        if (! is_file($path) || filesize($path) < 12) {
            return false;
        }

        $info = @getimagesize($path);

        return is_array($info)
            && ($info[2] ?? null) === IMAGETYPE_WEBP
            && ($info[0] ?? 0) > 0
            && ($info[1] ?? 0) > 0
            && $info[0] <= self::MAX_SIZE
            && $info[1] <= self::MAX_SIZE;
    }

    private function publish(string $temporary, string $destination): bool
    {
        if (! @rename($temporary, $destination)) {
            throw new \RuntimeException('无法发布缩略图文件');
        }

        @chmod($destination, 0644);

        return true;
    }
}
