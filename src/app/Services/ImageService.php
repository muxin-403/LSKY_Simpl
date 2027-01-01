<?php

namespace App\Services;

use AlibabaCloud\Client\AlibabaCloud;
use AlibabaCloud\Green\Green;
use App\Enums\ConfigKey;
use App\Enums\GroupConfigKey;
use App\Enums\ImagePermission;
use App\Enums\Scan\AliyunOption;
use App\Enums\Scan\NsfwJsOption;
use App\Enums\Scan\TencentOption;
use App\Enums\Strategy\LocalOption;
use App\Enums\Strategy\WebDavOption;
use App\Enums\StrategyKey;
use App\Enums\UserConfigKey;
use App\Enums\UserStatus;
use App\Exceptions\UploadException;
use App\Models\Group;
use App\Models\Image;
use App\Models\ImageObject;
use App\Models\Strategy;
use App\Models\User;
use App\Support\OpenListAdapter;
use App\Support\OpenListClient;
use App\Support\Webdav\ResilientWebdavAdapter;
use App\Utils;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\WebDAV\WebDAVAdapter;
use Sabre\DAV\Client;
use TencentCloud\Common\Credential;
use TencentCloud\Common\Profile\ClientProfile;
use TencentCloud\Common\Profile\HttpProfile;
use TencentCloud\Ims\V20201229\ImsClient;
use TencentCloud\Ims\V20201229\Models\ImageModerationRequest;

class ImageService
{
    /**
     * @param  Request  $request
     * @return Image
     * @throws UploadException
     */
    public function store(Request $request): Image
    {
        $file = $request->file('file');

        if (Auth::guest() && !Utils::config(ConfigKey::IsAllowGuestUpload, true)) {
            throw new UploadException('管理员关闭了游客上传');
        }

        $image = new Image();
        /** @var User|null $user */
        $user = $request->user();

        /** @var Group $group */
        $group = ! is_null($user) ? $user->group : Group::query()->where('is_guest', true)->first();
        // 组配置
        $configs = $group->configs;
        // 存储策略
        $strategies = $group->strategies()->get();
        if ($strategies->isEmpty()) {
            throw new UploadException('没有可用的存储，请联系管理员。');
        }

        $extension = strtolower($file->getClientOriginalExtension());

        if (! in_array($extension, $configs->get(GroupConfigKey::AcceptedFileSuffixes))) {
            throw new UploadException('不支持的文件类型');
        }

        $maximumFileSizeKb = (float) $configs->get(GroupConfigKey::MaximumFileSize);
        if ($maximumFileSizeKb !== -1.0 && $file->getSize() / 1024 > $maximumFileSizeKb) {
            throw new UploadException("图片大小超出限制");
        }

        // 图片所属组
        $image->group_id = $group->id;
        // 图片默认权限
        $image->permission = ImagePermission::Private;

        if ($request->has('strategy_id')) {
            if (! $strategy = $strategies->find($request->input('strategy_id'))) {
                throw new UploadException('选定的策略不存在');
            }
        } else {
            // 没有指定则选择第一个策略
            $strategy = $strategies->first();
        }

        $image->strategy_id = $strategy->id;

        // 默认存储策略
        if (! is_null($user)) {
            if (Utils::config(ConfigKey::IsUserNeedVerify) && ! $user->email_verified_at) {
                throw new UploadException('账户未验证');
            }

            if ($user->status !== UserStatus::Normal) {
                throw new UploadException('账号状态异常');
            }

            if ((float) $user->capacity !== -1.0 && $file->getSize() / 1024 + $user->images()->sum('size') > $user->capacity) {
                throw new UploadException('存储空间不足');
            }

            // 图片保存至默认相册(若有)
            if ($albumId = $user->configs->get(UserConfigKey::DefaultAlbum)) {
                if ($user->albums()->where('id', $albumId)->exists()) {
                    $image->album_id = $albumId;
                }
            }

            $image->user_id = $user->id;
            // 用户设置的图片默认权限
            $image->permission = $user->configs->get(UserConfigKey::DefaultPermission, ImagePermission::Private);
        }

        // 上传频率限制
        $this->rateLimiter($configs, $request);

        $filename = $this->replacePathname(
            $configs->get(GroupConfigKey::PathNamingRule).'/'.$configs->get(GroupConfigKey::FileNamingRule), $file,
        );
        $pathname = $filename.".{$extension}";

        [$width, $height] = @getimagesize($file->getRealPath()) ?: [400, 400];
        $fingerprint = $this->fingerprintFile($file->getRealPath());

        $image->fill([
            'md5' => $fingerprint['md5'],
            'sha1' => $fingerprint['sha1'],
            'path' => $configs->get(GroupConfigKey::PathNamingRule) ? dirname($pathname) : '',
            'name' => basename($pathname),
            'origin_name' => $file->getClientOriginalName(),
            'size' => $fingerprint['byte_size'] / 1024,
            'mimetype' => $file->getMimeType(),
            'extension' => strtolower($extension),
            'width' => $width,
            'height' => $height,
            'is_unhealthy' => false,
            'uploaded_ip' => $request->ip(),
        ]);

        $filesystem = new Filesystem($this->getAdapter($strategy));
        $objectService = app(ImageObjectService::class);
        $sourceWritten = false;
        try {
            [$object, $created] = $objectService->claimWithSource(
                $image,
                $fingerprint,
                $pathname,
                function () use ($filesystem, $file, $pathname, $image, $strategy, &$sourceWritten) {
                    $handle = fopen($file, 'rb');
                    $sourceWritten = true;
                    try {
                        $filesystem->writeStream($pathname, $handle, ['md5' => $image->md5, 'sha1' => $image->sha1]);
                    } catch (FilesystemException $e) {
                        Utils::e($e, '保存图片时出现异常');
                        throw new UploadException($this->describeUploadFailure($e, $strategy->key));
                    } finally {
                        if (is_resource($handle)) {
                            fclose($handle);
                        }
                    }
                }
            );
        } catch (UploadException $e) {
            if ($sourceWritten) {
                try {
                    $filesystem->delete($pathname);
                } catch (\Throwable $cleanupError) {
                    Utils::e($cleanupError, '清理失败上传文件时出现异常');
                }
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($sourceWritten) {
                try {
                    $filesystem->delete($pathname);
                } catch (\Throwable $cleanupError) {
                    Utils::e($cleanupError, '清理失败上传文件时出现异常');
                }
            }
            Utils::e($e, '登记图片内容对象时出现异常');
            throw new UploadException('图片记录保存失败');
        }

        if ($sourceWritten && $object->source_path !== $pathname) {
            try {
                $filesystem->delete($pathname);
            } catch (\Throwable $e) {
                Utils::e($e, '清理重复上传文件时出现异常');
            }
        }

        $sourcePath = $object->source_path;
        $image->object_id = $object->id;
        $image->fill([
            'path' => dirname($sourcePath) === '.' ? '' : dirname($sourcePath),
            'name' => basename($sourcePath),
        ]);
        $image->setRelation('object', $object);

        // 增加当前用户的图片数量和相册图片数量
        $updateNum = function ($method) use ($user, $image) {
            DB::transaction(function () use ($method, $user, $image) {
                if (! is_null($user)) {
                    $user->{$method}('image_num');
                }
                if (! is_null($image->album)) {
                    $image->album->{$method}('image_num');
                }
            });
        };

        try {
            if (! $image->save()) {
                throw new \Exception('图片记录保存失败');
            }
            $updateNum('increment');
            try {
                $objectService->releaseReservation($object);
            } catch (\Throwable $releaseError) {
                Utils::e($releaseError, '释放图片对象上传预留失败');
            }
        } catch (\Throwable $e) {
            try {
                $objectService->deleteIfUnreferenced($object);
            } catch (\Throwable $cleanupError) {
                Utils::e($cleanupError, '清理未引用图片对象时出现异常');
            }
            Utils::e($e, '保存图片记录时出现异常');
            throw new UploadException('图片记录保存失败');
        }

        // 图片检测，跳过 tif、ico、psd 格式
        if ($configs->get(GroupConfigKey::IsEnableScan) && ! in_array($extension, ['psd', 'ico', 'tif'])) {
            $scanConfigs = $configs->get(GroupConfigKey::ScanConfigs);
            if ($this->scan(
                driver: $scanConfigs['driver'],
                configs: collect($scanConfigs['drivers'][$scanConfigs['driver']]),
                image: $image,
                file: $file,
            )) {
                // 标记 or 删除
                if ($configs->get(GroupConfigKey::ScannedAction) === 'delete') {
                    app(ImageDeletionService::class)->deleteImages([$image->id]);
                    throw new UploadException('图片涉嫌违规，禁止上传。');
                } else {
                    $image->is_unhealthy = true;
                    $image->save();
                }
            }
        }

        $this->makeThumbnail($image, $file);

        try {
            app(ImageDelivery::class)->publish($image, $file->getRealPath());
        } catch (\Throwable $e) {
            // The published view is a cache. Upload correctness must not depend
            // on it; the first read will rebuild it through the PHP fallback.
            Utils::e($e, '发布图片直接交付视图失败');
        }

        // 上传完成后删除临时文件
        unlink($file->getPathname());

        return $image;
    }

    /**
     * 把「存文件失败」翻译成一句能照着排错的话。
     *
     * 以前这里恒定是 `config('app.debug') ? $e->getMessage() : '图片上传失败'` —— 线上
     * debug 是关的，于是 401/403（密码或权限）、409（路径冲突）、429（限流）、507（容量满）
     * 在用户眼里全长得一样，排查只能去翻日志。现在按异常链里的 HTTP 状态码分流；
     * 取不到状态码就退回原来的通用文案 —— 不猜、也不把内部细节漏出去。
     */
    protected function describeUploadFailure(\Throwable $e, int $strategyKey): string
    {
        if (config('app.debug', false)) {
            return $e->getMessage();
        }

        $status = Utils::httpStatus($e);

        if ($strategyKey === StrategyKey::OpenList) {
            return match (true) {
                str_contains($e->getMessage(), 'OpenList 未启用分片上传') => 'OpenList 未启用分片上传，请在 OpenList 后台启用后重试',
                in_array($status, [401, 403], true) => 'OpenList 拒绝写入：请检查 API 令牌和目标目录权限',
                in_array($status, [404, 405], true) => 'OpenList 上传接口或路径不可用：请检查服务地址、存储路径和 OpenList 版本',
                in_array($status, [408, 409, 423, 429], true) => 'OpenList 暂时无法写入，请稍后重试',
                $status === 507 => 'OpenList 存储空间不足，请释放空间后重试',
                default => 'OpenList 上传失败，请检查服务状态和应用日志',
            };
        }

        return match (true) {
            in_array($status, [401, 403], true)
                => "存储端拒绝访问（HTTP {$status}）：请检查 WebDAV 账号密码，以及该账户对目标目录的写权限",
            in_array($status, [405, 409], true)
                => "存储端不允许在当前路径创建目录（HTTP {$status}）：请把存储策略的「路径前缀」改成远端已存在的目录",
            in_array($status, [423, 429], true)
                => "存储端暂时拒绝写入（HTTP {$status}，被锁定或限流），请稍后重试",
            507 === $status
                => '存储端容量已满（HTTP 507），请清理远端空间后重试',
            ! is_null($status) && $status >= 500
                => "存储端异常（HTTP {$status}）：可能是远端存储离线或凭据失效，请检查远端存储服务状态",
            $e instanceof UnableToCreateDirectory
                => '存储端拒绝了创建目录的请求：请确认该 WebDAV 账户对目标目录有写权限（也可能是被限流，稍后重试）',
            default => '图片上传失败',
        };
    }

    /**
     * 按策略构造 flysystem 适配器。
     *
     * $httpOptions 用于限制 WebDAV / OpenList 的连接及请求超时，避免批量导出被远端长时间阻塞。
     */
    public function getAdapter(Strategy $strategy, array $httpOptions = []): FilesystemAdapter
    {
        $configs = $strategy->configs;
        return match ($strategy->key) {
            StrategyKey::Local => new LocalFilesystemAdapter(
                location: $configs->get(LocalOption::Root) ?: config('filesystems.disks.uploads.root')
            ),
            StrategyKey::Webdav => $this->makeWebdavAdapter($configs, $httpOptions),
            StrategyKey::OpenList => $this->makeOpenListAdapter($configs, $httpOptions),
            // 库里若残留已下线驱动的策略（key=2..8/10），这里必须给出明确异常，
            // 而不是让 match 抛 UnhandledMatchError（后者连 message 都没有）。
            default => throw new \RuntimeException("不支持的存储策略类型：{$strategy->key}"),
        };
    }

    private function makeOpenListAdapter(Collection $configs, array $httpOptions): OpenListAdapter
    {
        $timeout = (float) ($httpOptions['timeout'] ?? 300);
        $http = new GuzzleClient([
            'connect_timeout' => (float) ($httpOptions['connect_timeout'] ?? 10),
            'timeout' => $timeout,
            // Guzzle's streaming handler treats this as an idle timeout per read.
            'read_timeout' => $timeout,
        ]);
        $client = new OpenListClient($http, (string) $configs->get('base_uri'), (string) $configs->get('token'));

        return new OpenListAdapter($client, (string) $configs->get('prefix'), (int) $configs->get('chunk_size_mib', 8) * 1024 * 1024);
    }

    /**
     * 构造 WebDAV 适配器。这里必须兜住三个坑，否则连接 WebDAV 服务
     * 都会「策略保存成功但图片传不上去」：
     *
     *  1. baseUri 必须以 `/` 结尾。Sabre 用 RFC 3986 的相对解析（Uri\resolve）把
     *     相对路径拼到基地址上，基地址不带尾斜杠时最后一段会被当成文件名丢掉 ——
     *     `https://host/dav` + `2026/10/a.jpg` 会变成 `https://host/2026/10/a.jpg`。
     *  2. auth_type 为空时**不能**把 0 传进去。Sabre 用 `isset($settings['authType'])`
     *     判断，0 也满足 isset，于是 CURLOPT_HTTPAUTH = 0（等价匿名请求），必然 401；
     *     省略该键才会回退到 CURLAUTH_BASIC|CURLAUTH_DIGEST 自动协商。
     *  3. prefix 两端斜杠交给 PathPrefixer 处理，这里先 trim 掉，避免库里存进噪音。
     *  4. 用 ResilientWebdavAdapter 而不是上游 WebDAVAdapter：后者「先建目录再 PUT」，
     *     PROPFIND / MKCOL 一抽风（实测会出现间歇的 404 / MKCOL 409），PUT 就根本发不出去。
     *     详见 app/Support/Webdav/ResilientWebdavAdapter.php。
     */
    private function makeWebdavAdapter(Collection $configs, array $httpOptions = []): WebDAVAdapter
    {
        $settings = [
            'baseUri' => rtrim((string)$configs->get(WebDavOption::BaseUri), '/').'/',
            'userName' => (string)$configs->get(WebDavOption::Username),
            'password' => (string)$configs->get(WebDavOption::Password),
        ];

        if ($authType = (int)$configs->get(WebDavOption::AuthType)) {
            $settings['authType'] = $authType;
        }

        $client = new Client($settings);
        // 远端不可达时 curl 默认会一直等，一个 worker 就这么被占死。
        $client->addCurlSetting(CURLOPT_CONNECTTIMEOUT, (int)($httpOptions['connect_timeout'] ?? 10));
        if (! empty($httpOptions['timeout'])) {
            $client->addCurlSetting(CURLOPT_TIMEOUT, (int)$httpOptions['timeout']);
        }
        // 连接建立后长时间没数据（对端假死）也要能自己断开。
        $client->addCurlSetting(CURLOPT_LOW_SPEED_LIMIT, 1024);
        $client->addCurlSetting(CURLOPT_LOW_SPEED_TIME, 60);

        return new ResilientWebdavAdapter($client, trim((string)$configs->get(WebDavOption::Prefix), '/'));
    }

    /**
     * @throws UploadException
     */
    protected function rateLimiter(Collection $configs, Request $request)
    {
        /** @var User|null $user */
        $user = $request->user();
        $carbon = Carbon::now();
        $array = [
            'minute' => ['key' => GroupConfigKey::LimitPerMinute, 'str' => '分钟'],
            'hours' => ['key' => GroupConfigKey::LimitPerHour, 'str' => '小时'],
            'days' => ['key' => GroupConfigKey::LimitPerDay, 'str' => '天'],
            'weeks' => ['key' => GroupConfigKey::LimitPerWeek, 'str' => '周'],
            'months' => ['key' => GroupConfigKey::LimitPerMonth, 'str' => '月'],
        ];

        foreach ($array as $key => $item) {
            $value = $configs->get($item['key'], 0);
            if (! $value) {
                continue;
            }

            $count = Image::query()->whereBetween('created_at', [
                $carbon->parse("-1 {$key}"), $carbon,
            ])->when(! is_null($user), function (Builder $builder) use ($user) {
                $builder->where('user_id', $user->id);
            }, function (Builder $builder) use ($request) {
                $builder->where('uploaded_ip', $request->ip())->whereNull('user_id');
            })->count();

            if ($count >= $value) {
                throw new UploadException("每{$item['str']}内你最多可以上传 {$value} 张图片");
            }
        }
    }

    /**
     * 检测图片是否违规
     *
     * @param $driver
     * @param  Collection  $configs
     * @param  Image  $image
     * @param  UploadedFile $file
     * @return bool true=违规
     * @throws UploadException
     */
    public function scan($driver, Collection $configs, Image $image, UploadedFile $file): bool
    {
        $flag = false;
        try {
            if ($driver === 'tencent') {
                // 图片大小不得超过 5MB
                if ($file->getSize() >= 5242880) {
                    return false;
                }

                $cred = new Credential($configs->get(TencentOption::SecretId), $configs->get(TencentOption::SecretKey));
                $httpProfile = new HttpProfile();
                $httpProfile->setEndpoint($configs->get(TencentOption::Endpoint));
                $clientProfile = new ClientProfile();
                $clientProfile->setHttpProfile($httpProfile);
                $client = new ImsClient($cred, $configs->get(TencentOption::Region), $clientProfile);
                $req = new ImageModerationRequest();
                $params = [
                    "FileContent" => base64_encode($file->getContent()),
                ];
                if ($configs->get(TencentOption::BizType)) {
                    $params['BizType'] = $configs->get(TencentOption::BizType);
                }
                $req->fromJsonString(json_encode($params));
                $resp = $client->ImageModeration($req);

                if ($resp->getSuggestion() === 'Block') {
                    $flag = true;
                }
            }

            if ($driver === 'aliyun') {
                // 20 mb以内、宽高不超过 30000px
                if ($file->getSize() >= 20971520 || $image->width >= 30000 || $image->height >= 30000) {
                    return false;
                }

                AlibabaCloud::accessKeyClient(
                    $configs->get(AliyunOption::AccessKeyId),
                    $configs->get(AliyunOption::AccessKeySecret),
                )->regionId($configs->get(AliyunOption::RegionId))->asDefaultClient();
                $task = ['dataId' => $image->id, 'url' => $image->url];
                $response = Green::v20180509()->imageSyncScan()->body(json_encode([
                    'tasks' => [$task],
                    'scenes' => $configs->get(AliyunOption::Scenes),
                    'bizType' => $configs->get(AliyunOption::BizType)
                ]))->request();
                if (200 != $response->get('code')) {
                    throw new \Exception("detect not success. code:" . $response->get('code'));
                }
                if ($result = $response->data[0] ?? null) {
                    if (200 == $result->code) {
                        foreach ($result->results as $item) {
                            if ($item->suggestion === 'block') {
                                $flag = true;
                            }
                        }
                    }
                }
            }

            if ($driver === 'nsfwjs') {
                // 不支持 bmp 格式
                if ($image->extension === 'bmp') {
                    return false;
                }
                $response = Http::timeout(180)->withOptions(['timeout' => 180])->attach(
                    $configs->get(NsfwJsOption::AttrName, 'image'), $file->getContent(), $file->getClientOriginalName(),
                )->post($configs->get(NsfwJsOption::ApiUrl));
                $ratio = $configs->get(NsfwJsOption::Threshold, 60) / 100;

                if ($response->json('hentai', 0.00) >= $ratio) {
                    $flag = true;
                }

                if ($response->json('porn', 0.00) >= $ratio) {
                    $flag = true;
                }

                if ($response->json('sexy', 0.00) >= $ratio) {
                    $flag = true;
                }
            }
        } catch (\Throwable $e) {
            throw new UploadException('Scan: '.$e->getMessage());
        }

        return $flag;
    }

    /**
     * 生成缩略图，缩略图目录必须在 public 目录下，且该目录必须存在
     *
     * @param Image $image 图片记录
     * @param mixed $data 物理图片数据
     * @param int $max 兼容旧调用；当前缩略图固定为 400px 内
     * @param bool $force 是否强制覆盖
     * @return void
     */
    public function makeThumbnail(Image $image, mixed $data, int $max = 400, bool $force = false): void
    {
        /** @var ImageObject|null $object */
        $object = $image->relationLoaded('object') ? $image->object : $image->object()->first();
        $relativePath = $image->getThumbnailPathname();
        $pathname = public_path($relativePath);

        if (! file_exists($pathname) || $force) {
            $temporarySource = null;

            try {
                if (is_string($data) && is_file($data)) {
                    $sourcePath = $data;
                } elseif (is_object($data) && method_exists($data, 'getRealPath')) {
                    $sourcePath = $data->getRealPath();
                } elseif (is_string($data)) {
                    $temporarySource = tempnam(sys_get_temp_dir(), 'lsky-thumb-source-');
                    if ($temporarySource === false || file_put_contents($temporarySource, $data) === false) {
                        throw new \RuntimeException('无法创建缩略图源文件');
                    }
                    $sourcePath = $temporarySource;
                } else {
                    throw new \RuntimeException('无法读取缩略图源文件');
                }

                if (app(ThumbnailService::class)->generate($sourcePath, $relativePath)) {
                    if ($object !== null) {
                        app(ImageObjectService::class)->setThumbnail($object, $relativePath, true);
                    } else {
                        $legacyPath = trim((string) config('app.thumbnail_path'), '/').'/'.$image->md5.'.png';
                        if ($legacyPath !== $relativePath) {
                            @unlink(public_path($legacyPath));
                        }
                    }
                } elseif ($object !== null) {
                    app(ImageObjectService::class)->setThumbnail($object, null, false);
                }
            } catch (\Throwable $e) {
                if ($object !== null) {
                    app(ImageObjectService::class)->setThumbnail($object, null, false);
                }
                Utils::e($e, '生成缩略图时出现异常');
            } finally {
                if ($temporarySource !== null && is_file($temporarySource)) {
                    @unlink($temporarySource);
                }
            }
        } elseif ($object !== null) {
            if (! $object->thumbnail_available || $object->thumbnail_path !== $relativePath) {
                if (is_file($pathname)) {
                    app(ImageObjectService::class)->setThumbnail($object, $relativePath, true);
                }
            }
        }
    }

    private function fingerprintFile(string $path): array
    {
        $source = @fopen($path, 'rb');
        if (! is_resource($source)) {
            throw new UploadException('无法读取上传文件');
        }

        $md5 = hash_init('md5');
        $sha1 = hash_init('sha1');
        $sha256 = hash_init('sha256');
        $size = 0;

        try {
            while (! feof($source)) {
                $chunk = fread($source, 65536);
                if ($chunk === false) {
                    throw new UploadException('读取上传文件失败');
                }
                if ($chunk === '') {
                    continue;
                }
                hash_update($md5, $chunk);
                hash_update($sha1, $chunk);
                hash_update($sha256, $chunk);
                $size += strlen($chunk);
            }
        } finally {
            fclose($source);
        }

        return [
            'md5' => hash_final($md5),
            'sha1' => hash_final($sha1),
            'sha256' => hash_final($sha256),
            'byte_size' => $size,
        ];
    }

    protected function replacePathname(string $pathname, UploadedFile $file): string
    {
        $array = [
            '{Y}' => date('Y'),
            '{y}' => date('y'),
            '{m}' => date('m'),
            '{d}' => date('d'),
            '{timestamp}' => time(),
            '{uniqid}' => uniqid(),
            '{md5}' => md5(microtime().Str::random()),
            '{md5-16}' => substr(md5(microtime().Str::random()), 0, 16),
            '{str-random-16}' => Str::random(),
            '{str-random-10}' => Str::random(10),
            '{filename}' => $this->sanitizeFilename(Str::replaceLast('.'.$file->getClientOriginalExtension(), '', $file->getClientOriginalName())),
            '{uid}' => Auth::check() ? Auth::id() : 0,
        ];
        return str_replace(array_keys($array), array_values($array), $pathname);
    }

    /**
     * 清掉「出现在 URL 里有特殊含义、或会污染文件系统/HTTP 头」的字符。
     *
     * 背景：命名规则替换出来的结果会被直接拼成存储路径，再由 Image::url() 原样拼成直链
     * —— 全程没有 rawurlencode。文件名里带 ? 时，这个 ? 会被浏览器和服务端当作**查询串
     * 起点**，服务端拿到的文件名只剩 ? 之前的部分（实测：请求 /a?b.jpg，服务端去找文件
     * "a"，而磁盘上的文件叫 "a?b.jpg"）⇒ 直链 404、图片永远打不开。# 更彻底：浏览器把
     * 它当锚点，请求根本不会发出去。% 会被当作百分号编码解析。
     *
     * 这些字符在正常文件名里不会出现（Windows/macOS 的文件系统本身就禁止 ? # % 等），
     * 所以对正常文件名这是**恒等变换** —— 只有通过 API/脚本构造出来的畸形名字会被替换掉，
     * 不改变任何现有图片的命名结果与链接形态。
     *
     * 注意：这里只替换危险字符，不做全量转义/编码。转义会把老图与新图的路径规则分开
     * （新图 URL 变成 %3F 这类形态），而现有行为必须保持原样。
     */
    protected function sanitizeFilename(string $name): string
    {
        // URL 特殊字符 + 文件系统/HTTP 头里有风险的字符 → 下划线
        $name = str_replace(
            ['?', '#', '%', '+', '/', '\\', '"', "'", '<', '>', '|', '*', ':', ' '],
            '_',
            $name
        );

        // 控制字符（\n \r \t \0 等）→ 下划线，避免污染 HTTP 头与日志
        return preg_replace('/[\x00-\x1F\x7F]/', '_', $name);
    }
}
