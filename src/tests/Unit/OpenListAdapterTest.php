<?php

namespace Tests\Unit;

use App\Support\OpenListAdapter;
use App\Support\OpenListClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use League\Flysystem\Config;
use PHPUnit\Framework\TestCase;

class OpenListAdapterTest extends TestCase
{
    public function testLargeStreamUsesMultipartApiAndEncodedPath(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            $this->json(['code' => 200, 'data' => [
                'upload_id' => 'session-1', 'state' => 'receiving', 'chunk_size' => 2,
                'total_chunks' => 2, 'received' => [],
            ]]),
            $this->json(['code' => 200, 'data' => []]),
            $this->json(['code' => 200, 'data' => []]),
            $this->json(['code' => 200, 'data' => ['state' => 'completed']]),
        ]));
        $stack->push(Middleware::history($history));
        $client = new OpenListClient(new Client(['handler' => $stack]), 'https://list.example/base/', 'secret-token');
        $adapter = new OpenListAdapter($client, '/图库', 2);
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'abcd');
        rewind($stream);

        $adapter->writeStream('2026/雪.jpg', $stream, new Config(['md5' => md5('abcd')]));

        self::assertCount(4, $history);
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('https://list.example/base/api/fs/multipart/init', (string) $history[0]['request']->getUri());
        self::assertSame('/%E5%9B%BE%E5%BA%93/2026/%E9%9B%AA.jpg', $history[0]['request']->getHeaderLine('File-Path'));
        self::assertSame(md5('abcd'), $history[0]['request']->getHeaderLine('X-File-Md5'));
        self::assertSame('0', $history[1]['request']->getHeaderLine('X-Chunk-Index'));
        self::assertSame('1', $history[2]['request']->getHeaderLine('X-Chunk-Index'));
        self::assertSame('secret-token', $history[0]['request']->getHeaderLine('Authorization'));
        self::assertIsResource($stream, 'Flysystem retains ownership of the caller stream');
        fclose($stream);
    }

    public function testDisabledChunkingUsesSinglePut(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([$this->json(['code' => 200, 'data' => []])]));
        $stack->push(Middleware::history($history));
        $adapter = new OpenListAdapter(
            new OpenListClient(new Client(['handler' => $stack]), 'https://list.example/', 'secret'),
            '', 0,
        );
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'image');
        rewind($stream);
        $adapter->writeStream('image.jpg', $stream, new Config());
        self::assertCount(1, $history);
        self::assertSame('PUT', $history[0]['request']->getMethod());
        self::assertStringEndsWith('/api/fs/put', (string) $history[0]['request']->getUri());
        self::assertIsResource($stream, 'Flysystem retains ownership of the caller stream');
        fclose($stream);
    }

    public function testMultipartFailureAttemptsAbort(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            $this->json(['code' => 200, 'data' => [
                'upload_id' => 'session-2', 'state' => 'receiving', 'chunk_size' => 2,
                'total_chunks' => 2, 'received' => [],
            ]]),
            new Response(403, [], 'denied'),
            $this->json(['code' => 200, 'data' => []]),
        ]));
        $stack->push(Middleware::history($history));
        $adapter = new OpenListAdapter(
            new OpenListClient(new Client(['handler' => $stack]), 'https://list.example/', 'secret'),
            '', 2,
        );
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, 'abcd');
        rewind($stream);
        try {
            $adapter->writeStream('image.jpg', $stream, new Config());
            self::fail('Expected a write failure');
        } catch (\League\Flysystem\UnableToWriteFile) {
            self::assertIsResource($stream, 'Flysystem retains ownership after a failed write');
            self::assertSame('POST', $history[2]['request']->getMethod());
            self::assertStringEndsWith('/api/fs/multipart/abort', (string) $history[2]['request']->getUri());
        } finally {
            fclose($stream);
        }
    }

    private function json(array $payload): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
