<?php

namespace App\Http\Controllers;

use App\Enums\GroupConfigKey;
use App\Enums\StrategyKey;
use App\Enums\UserStatus;
use App\Exceptions\UploadException;
use App\Http\Result;
use App\Models\Group;
use App\Models\Image;
use App\Models\User;
use App\Services\ImageDelivery;
use App\Services\ImageService;
use App\Utils;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;
use League\Flysystem\FilesystemException;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Controller extends BaseController
{
    use AuthorizesRequests, DispatchesJobs, ValidatesRequests, Result;

    public function install(Request $request): View|Response
    {
        if (file_exists(base_path('installed.lock'))) {
            if ($request->expectsJson()) {
                return $this->fail('Already installed. if you want to reinstall, please remove installed.lock file.');
            }
            abort(404);
        }

        $extensions = collect([
            ['name' => 'BCMath', 'intro' => '数学精度处理拓展'],
            ['name' => 'Ctype', 'intro' => '字符类型检测拓展'],
            ['name' => 'DOM', 'intro' => 'DOM 对象模型，用于处理文档元素'],
            ['name' => 'Fileinfo', 'intro' => '获取文件信息拓展'],
            ['name' => 'JSON', 'intro' => 'JavaScript 对象符号（JSON）'],
            ['name' => 'Mbstring', 'intro' => '多字节字符串处理拓展'],
            ['name' => 'OpenSSL', 'intro' => '加密拓展'],
            ['name' => 'PCRE', 'intro' => '正则表达式拓展'],
            ['name' => 'PDO', 'intro' => '数据库拓展'],
            ['name' => 'Tokenizer', 'intro' => '令牌处理拓展'],
            ['name' => 'XML', 'intro' => 'Xml 解析器'],
            ['name' => 'Imagick', 'intro' => '高性能图片处理拓展'],
        ])->transform(function ($item) {
            $item['result'] = extension_loaded(strtolower($item['name']));
            return $item;
        })->push([
            'name' => 'putenv、getenv 函数',
            'intro' => '设置和获取环境变量函数',
            'result' => function_exists('putenv') && function_exists('getenv'),
        ])->push([
            'name' => 'exec、shell_exec 函数',
            'intro' => '执行外部命令',
            'result' => function_exists('exec') && function_exists('shell_exec'),
        ])->push([
            'name' => 'chmod、chown、fileperms 函数',
            'intro' => '设置和获取文件、文件夹权限函数',
            'result' => function_exists('chmod') && function_exists('chown') && function_exists('fileperms'),
        ])->push([
            'name' => 'PHP >= 8.0.2',
            'intro' => '最低要求 PHP 8.0.2 版本',
            'result' => phpversion() >= 8,
        ]);

        $status = ! $extensions->where('result', false)->isNotEmpty();

        if ($request->method() === 'POST') {
            try {
                $request->validate([
                    'account.email' => 'required|email',
                    'account.password' => 'required|between:8,32'
                ], [], [
                    'account.email' => '管理员账号邮箱',
                    'account.password' => '管理员账号密码'
                ]);

                $data = collect($request->only([
                    'connection', 'host', 'port', 'database', 'username', 'password',
                ]))->transform(fn($item, $key) => ['--'.$key => $item])->collapse();
                $output = new BufferedOutput();
                $exitCode = Artisan::call('lsky:install', $data->toArray(), $output);
                if ($exitCode) {
                    throw new \Exception(str_replace(PHP_EOL, '<br/>', $output->fetch()));
                }
                $user = new User([
                    'name' => '超级管理员',
                    'email' => $request->input('account.email'),
                    'password' => Hash::make($request->input('account.password')),
                    'registered_ip' => $request->ip(),
                ]);
                $user->group_id = Group::query()->first()['id'];
                $user->is_adminer = true;
                $user->status = UserStatus::Normal;
                $user->email_verified_at = date('Y-m-d H:i:s');
                $user->save();
            } catch (\Throwable $e) {
                @unlink(base_path('installed.lock'));
                Utils::e($e, '执行安装程序时出现异常');
                return $this->fail($e->getMessage());
            }
            return $this->success();
        }

        return view('install', compact('extensions', 'status'));
    }

    public function upload(Request $request, ImageService $service): Response
    {
        try {
            $image = $service->store($request);
        } catch (UploadException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            Utils::e($e, 'Web 上传文件时发生异常');
            if (config('app.debug')) {
                return $this->fail($e->getMessage());
            }
            return $this->fail('服务异常，请稍后再试');
        }
        return $this->success('上传成功', $image->setAppends(['pathname', 'links'])->only(
            'id', 'pathname', 'origin_name', 'size', 'mimetype', 'md5', 'sha1', 'links'
        ));
    }

    /**
     * 图片代理输出：`GET /{key}.{extension}` 的唯一处理器。
     *
     * 全站图片都走这里（`Image::url()` 恒返回本站地址），所以这条路径是全站最大流量入口。
     * 启用回源缓存时读取完整原件，其余请求直接流式输出。
     */
    public function output(Request $request, ImageDelivery $delivery): Response|StreamedResponse
    {
        /** @var Image $image */
        $image = Image::query()
            ->with(['group', 'strategy', 'object'])
            ->where('key', $request->route('key'))
            ->where('extension', strtolower($request->route('extension')))
            ->firstOr(fn() => abort(404));

        // 策略可能已被删除（StrategyController::delete 会把 strategy_id 置 null），
        // 这种图取不到后端适配器 —— 直接 404，否则 filesystem() 会抛 TypeError（500）。
        if (is_null($image->strategy) || is_null($image->group)) {
            abort(404);
        }
        if ($delivery->isTombstoned($image)) {
            abort(404);
        }

        $extension = $image->extension;
        $configs = $image->group->configs;
        $mimetype = self::MIME_TYPES[$extension] ?? 'application/octet-stream';

        if ($delivery->enabled() && $image->object !== null) {
            $published = $delivery->publishedPath($image);

            // A local miss is a cheap hardlink, not a second disk copy. Publish
            // first and let the proxy send the bytes when X-Accel is available.
            if ($published === null && (int) $image->strategy->key === StrategyKey::Local) {
                try {
                    $delivery->publish($image);
                    $published = $delivery->publishedPath($image);
                } catch (\Throwable $e) {
                    Utils::e($e, '本地图片发布直接交付视图失败');
                }
            }

            if ($published !== null) {
                $headers = $this->imageHeaders($image, $published);
                if ($this->isNotModified($request, $headers['ETag'], (int) @filemtime($published))) {
                    return response('', 304, $headers);
                }

                $internal = $delivery->internalUri($image);
                if ($delivery->accelEnabled() && $internal !== null) {
                    return response('', 200, $headers + [
                        'Content-Type' => $mimetype,
                        'X-Accel-Redirect' => $internal,
                    ]);
                }

                return $this->streamPath($published, $headers + ['Content-Type' => $mimetype]);
            }
        }

        $headers = $this->imageHeaders($image);
        if ($this->isNotModified($request, $headers['ETag'], null)) {
            return response('', 304, $headers);
        }

        $cacheTtl = (int)$configs->get(GroupConfigKey::ImageCacheTtl, 0);
        // 只给远端存储做服务端缓存：本地策略直接流式读盘，缓存只会白占一份磁盘。
        $useCache = ($image->object === null || ! $delivery->enabled())
            && $cacheTtl > 0
            && in_array($image->strategy->key, [StrategyKey::Webdav, StrategyKey::OpenList], true);

        if ($useCache) {
            // 回源缓存需要把整个文件读入内存。
            @ini_set('memory_limit', '512M');

            $cacheKey = $image->contentCacheKey();
            $contents = Cache::get($cacheKey);

            if (is_null($contents)) {
                try {
                    $contents = $image->filesystem()->read($image->pathname);
                } catch (FilesystemException $e) {
                    Utils::e($e, '图片输出时出现异常');
                    abort(404);
                }
                Cache::put($cacheKey, $contents, $cacheTtl);
            }

            return response($contents, 200, $headers + ['Content-Type' => $mimetype]);
        }

        // 流式分支：必须在 return 之前把流打开 —— 远端 401/404 还能 abort(404)，
        // 放进回调里再抛异常时响应头已经发出去了，只能吐半个文件。
        $stream = null;
        $lastError = null;
        $readPaths = array_values(array_unique(array_filter([
            $image->object?->source_path,
            $image->pathname,
        ])));
        foreach ($readPaths as $readPath) {
            try {
                $stream = $image->filesystem()->readStream($readPath);
                if (is_resource($stream)) {
                    break;
                }
            } catch (FilesystemException $e) {
                $lastError = $e;
            }
        }
        if (! is_resource($stream)) {
            if ($lastError !== null) {
                Utils::e($lastError, '图片输出时出现异常');
            }
            abort(404);
        }

        if ($delivery->enabled() && $image->object !== null && (int) $image->strategy->key !== StrategyKey::Local) {
            return $this->streamAndCache($image, $stream, $headers + ['Content-Type' => $mimetype], $delivery);
        }

        return response()->stream(function () use ($stream) {
            if (is_resource($stream)) {
                fpassthru($stream);
                fclose($stream);
            }
        }, 200, $headers + ['Content-Type' => $mimetype]);
    }

    private function streamPath(string $path, array $headers): StreamedResponse
    {
        return response()->stream(function () use ($path) {
            $stream = @fopen($path, 'rb');
            if (is_resource($stream)) {
                fpassthru($stream);
                fclose($stream);
            }
        }, 200, $headers);
    }

    /**
     * Stream a cold remote read to the client and, independently, to a
     * checksum-verified temporary file. Cache failures never truncate or fail
     * the client response; only a complete, matching object is published.
     */
    private function streamAndCache(
        Image $image,
        $stream,
        array $headers,
        ImageDelivery $delivery
    ): StreamedResponse {
        return response()->stream(function () use ($image, $stream, $delivery) {
            $temporary = null;
            $cache = null;
            $hash = hash_init('sha256');
            $size = 0;
            $cacheHealthy = true;

            if (! is_resource($stream)) {
                return;
            }

            try {
                $temporary = $delivery->temporaryFile('cold-');
                $cache = @fopen($temporary, 'xb');
                if (! is_resource($cache)) {
                    $cache = null;
                    $cacheHealthy = false;
                }
            } catch (\Throwable $cacheError) {
                $temporary = null;
                $cache = null;
                $cacheHealthy = false;
                Utils::e($cacheError, '创建远端图片回填临时文件失败');
            }

            try {
                while (! feof($stream) && ! connection_aborted()) {
                    $chunk = fread($stream, 65536);
                    if ($chunk === false) {
                        break;
                    }
                    if ($chunk === '') {
                        continue;
                    }

                    echo $chunk;
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    flush();

                    hash_update($hash, $chunk);
                    $size += strlen($chunk);

                    if ($cacheHealthy && is_resource($cache)) {
                        $offset = 0;
                        while ($offset < strlen($chunk)) {
                            $written = fwrite($cache, substr($chunk, $offset));
                            if ($written === false || $written === 0) {
                                $cacheHealthy = false;
                                break;
                            }
                            $offset += $written;
                        }
                    }
                }

                $digest = hash_final($hash);
                if (is_resource($cache)) {
                    fflush($cache);
                    fclose($cache);
                    $cache = null;
                }

                if (
                    $cacheHealthy
                    && ! connection_aborted()
                    && $size === (int) $image->object->byte_size
                    && hash_equals((string) $image->object->sha256, $digest)
                    && $temporary !== null
                ) {
                    $delivery->publish($image, $temporary, true);
                }
            } catch (\Throwable $e) {
                Utils::e($e, '远端图片流式回填缓存失败');
            } finally {
                if (is_resource($cache)) {
                    fclose($cache);
                }
                if (is_resource($stream)) {
                    fclose($stream);
                }
                if ($temporary !== null && is_file($temporary)) {
                    @unlink($temporary);
                }
            }
        }, 200, $headers);
    }

    /**
     * 扩展名 → Content-Type 白名单。
     *
     * 刻意不用库里存的 `mimetype`：同源代理下，一个伪装成 jpg 的 HTML 会变成同源 XSS，
     * 白名单 + nosniff 才挡得住（扩展名本身还受 routes/image.php 的后缀过滤）。
     */
    private const MIME_TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'bmp' => 'image/bmp',
        'ico' => 'image/x-icon',
        'tif' => 'image/tiff',
        'tiff' => 'image/tiff',
        'psd' => 'image/vnd.adobe.photoshop',
    ];

    /**
     * 代理响应的缓存头。
     *
     * 不能指望路由上的 `cache.headers` 中间件：Laravel 9 的 SetCacheHeaders 在
     * `! $response->getContent()` 时直接返回，而 StreamedResponse::getContent() 恒为 false
     * ⇒ 流式响应拿不到任何缓存头。所以这里显式给。
     */
    private function imageHeaders(Image $image, ?string $published = null): array
    {
        $etag = '"raw-'.$image->md5.'"';
        if ($published !== null) {
            $stat = @stat($published);
            if ($stat !== false) {
                // Matches Nginx's ngx_http_set_etag(): hex(mtime)-hex(size).
                $etag = sprintf('"%x-%x"', $stat['mtime'], $stat['size']);
            }
        }

        return [
            'ETag' => $etag,
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Accept-Ranges' => 'none',
        ];
    }

    private function isNotModified(Request $request, string $etag, ?int $lastModified): bool
    {
        $ifNoneMatch = $request->headers->get('If-None-Match');
        if ($ifNoneMatch !== null) {
            foreach (explode(',', $ifNoneMatch) as $candidate) {
                $candidate = trim($candidate);
                if ($candidate === '*') {
                    return true;
                }
                if (preg_match('/^(?:W\/)?"(?:.*)"$/', $candidate)) {
                    $candidate = preg_replace('/^W\//', '', $candidate);
                }
                if (hash_equals($etag, (string) $candidate)) {
                    return true;
                }
            }

            return false;
        }

        $ifModifiedSince = $request->headers->get('If-Modified-Since');
        if ($lastModified !== null && $ifModifiedSince !== null) {
            $since = strtotime($ifModifiedSince);

            return $since !== false && $lastModified <= $since;
        }

        return false;
    }
}
