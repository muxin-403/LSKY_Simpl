<?php

namespace App\Services;

use App\Enums\Strategy\LocalOption;
use App\Enums\StrategyKey;
use App\Models\Image;
use App\Models\ImageObject;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Publishes disposable, Nginx-readable views of immutable image objects.
 *
 * A published view is never the source of truth. Missing, evicted or damaged
 * views fall back to Controller::output(), which can always rebuild them from
 * the configured storage strategy.
 */
class ImageDelivery
{
    private const EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico', 'tif', 'tiff', 'psd',
    ];

    public function enabled(): bool
    {
        return (bool) config('image_delivery.enabled', true);
    }

    public function accelEnabled(): bool
    {
        return $this->enabled() && (bool) config('image_delivery.accel', false);
    }

    public function viewName(Image $image): ?string
    {
        $key = (string) $image->key;
        $extension = strtolower((string) $image->extension);

        if (! preg_match('/^[A-Za-z0-9]{1,64}$/', $key) || ! in_array($extension, self::EXTENSIONS, true)) {
            return null;
        }

        return $key.'.'.$extension;
    }

    public function viewPath(Image $image): ?string
    {
        $name = $this->viewName($image);

        return $name === null ? null : $this->publicRoot().DIRECTORY_SEPARATOR.$name;
    }

    public function publishedPath(Image $image): ?string
    {
        $path = $this->viewPath($image);

        return $path !== null && is_file($path) ? $path : null;
    }

    public function isTombstoned(Image $image): bool
    {
        $name = $this->viewName($image);

        return $name !== null && is_file($this->tombstonePath($name));
    }

    public function internalUri(Image $image): ?string
    {
        $name = $this->viewName($image);

        return $name === null ? null : '/__lsky_delivery/'.$name;
    }

    public function temporaryFile(string $prefix = 'lsky-delivery-'): string
    {
        $dir = $this->root().DIRECTORY_SEPARATOR.'tmp';
        $this->ensureDirectory($dir);

        return $dir.DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(8));
    }

    /**
     * Serialize object creation/deletion for one content identity. The lock is
     * process-shared (flock) and scoped only to this digest; unrelated uploads
     * and image moderation do not contend on it.
     */
    public function withContentLock(int $strategyId, string $sha256, callable $callback)
    {
        if (! $this->validSha256($sha256)) {
            throw new RuntimeException('图片内容摘要无效');
        }

        // Keep coordination locks outside the disposable cache volume so a
        // full cache disk can never block an otherwise valid upload/delete.
        $dir = rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR.'lsky-image-locks';
        if (! is_dir($dir) && ! @mkdir($dir, 0777, true) && ! is_dir($dir)) {
            throw new RuntimeException('无法创建图片内容锁目录');
        }
        @chmod($dir, 0777);
        $lockPath = $dir.DIRECTORY_SEPARATOR.hash('sha256', $strategyId.':'.$sha256).'.lock';
        $oldUmask = umask(0000);
        $lock = @fopen($lockPath, 'c+b');
        umask($oldUmask);
        if ($lock !== false) {
            @chmod($lockPath, 0666);
        }
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('无法锁定图片内容对象');
        }

        try {
            return $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Publish a view. $localSource can be the just-uploaded temporary file, so
     * a remote strategy does not need a second network read to warm its cache.
     * With $adoptSource=true, $localSource must be a disposable file created by
     * temporaryFile(); a successful publish consumes it.
     */
    public function publish(Image $image, ?string $localSource = null, bool $adoptSource = false): bool
    {
        if (! $this->enabled()) {
            return false;
        }

        $viewPath = $this->viewPath($image);
        /** @var ImageObject|null $object */
        $object = $image->relationLoaded('object') ? $image->object : $image->object()->first();

        if ($viewPath === null || $object === null || ! $this->validSha256($object->sha256)) {
            return false;
        }

        $limit = max(0, (int) config('image_delivery.cache_limit_bytes', 256 * 1024 * 1024));
        if ((int) ($image->strategy->key ?? 0) !== StrategyKey::Local && (int) $object->byte_size > $limit) {
            return false;
        }

        $objectPath = $this->objectPath($object);
        $this->ensureDirectory(dirname($objectPath));
        $this->ensureDirectory($this->publicRoot());
        $this->ensureDirectory($this->root().DIRECTORY_SEPARATOR.'tmp');
        if (is_file($objectPath) && (int) @filesize($objectPath) !== (int) $object->byte_size) {
            @unlink($objectPath);
        }

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $candidate = null;

            if (! is_file($objectPath)) {
                $candidate = $this->prepareCandidate($image, $object, $localSource, $adoptSource);
            } elseif ($adoptSource && $localSource !== null && is_file($localSource)) {
                @unlink($localSource);
            }

            $retry = false;
            $this->withIndex(function (array &$index) use (
                $image,
                $object,
                $objectPath,
                $viewPath,
                &$candidate,
                &$retry
            ) {
                if (is_file($this->tombstonePath(basename($viewPath)))) {
                    if ($candidate !== null) {
                        @unlink($candidate);
                        $candidate = null;
                    }

                    return;
                }

                if (! is_file($objectPath)) {
                    if ($candidate === null || ! is_file($candidate)) {
                        $retry = true;

                        return;
                    }

                    if (! @rename($candidate, $objectPath)) {
                        throw new RuntimeException('无法原子发布图片对象');
                    }
                    $candidate = null;
                } elseif ($candidate !== null) {
                    @unlink($candidate);
                    $candidate = null;
                }

                $this->installView($objectPath, $viewPath);
                $this->recordView($index, $image, $object, $objectPath, basename($viewPath));
                $this->enforceLimitLocked($index, $this->indexKey($object));
            });

            if (! $retry) {
                if ($candidate !== null) {
                    @unlink($candidate);
                }

                return is_file($viewPath);
            }
        }

        if ($candidate !== null) {
            @unlink($candidate);
        }

        return false;
    }

    /**
     * Atomically hide a published view before a database delete. The returned
     * record is either finalized after commit or restored after rollback.
     */
    public function stageUnpublish(Image $image): ?array
    {
        $viewPath = $this->viewPath($image);
        $name = $this->viewName($image);
        /** @var ImageObject|null $object */
        $object = $image->relationLoaded('object') ? $image->object : $image->object()->first();

        if ($viewPath === null || $name === null) {
            return null;
        }

        $quarantineDir = $this->root().DIRECTORY_SEPARATOR.'quarantine';
        $this->ensureDirectory($quarantineDir);
        $quarantine = $quarantineDir.DIRECTORY_SEPARATOR.bin2hex(random_bytes(8)).'.'.$name;
        $this->ensureDirectory($this->root().DIRECTORY_SEPARATOR.'tombstones');
        $tombstone = $this->tombstonePath($name);

        return $this->withIndex(function (array &$index) use ($object, $viewPath, $name, $quarantine, $tombstone) {
            if (file_put_contents($tombstone, (string) time(), LOCK_EX) === false) {
                throw new RuntimeException('无法写入图片删除标记');
            }

            if ($object !== null) {
                $key = $this->indexKey($object);
                if (isset($index['objects'][$key])) {
                    $index['objects'][$key]['views'] = array_values(array_filter(
                        $index['objects'][$key]['views'] ?? [],
                        static fn ($view) => $view !== $name
                    ));
                }
            }

            if (! is_file($viewPath)) {
                return [
                    'path' => null,
                    'view' => $viewPath,
                    'name' => $name,
                    'object_id' => $object?->id,
                    'tombstone' => $tombstone,
                ];
            }

            if (! @rename($viewPath, $quarantine)) {
                @unlink($tombstone);
                throw new RuntimeException('无法撤销图片公开视图');
            }

            return [
                'path' => $quarantine,
                'view' => $viewPath,
                'name' => $name,
                'object_id' => $object?->id,
                'tombstone' => $tombstone,
            ];
        });
    }

    public function restoreUnpublish(?array $staged): void
    {
        if ($staged === null) {
            return;
        }

        if (is_file($staged['path'] ?? '')) {
            $this->ensureDirectory(dirname($staged['view']));
            if (! @rename($staged['path'], $staged['view'])) {
                throw new RuntimeException('无法恢复图片公开视图');
            }
        }

        @unlink($staged['tombstone'] ?? '');

        $objectId = $staged['object_id'] ?? null;
        if ($objectId === null || ! is_file($staged['view'] ?? '')) {
            return;
        }

        /** @var ImageObject|null $object */
        $object = ImageObject::query()->find($objectId);
        if ($object === null || ! is_file($this->objectPath($object))) {
            return;
        }

        $this->withIndex(function (array &$index) use ($object, $staged) {
            $this->recordIndexEntry($index, $object, $this->objectPath($object), basename($staged['view']));
        });
    }

    public function finalizeUnpublish(?array $staged): void
    {
        if ($staged !== null && is_file($staged['path'] ?? '')) {
            @unlink($staged['path']);
        }
        if ($staged !== null) {
            @unlink($staged['tombstone'] ?? '');
        }
    }

    public function evictView(Image $image): void
    {
        $viewPath = $this->viewPath($image);
        $name = $this->viewName($image);
        /** @var ImageObject|null $object */
        $object = $image->relationLoaded('object') ? $image->object : $image->object()->first();

        if ($viewPath === null || $name === null) {
            return;
        }

        $this->withIndex(function (array &$index) use ($viewPath, $name, $object) {
            @unlink($viewPath);

            if ($object === null) {
                return;
            }

            $key = $this->indexKey($object);
            if (! isset($index['objects'][$key])) {
                return;
            }

            $index['objects'][$key]['views'] = array_values(array_filter(
                $index['objects'][$key]['views'] ?? [],
                static fn ($view) => $view !== $name
            ));
        });
    }

    /**
     * Remove the object's cached bytes and every indexed hardlink. Only call
     * after the database proves that no image references the object.
     */
    public function removeObject(ImageObject $object): void
    {
        if (! $this->validSha256($object->sha256)) {
            return;
        }

        $objectPath = $this->objectPath($object);

        $this->withIndex(function (array &$index) use ($object, $objectPath) {
            $key = $this->indexKey($object);
            $entry = $index['objects'][$key] ?? null;

            if (is_array($entry)) {
                foreach ($entry['views'] ?? [] as $view) {
                    if ($this->validViewBasename($view)) {
                        @unlink($this->publicRoot().DIRECTORY_SEPARATOR.$view);
                    }
                }
            }

            @unlink($objectPath);
            unset($index['objects'][$key]);
        });
    }

    /**
     * Remove abandoned quarantine/temp files, repair the index and re-apply the
     * cache limit. Safe to run at any time; none of these files are data.
     */
    public function prune(int $quarantineAge = 3600): array
    {
        $removed = 0;
        $now = time();

        foreach ([
            $this->root().DIRECTORY_SEPARATOR.'quarantine' => $quarantineAge,
            $this->root().DIRECTORY_SEPARATOR.'tombstones' => $quarantineAge,
            $this->root().DIRECTORY_SEPARATOR.'tmp' => 3600,
        ] as $dir => $age) {
            foreach (glob($dir.DIRECTORY_SEPARATOR.'*') ?: [] as $path) {
                if (is_file($path) && $now - (int) @filemtime($path) >= $age && @unlink($path)) {
                    $removed++;
                }
            }
        }

        $this->withIndex(function (array &$index) use (&$removed) {
            foreach ($index['objects'] as $key => $entry) {
                $objectPath = $this->objectPathFromEntry($entry);
                if ($objectPath === null || ! is_file($objectPath)) {
                    unset($index['objects'][$key]);
                    continue;
                }

                $views = [];
                foreach ($entry['views'] ?? [] as $view) {
                    if (! $this->validViewBasename($view)) {
                        continue;
                    }
                    if (is_file($this->publicRoot().DIRECTORY_SEPARATOR.$view)) {
                        $views[] = $view;
                    } else {
                        $removed++;
                    }
                }
                $index['objects'][$key]['views'] = array_values(array_unique($views));
            }

            $this->enforceLimitLocked($index);
        });

        return ['removed' => $removed];
    }

    private function prepareCandidate(
        Image $image,
        ImageObject $object,
        ?string $localSource,
        bool $adoptSource
    ): string {
        $candidate = $this->temporaryFile();

        if ($adoptSource && $localSource !== null && is_file($localSource) && @rename($localSource, $candidate)) {
            return $candidate;
        }

        if ((int) ($image->strategy->key ?? 0) === StrategyKey::Local) {
            // Local originals and views live on the same volume: link the
            // stored original, never the disposable upload temp file.
            $sourcePath = $this->localSourcePath($image);
            if ($sourcePath === null && $localSource !== null && is_file($localSource)) {
                $sourcePath = $localSource;
            }
        } else {
            $sourcePath = $localSource !== null && is_file($localSource) ? $localSource : null;
        }

        if ($sourcePath !== null && @link($sourcePath, $candidate)) {
            return $candidate;
        }

        if ($sourcePath !== null && is_file($sourcePath)) {
            $stream = @fopen($sourcePath, 'rb');
        } else {
            $stream = $image->filesystem()->readStream($object->source_path);
        }

        if (! is_resource($stream)) {
            throw new RuntimeException('无法打开图片源流');
        }

        try {
            $this->copyVerified($stream, $candidate, $object);
        } finally {
            fclose($stream);
        }

        return $candidate;
    }

    private function copyVerified($source, string $destination, ImageObject $object): void
    {
        $output = @fopen($destination, 'xb');
        if ($output === false) {
            throw new RuntimeException('无法创建图片缓存临时文件');
        }

        $hash = hash_init('sha256');
        $size = 0;

        try {
            while (! feof($source)) {
                $chunk = fread($source, 65536);
                if ($chunk === false) {
                    throw new RuntimeException('读取图片源失败');
                }
                if ($chunk === '') {
                    continue;
                }

                $this->writeAll($output, $chunk);
                hash_update($hash, $chunk);
                $size += strlen($chunk);
            }

            if (! fflush($output)) {
                throw new RuntimeException('写入图片缓存失败');
            }
        } catch (\Throwable $e) {
            fclose($output);
            @unlink($destination);
            throw $e;
        }

        fclose($output);

        if ($size !== (int) $object->byte_size || ! hash_equals($object->sha256, hash_final($hash))) {
            @unlink($destination);
            throw new RuntimeException('图片缓存校验失败');
        }

        @chmod($destination, 0644);
    }

    private function installView(string $objectPath, string $viewPath): void
    {
        $temporary = dirname($viewPath).DIRECTORY_SEPARATOR.'.tmp-'.bin2hex(random_bytes(8));

        if (! @link($objectPath, $temporary)) {
            $source = fopen($objectPath, 'rb');
            $target = fopen($temporary, 'xb');
            if (! is_resource($source) || ! is_resource($target)) {
                if (is_resource($source)) {
                    fclose($source);
                }
                if (is_resource($target)) {
                    fclose($target);
                }
                @unlink($temporary);
                throw new RuntimeException('无法创建图片公开视图');
            }
            try {
                while (! feof($source)) {
                    $chunk = fread($source, 65536);
                    if ($chunk === false) {
                        throw new RuntimeException('读取图片对象失败');
                    }
                    if ($chunk !== '') {
                        $this->writeAll($target, $chunk);
                    }
                }
                fflush($target);
            } finally {
                fclose($source);
                fclose($target);
            }
        }

        @chmod($temporary, 0644);
        if (! @rename($temporary, $viewPath)) {
            @unlink($temporary);
            throw new RuntimeException('无法替换图片公开视图');
        }
    }

    private function recordView(
        array &$index,
        Image $image,
        ImageObject $object,
        string $objectPath,
        string $view
    ): void {
        $bytes = $this->objectCacheBytes($image, $object, $objectPath);

        if ($bytes === 0) {
            unset($index['objects'][$this->indexKey($object)]);

            return;
        }

        $this->recordIndexEntry($index, $object, $objectPath, $view);
    }

    private function recordIndexEntry(array &$index, ImageObject $object, string $objectPath, string $view): void
    {
        $key = $this->indexKey($object);
        $entry = $index['objects'][$key] ?? [
            'object' => $this->relativeObjectPath($object),
            'bytes' => (int) $object->byte_size,
            'views' => [],
            'updated' => time(),
        ];

        $entry['object'] = $this->relativeObjectPath($object);
        $entry['bytes'] = (int) $object->byte_size;
        $entry['views'] = array_values(array_unique(array_merge($entry['views'] ?? [], [$view])));
        $entry['updated'] = time();
        $index['objects'][$key] = $entry;
    }

    private function objectCacheBytes(Image $image, ImageObject $object, string $objectPath): int
    {
        if ((int) ($image->strategy->key ?? 0) !== StrategyKey::Local) {
            return (int) $object->byte_size;
        }

        $source = $this->localSourcePath($image);
        if ($source === null) {
            return (int) $object->byte_size;
        }

        $a = @stat($source);
        $b = @stat($objectPath);
        if ($a !== false && $b !== false && $a['dev'] === $b['dev'] && $a['ino'] === $b['ino']) {
            return 0;
        }

        return (int) $object->byte_size;
    }

    private function enforceLimitLocked(array &$index, ?string $keep = null): void
    {
        $limit = max(0, (int) config('image_delivery.cache_limit_bytes', 256 * 1024 * 1024));
        $total = 0;
        foreach ($index['objects'] as $entry) {
            $total += max(0, (int) ($entry['bytes'] ?? 0));
        }

        if ($total <= $limit) {
            return;
        }

        uasort($index['objects'], static function ($a, $b) {
            return ((int) ($a['updated'] ?? 0)) <=> ((int) ($b['updated'] ?? 0));
        });

        foreach ($index['objects'] as $key => $entry) {
            if ($total <= $limit) {
                break;
            }
            if ($limit > 0 && $keep !== null && $key === $keep) {
                continue;
            }
            if ($limit > 0 && (int) ($entry['updated'] ?? 0) > time() - 60) {
                // Do not evict a view while PHP may still be handing its
                // X-Accel-Redirect response to this Nginx worker.
                continue;
            }

            foreach ($entry['views'] ?? [] as $view) {
                if ($this->validViewBasename($view)) {
                    @unlink($this->publicRoot().DIRECTORY_SEPARATOR.$view);
                }
            }

            $objectPath = $this->objectPathFromEntry($entry);
            if ($objectPath !== null) {
                @unlink($objectPath);
            }

            if ($objectPath === null || ! is_file($objectPath)) {
                $total -= max(0, (int) ($entry['bytes'] ?? 0));
                unset($index['objects'][$key]);
            }
        }
    }

    private function withIndex(callable $callback)
    {
        $this->ensureDirectory($this->root());
        $lock = @fopen($this->root().DIRECTORY_SEPARATOR.'cache.lock', 'c+b');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('无法锁定图片交付缓存索引');
        }

        $index = $this->readIndex();

        try {
            $result = $callback($index);
            try {
                $this->writeIndex($index);
            } catch (\Throwable $e) {
                // The index is an eviction aid, not source-of-truth metadata.
                // A read-only/full cache must never turn a successful publish or
                // delete into an application error; maintenance rebuilds it.
                Log::warning('图片交付缓存索引写入失败', ['error' => $e->getMessage()]);
            }

            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function readIndex(): array
    {
        $path = $this->root().DIRECTORY_SEPARATOR.'cache-index.json';
        if (! is_file($path)) {
            return ['objects' => []];
        }

        $decoded = json_decode((string) @file_get_contents($path), true);
        if (! is_array($decoded) || ! is_array($decoded['objects'] ?? null)) {
            return ['objects' => []];
        }

        return $decoded;
    }

    private function writeIndex(array $index): void
    {
        $path = $this->root().DIRECTORY_SEPARATOR.'cache-index.json';
        $temporary = $this->root().DIRECTORY_SEPARATOR.'.cache-index.'.bin2hex(random_bytes(6));
        $json = json_encode($index, JSON_UNESCAPED_SLASHES);

        if ($json === false || file_put_contents($temporary, $json, LOCK_EX) === false) {
            @unlink($temporary);
            throw new RuntimeException('无法写入图片交付缓存索引');
        }

        @chmod($temporary, 0644);
        if (! @rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('无法替换图片交付缓存索引');
        }
    }

    public function localSourcePath(Image $image): ?string
    {
        if (! $image->strategy || (int) $image->strategy->key !== StrategyKey::Local) {
            return null;
        }

        $root = (string) $image->strategy->configs->get(LocalOption::Root);
        $root = $root !== '' ? $root : (string) config('filesystems.disks.uploads.root');
        $realRoot = realpath($root);
        if ($realRoot === false) {
            return null;
        }

        $relative = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $image->pathname);
        $real = realpath($realRoot.DIRECTORY_SEPARATOR.$relative);
        if ($real === false || ! is_file($real)) {
            return null;
        }

        $prefix = rtrim($realRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        if ($real !== $realRoot && strpos($real, $prefix) !== 0) {
            return null;
        }

        return $real;
    }

    private function objectPath(ImageObject $object): string
    {
        return $this->root().DIRECTORY_SEPARATOR.'objects'.DIRECTORY_SEPARATOR
            .(int) $object->strategy_id.DIRECTORY_SEPARATOR
            .substr($object->sha256, 0, 2).DIRECTORY_SEPARATOR
            .$object->sha256;
    }

    private function objectPathFromEntry(array $entry): ?string
    {
        $relative = (string) ($entry['object'] ?? '');
        if (! preg_match('#^[0-9]+/[0-9a-f]{2}/[0-9a-f]{64}$#', $relative)) {
            return null;
        }

        return $this->root().DIRECTORY_SEPARATOR.'objects'.DIRECTORY_SEPARATOR
            .str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private function relativeObjectPath(ImageObject $object): string
    {
        return (int) $object->strategy_id.'/'.substr($object->sha256, 0, 2).'/'.$object->sha256;
    }

    private function indexKey(ImageObject $object): string
    {
        return (int) $object->strategy_id.':'.$object->sha256;
    }

    private function root(): string
    {
        $path = (string) config('image_delivery.root', storage_path('app/image-delivery'));

        return rtrim($path !== '' ? $path : storage_path('app/image-delivery'), '/\\');
    }

    private function publicRoot(): string
    {
        $path = (string) config('image_delivery.public_root', storage_path('app/public-images'));

        return rtrim($path !== '' ? $path : storage_path('app/public-images'), '/\\');
    }

    private function ensureDirectory(string $path): void
    {
        if (is_dir($path)) {
            return;
        }
        if (! @mkdir($path, 0755, true) && ! is_dir($path)) {
            throw new RuntimeException('无法创建图片交付目录：'.$path);
        }
    }

    private function validSha256(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-f]{64}$/', $value);
    }

    private function validViewBasename(string $value): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9]{1,64}\.(?:'.implode('|', self::EXTENSIONS).')$/', $value);
    }

    private function tombstonePath(string $viewName): string
    {
        return $this->root().DIRECTORY_SEPARATOR.'tombstones'.DIRECTORY_SEPARATOR.$viewName;
    }

    private function writeAll($stream, string $data): void
    {
        $offset = 0;
        $length = strlen($data);

        while ($offset < $length) {
            $written = fwrite($stream, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('写入图片交付文件失败');
            }
            $offset += $written;
        }
    }
}
