<?php

namespace App\Console\Commands;

use App\Models\Image;
use App\Services\ImageService;
use Illuminate\Console\Command;
use Symfony\Component\Console\Helper\ProgressBar;

class MakeThumbnails extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'lsky:thumbnails {--chunk=100} {--force}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Make images thumbnails.';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(ImageService $service): int
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $force = (bool) $this->option('force');
        $progress = new ProgressBar($this->output, Image::query()->whereNotNull('strategy_id')->count());
        $progress->setMessage('获取图片处理中...');
        $progress->start();
        $failed = 0;
        $skipped = 0;
        $processedObjects = [];
        $processedLegacyPaths = [];

        Image::query()
            ->with('object')
            ->whereNotNull('strategy_id')
            ->chunkById($chunk, function ($images) use (
                $service,
                $progress,
                $force,
                &$failed,
                &$skipped,
                &$processedObjects,
                &$processedLegacyPaths
            ) {
                /** @var Image $image */
                foreach ($images as $image) {
                    $object = $image->object;
                    $variant = $image->thumbnailVariantPath();

                    if ($object !== null && isset($processedObjects[$object->id])) {
                        $skipped++;
                        $progress->advance();
                        continue;
                    }
                    if ($object === null && isset($processedLegacyPaths[$variant])) {
                        $skipped++;
                        $progress->advance();
                        continue;
                    }

                    if (
                        ! $force
                        && $object !== null
                        && $object->thumbnail_available
                        && $object->thumbnail_path === $variant
                        && is_file(public_path($variant))
                    ) {
                        $processedObjects[$object->id] = true;
                        $skipped++;
                        $progress->advance();
                        continue;
                    }
                    if (! $force && $object === null && is_file(public_path($variant))) {
                        $processedLegacyPaths[$variant] = true;
                        $skipped++;
                        $progress->advance();
                        continue;
                    }

                    $temporary = tempnam(sys_get_temp_dir(), 'lsky-thumb-source-');
                    $stream = null;
                    $output = null;

                    try {
                        if ($temporary === false) {
                            throw new \RuntimeException('无法创建临时文件');
                        }

                        $stream = $image->filesystem()->readStream($image->pathname);
                        $output = fopen($temporary, 'wb');
                        if (! is_resource($stream) || ! is_resource($output)) {
                            throw new \RuntimeException('无法读取图片源文件');
                        }
                        if (stream_copy_to_stream($stream, $output) === false) {
                            throw new \RuntimeException('复制图片源文件失败');
                        }
                        fclose($output);
                        $output = null;

                        $service->makeThumbnail($image, $temporary, force: true);

                        if ($object !== null) {
                            $object->refresh();
                            if (! $object->thumbnail_available || $object->thumbnail_path !== $variant) {
                                throw new \RuntimeException('缩略图对象记录未更新');
                            }
                            $processedObjects[$object->id] = true;
                        } else {
                            if (! is_file(public_path($variant))) {
                                throw new \RuntimeException('缩略图文件不存在');
                            }
                            $processedLegacyPaths[$variant] = true;
                        }
                    } catch (\Throwable $e) {
                        $failed++;
                        $this->error("缩略图生成失败 #{$image->id}: {$e->getMessage()}");
                    } finally {
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                        if (is_resource($output)) {
                            fclose($output);
                        }
                        if ($temporary !== false && is_file($temporary)) {
                            @unlink($temporary);
                        }
                        $progress->advance();
                    }
                }
            });

        $progress->finish();
        $this->newLine();
        $this->info(sprintf('缩略图处理完成：失败 %d，跳过 %d。', $failed, $skipped));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
