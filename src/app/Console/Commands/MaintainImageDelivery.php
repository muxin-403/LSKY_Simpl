<?php

namespace App\Console\Commands;

use App\Models\Image;
use App\Models\ImageObject;
use App\Services\ImageDelivery;
use App\Services\ImageObjectService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class MaintainImageDelivery extends Command
{
    protected $signature = 'lsky:image-delivery-maintenance {--quarantine-age=3600}';

    protected $description = 'Prune disposable delivery files and retry unreferenced object cleanup.';

    public function handle(ImageDelivery $delivery, ImageObjectService $objects): int
    {
        $age = max(0, (int) $this->option('quarantine-age'));
        $pruned = $delivery->prune($age);
        $deleted = 0;
        $failed = 0;

        ImageObject::query()
            ->whereDoesntHave('images')
            ->orderBy('id')
            ->chunkById(100, function ($items) use ($objects, &$deleted, &$failed) {
                foreach ($items as $object) {
                    try {
                        if ($objects->deleteIfUnreferenced($object)) {
                            $deleted++;
                        }
                    } catch (\Throwable $e) {
                        $failed++;
                        Log::warning('维护命令删除无引用对象失败', [
                            'object_id' => $object->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

        $missingObjects = Image::query()
            ->whereNotNull('object_id')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('image_objects')
                    ->whereColumn('image_objects.id', 'images.object_id');
            })
            ->update(['object_id' => null]);

        $thumbnailStates = 0;
        ImageObject::query()
            ->where('thumbnail_available', true)
            ->orderBy('id')
            ->chunkById(200, function ($items) use (&$thumbnailStates) {
                foreach ($items as $object) {
                    if ($object->thumbnail_path && ! is_file(public_path($object->thumbnail_path))) {
                        $object->thumbnail_available = false;
                        $object->save();
                        $thumbnailStates++;
                    }
                }
            });

        $this->info(sprintf(
            '已清理交付临时文件 %d 个，删除无引用对象 %d 个，重置失效引用 %d 条，修正缩略图状态 %d 条，失败 %d 个。',
            $pruned['removed'],
            $deleted,
            $missingObjects,
            $thumbnailStates,
            $failed
        ));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
