<?php

namespace App\Console\Commands;

use App\Models\Image;
use App\Models\ImageObject;
use App\Services\ImageDelivery;
use App\Services\ImageObjectService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class BackfillImageObjects extends Command
{
    protected $signature = 'lsky:backfill-objects
        {--chunk=100 : Number of images processed per database batch}
        {--publish : Also create direct-delivery views while reading each source}';

    protected $description = 'Backfill content objects and optional direct-delivery views for existing images.';

    public function handle(ImageDelivery $delivery, ImageObjectService $objects): int
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $publish = (bool) $this->option('publish');
        $total = Image::query()->whereNotNull('strategy_id')->whereNull('object_id')->count();

        if ($total === 0) {
            $this->info('没有需要回填的图片。');

            return self::SUCCESS;
        }

        $processed = 0;
        $failed = 0;

        Image::query()
            ->whereNotNull('strategy_id')
            ->whereNull('object_id')
            ->with(['strategy', 'object'])
            ->chunkById($chunk, function ($images) use (
                $delivery,
                $objects,
                $publish,
                &$processed,
                &$failed
            ) {
                /** @var Image $image */
                foreach ($images as $image) {
                    $temporary = null;
                    $canPublish = $publish;

                    try {
                        if ($image->strategy === null) {
                            throw new \RuntimeException('图片引用的存储策略不存在');
                        }

                        if ($publish && $delivery->localSourcePath($image) === null) {
                            try {
                                $temporary = $delivery->temporaryFile('backfill-');
                            } catch (\Throwable $cacheError) {
                                $canPublish = false;
                                Log::warning('回填时无法创建交付缓存临时文件', [
                                    'image_id' => $image->id,
                                    'error' => $cacheError->getMessage(),
                                ]);
                                $this->warn("图片 #{$image->id} 将只回填对象，缓存目录当前不可用");
                            }
                        }
                        $fingerprint = $this->fingerprint($image, $temporary);
                        [$object, $created] = $objects->claim($image, $fingerprint, $image->pathname);

                        $image->object_id = $object->id;
                        $image->save();
                        $image->setRelation('object', $object);

                        $thumbnail = $image->thumbnailVariantPath();
                        if (! is_file(public_path($thumbnail))) {
                            $thumbnail = trim((string) config('app.thumbnail_path'), '/').'/'.$object->md5.'.png';
                        }
                        if (! $object->thumbnail_available && is_file(public_path($thumbnail))) {
                            $objects->setThumbnail($object, $thumbnail, true);
                            $image->setRelation('object', $object->fresh());
                            if ($thumbnail === $image->thumbnailVariantPath()) {
                                @unlink(public_path(trim((string) config('app.thumbnail_path'), '/').'/'.$object->md5.'.png'));
                            }
                        }

                        if ($canPublish) {
                            try {
                                if ($temporary !== null && is_file($temporary)) {
                                    $delivery->publish($image, $temporary, true);
                                } else {
                                    $delivery->publish($image);
                                }
                            } catch (\Throwable $publishError) {
                                // Object metadata is already durable. A missing
                                // view is a performance miss, not a failed backfill.
                                Log::warning('回填图片直接交付视图失败', [
                                    'image_id' => $image->id,
                                    'error' => $publishError->getMessage(),
                                ]);
                                $this->warn("图片 #{$image->id} 已回填对象，但发布视图失败：{$publishError->getMessage()}");
                            }
                        }

                        if (! $created) {
                            $this->line("图片 #{$image->id} 复用对象 #{$object->id}");
                        }
                        $processed++;
                    } catch (\Throwable $e) {
                        $failed++;
                        Log::warning('回填图片对象失败', [
                            'image_id' => $image->id,
                            'error' => $e->getMessage(),
                        ]);
                        $this->warn("图片 #{$image->id} 回填失败：{$e->getMessage()}");
                    } finally {
                        if ($temporary !== null && is_file($temporary)) {
                            @unlink($temporary);
                        }
                    }
                }
            });

        $this->info("完成：成功 {$processed}，失败 {$failed}，待处理总计 {$total}。");
        if ($failed > 0) {
            $this->warn('失败项未写入 object_id，可直接再次运行本命令续跑。');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function fingerprint(Image $image, ?string &$temporary): array
    {
        $local = app(ImageDelivery::class)->localSourcePath($image);
        if ($local !== null) {
            $temporary = null;
            $stream = @fopen($local, 'rb');
        } else {
            $stream = $image->filesystem()->readStream($image->pathname);
        }

        if (! is_resource($stream)) {
            throw new \RuntimeException('无法打开图片源流');
        }

        $output = null;
        if ($temporary !== null) {
            $output = @fopen($temporary, 'xb');
            if (! is_resource($output)) {
                fclose($stream);
                throw new \RuntimeException('无法创建回填临时文件');
            }
        }

        $md5 = hash_init('md5');
        $sha1 = hash_init('sha1');
        $sha256 = hash_init('sha256');
        $size = 0;

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    throw new \RuntimeException('读取远端图片失败');
                }
                if ($chunk === '') {
                    continue;
                }

                hash_update($md5, $chunk);
                hash_update($sha1, $chunk);
                hash_update($sha256, $chunk);
                $size += strlen($chunk);

                if (is_resource($output)) {
                    $offset = 0;
                    while ($offset < strlen($chunk)) {
                        $written = fwrite($output, substr($chunk, $offset));
                        if ($written === false || $written === 0) {
                            throw new \RuntimeException('写入回填临时文件失败');
                        }
                        $offset += $written;
                    }
                }
            }
            if (is_resource($output)) {
                fflush($output);
            }
        } finally {
            fclose($stream);
            if (is_resource($output)) {
                fclose($output);
            }
        }

        return [
            'md5' => hash_final($md5),
            'sha1' => hash_final($sha1),
            'sha256' => hash_final($sha256),
            'byte_size' => $size,
        ];
    }
}
