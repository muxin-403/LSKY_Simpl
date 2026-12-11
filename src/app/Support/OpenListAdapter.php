<?php

namespace App\Support;

use App\Exceptions\StorageHttpException;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCheckExistence;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

final class OpenListAdapter implements FilesystemAdapter
{
    private const RETRYABLE_STATUSES = [0, 408, 409, 423, 429, 500, 502, 503, 504];

    public function __construct(
        private readonly OpenListClient $client,
        private readonly string $prefix,
        private readonly int $chunkSize,
    ) {}

    public function write(string $path, string $contents, Config $config): void
    {
        $stream = Utils::streamFor($contents);
        try {
            $this->upload($path, $stream, $config);
        } finally {
            $stream->close();
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $stream = null;
        try {
            if (! is_resource($contents)) {
                throw UnableToWriteFile::atLocation($path, 'OpenList 写入需要 PHP 流资源');
            }
            $stream = Utils::streamFor($contents);
            if ($stream->isSeekable() && $stream->getSize() !== null) {
                $this->upload($path, $stream, $config);
            } else {
                // A retry must reread exactly the same bytes; spool one-shot streams to disk.
                $temporary = Utils::tryFopen('php://temp/maxmemory:1048576', 'w+b');
                $spooled = Utils::streamFor($temporary);
                try {
                    if (stream_copy_to_stream($contents, $temporary) === false) {
                        throw new RuntimeException('无法缓存 OpenList 上传流');
                    }
                    $this->upload($path, $spooled, $config);
                } finally {
                    $spooled->close();
                }
            }
        } catch (UnableToWriteFile $e) {
            throw $e;
        } catch (Throwable $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        } finally {
            // Flysystem keeps ownership of an incoming resource, even when a write fails.
            if ($stream !== null) {
                $stream->detach();
            }
        }
    }

    private function upload(string $path, StreamInterface $stream, Config $config): void
    {
        try {
            $size = $stream->getSize();
            if ($size === null || $size < 0) {
                throw new RuntimeException('无法取得 OpenList 上传文件大小');
            }
            $stream->rewind();
            $headers = [
                'File-Path' => implode('/', array_map('rawurlencode', explode('/', $this->remotePath($path)))),
                'Content-Type' => 'application/octet-stream',
            ];

            if ($this->chunkSize <= 0 || $size <= $this->chunkSize) {
                $this->client->request('PUT', 'put', [
                    'headers' => $headers + ['Content-Length' => (string) $size, 'As-Task' => 'false'],
                    'body' => $stream,
                ]);
                return;
            }

            $this->multipart($stream, $size, $headers, $config);
        } catch (Throwable $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    private function multipart(StreamInterface $stream, int $size, array $headers, Config $config): void
    {
        $headers += ['X-File-Size' => (string) $size, 'X-Chunk-Size' => (string) $this->chunkSize];
        foreach (['md5' => 32, 'sha1' => 40] as $algorithm => $length) {
            $hash = $config->get($algorithm);
            if (is_string($hash) && strlen($hash) === $length && ctype_xdigit($hash)) {
                $headers['X-File-'.ucfirst($algorithm)] = strtolower($hash);
            }
        }
        $session = $this->client->request('POST', 'multipart/init', ['headers' => $headers]);
        $uploadId = $session['upload_id'] ?? null;
        if (! is_string($uploadId) || $uploadId === '' || preg_match('/[\x00-\x20\x7f]/', $uploadId)) {
            throw new RuntimeException('OpenList 未返回有效的分片上传会话 ID');
        }
        $sessionHeaders = ['X-Upload-Id' => $uploadId];

        try {
            $chunkSize = $session['chunk_size'] ?? null;
            $total = $session['total_chunks'] ?? null;
            if (! is_int($chunkSize) || $chunkSize <= 0 || $total !== intdiv($size - 1, $chunkSize) + 1) {
                throw new RuntimeException('OpenList 返回的分片大小或数量无效');
            }

            $received = $this->receivedRanges($session['received'] ?? [], $total);
            $rangeIndex = 0;
            for ($index = 0; $index < $total && ($session['state'] ?? null) !== 'completed'; $index++) {
                while (isset($received[$rangeIndex]) && $received[$rangeIndex][1] < $index) {
                    $rangeIndex++;
                }
                if (isset($received[$rangeIndex]) && $received[$rangeIndex][0] <= $index) {
                    continue;
                }
                $offset = $index * $chunkSize;
                $length = min($chunkSize, $size - $offset);
                $session = $this->sendChunk($stream, $offset, $length, $sessionHeaders + ['X-Chunk-Index' => (string) $index]);
            }

            $result = $this->client->request('POST', 'multipart/complete', ['headers' => $sessionHeaders]);
            if (($result['state'] ?? null) !== 'completed') {
                throw new RuntimeException('OpenList 未确认分片上传完成');
            }
        } catch (Throwable $e) {
            try {
                $this->client->request('POST', 'multipart/abort', ['headers' => $sessionHeaders]);
            } catch (Throwable) {
                // Keep the original error. OpenList will expire an abandoned session.
            }
            throw $e;
        }
    }

    private function receivedRanges(mixed $ranges, int $total): array
    {
        if (! is_array($ranges)) {
            throw new RuntimeException('OpenList 返回的已接收分片范围无效');
        }
        foreach ($ranges as $range) {
            if (! is_array($range) || ! array_is_list($range) || count($range) !== 2
                || ! is_int($range[0]) || ! is_int($range[1]) || $range[0] < 0 || $range[1] < $range[0] || $range[1] >= $total) {
                throw new RuntimeException('OpenList 返回的已接收分片范围无效');
            }
        }
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        return $ranges;
    }

    private function sendChunk(StreamInterface $stream, int $offset, int $length, array $headers): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->client->request('PUT', 'multipart/chunk', [
                    'headers' => $headers + ['Content-Length' => (string) $length, 'Content-Type' => 'application/octet-stream'],
                    'body' => new LimitStream($stream, $length, $offset),
                ]);
            } catch (StorageHttpException $e) {
                if ($attempt >= 3 || ! in_array($e->getHttpStatus(), self::RETRYABLE_STATUSES, true)) {
                    throw $e;
                }
                usleep(200_000 * $attempt);
            }
        }
    }

    private function remotePath(string $path): string
    {
        return '/'.implode('/', array_filter([trim($this->prefix, '/'), trim($path, '/')], static fn ($segment) => $segment !== ''));
    }

    private function metadata(string $path): array
    {
        return $this->client->request('POST', 'get', ['json' => ['path' => $this->remotePath($path)]]);
    }

    public function fileExists(string $path): bool
    {
        return $this->exists($path, false);
    }

    public function directoryExists(string $path): bool
    {
        return $this->exists($path, true);
    }

    private function exists(string $path, bool $directory): bool
    {
        try {
            return ($this->metadata($path)['is_dir'] ?? null) === $directory;
        } catch (StorageHttpException $e) {
            if ($e->getHttpStatus() === 404) {
                return false;
            }
            throw UnableToCheckExistence::forLocation($path, $e);
        } catch (Throwable $e) {
            throw UnableToCheckExistence::forLocation($path, $e);
        }
    }

    public function read(string $path): string
    {
        $body = $this->readBody($path);
        try {
            return $body->getContents();
        } catch (Throwable $e) {
            throw UnableToReadFile::fromLocation($path, '读取 OpenList 文件内容失败', $e);
        } finally {
            $body->close();
        }
    }

    /** @return resource */
    public function readStream(string $path)
    {
        $resource = $this->readBody($path)->detach();
        if (! is_resource($resource)) {
            throw UnableToReadFile::fromLocation($path, 'OpenList 文件响应没有可读取的流');
        }
        return $resource;
    }

    private function readBody(string $path): StreamInterface
    {
        try {
            $url = $this->metadata($path)['raw_url'] ?? null;
            if (! is_string($url) || $url === '') {
                throw new RuntimeException('OpenList 未返回文件下载地址');
            }
            return $this->client->download($url);
        } catch (Throwable $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }
    }

    private function remove(string $path): void
    {
        $remote = $this->remotePath($path);
        if ($path === '' || $remote === '/') {
            throw new RuntimeException('不能删除 OpenList 策略根目录');
        }
        try {
            $this->client->request('POST', 'remove', ['json' => ['dir' => dirname($remote), 'names' => [basename($remote)]]]);
        } catch (StorageHttpException $e) {
            if ($e->getHttpStatus() !== 404) {
                throw $e;
            }
        }
    }

    public function delete(string $path): void
    {
        try {
            $this->remove($path);
        } catch (Throwable $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function deleteDirectory(string $path): void
    {
        try {
            $this->remove($path);
        } catch (Throwable $e) {
            throw UnableToDeleteDirectory::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function createDirectory(string $path, Config $config): void
    {
        try {
            $this->client->request('POST', 'mkdir', ['json' => ['path' => $this->remotePath($path)]]);
        } catch (Throwable $e) {
            throw UnableToCreateDirectory::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function fileSize(string $path): FileAttributes
    {
        try {
            $size = $this->metadata($path)['size'] ?? null;
            if (! is_int($size) || $size < 0) {
                throw new RuntimeException('OpenList 未返回文件大小');
            }
            return new FileAttributes($path, $size);
        } catch (Throwable $e) {
            throw UnableToRetrieveMetadata::fileSize($path, $e->getMessage(), $e);
        }
    }

    public function lastModified(string $path): FileAttributes
    {
        try {
            $modified = $this->metadata($path)['modified'] ?? null;
            if (! is_string($modified) || ($time = strtotime($modified)) === false) {
                throw new RuntimeException('OpenList 未返回文件修改时间');
            }
            return new FileAttributes($path, lastModified: $time);
        } catch (Throwable $e) {
            throw UnableToRetrieveMetadata::lastModified($path, $e->getMessage(), $e);
        }
    }

    public function mimeType(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::mimeType($path, 'OpenList 元数据不提供 MIME 类型');
    }

    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, '文件可见性由 OpenList 管理');
    }

    public function visibility(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::visibility($path, '文件可见性由 OpenList 管理');
    }

    public function listContents(string $path, bool $deep): iterable
    {
        throw UnableToListContents::atLocation($path, $deep, new RuntimeException('图床的 OpenList 驱动不支持列目录'));
    }

    public function move(string $source, string $destination, Config $config): void
    {
        throw UnableToMoveFile::fromLocationTo($source, $destination, new RuntimeException('图床的 OpenList 驱动不支持移动文件'));
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        throw UnableToCopyFile::fromLocationTo($source, $destination, new RuntimeException('图床的 OpenList 驱动不支持复制文件'));
    }
}
