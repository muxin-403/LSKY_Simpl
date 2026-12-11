<?php

namespace App\Support;

use App\Exceptions\StorageHttpException;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class OpenListClient
{
    private readonly string $baseUri;

    public function __construct(
        private readonly ClientInterface $http,
        string $baseUri,
        private readonly string $token,
    ) {
        $this->baseUri = rtrim($baseUri, '/').'/';
    }

    public function request(string $method, string $endpoint, array $options = []): array
    {
        $options['headers']['Authorization'] = $this->token;
        $options['headers']['Accept'] = 'application/json';
        $options['http_errors'] = false;
        $options['allow_redirects'] = false;

        try {
            $response = $this->http->request($method, $this->baseUri.'api/fs/'.$endpoint, $options);
        } catch (TransferException) {
            // Do not attach Guzzle's request/response (which can contain tokens and signed URLs).
            throw new StorageHttpException(0, "OpenList {$endpoint} 网络请求失败");
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new StorageHttpException($status, "OpenList {$endpoint} 返回 HTTP {$status}");
        }

        $payload = json_decode((string) $response->getBody(), true);
        $code = $payload['code'] ?? null;
        if (! is_int($code)) {
            throw new RuntimeException("OpenList {$endpoint} 返回了无效的 API 响应");
        }
        if ($code !== 200) {
            $message = "OpenList {$endpoint} 返回 API {$code}";
            if ($endpoint === 'multipart/init' && ($payload['message'] ?? null) === 'multipart upload is disabled') {
                $message = 'OpenList 未启用分片上传，请在 OpenList 后台启用该功能';
            }
            throw new StorageHttpException($code, $message);
        }

        return is_array($payload['data'] ?? null) ? $payload['data'] : [];
    }

    public function download(string $url): StreamInterface
    {
        try {
            $uri = UriResolver::resolve(new Uri($this->baseUri), new Uri($url));
            if (! in_array($uri->getScheme(), ['http', 'https'], true) || $uri->getHost() === '' || $uri->getUserInfo() !== '') {
                throw new RuntimeException('OpenList 返回了无效的文件下载地址');
            }
            // API tokens must not be sent to provider URLs or their redirect destinations.
            $response = $this->http->request('GET', $uri, [
                'auth' => null,
                'http_errors' => false,
                'allow_redirects' => ['protocols' => ['https', 'http']],
                'stream' => true,
            ]);
        } catch (TransferException | \InvalidArgumentException) {
            throw new RuntimeException('OpenList 文件下载请求失败');
        }

        if ($response->getStatusCode() !== 200) {
            $response->getBody()->close();
            throw new StorageHttpException($response->getStatusCode(), 'OpenList 文件下载失败');
        }

        return $response->getBody();
    }
}
