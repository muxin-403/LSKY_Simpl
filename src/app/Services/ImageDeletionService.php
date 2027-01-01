<?php

namespace App\Services;

use App\Models\Image;
use App\Models\ImageObject;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ImageDeletionService
{
    public function deleteImages(array $keys, ?User $user = null, string $field = 'id'): int
    {
        if ($keys === []) {
            return 0;
        }

        $query = Image::query()
            ->with(['user', 'album', 'object'])
            ->when($user !== null, function (Builder $builder) use ($user) {
                $builder->where('user_id', $user->id);
            })
            ->whereIn($field, $keys);

        /** @var \Illuminate\Database\Eloquent\Collection<int, Image> $images */
        $images = $query->get();
        if ($images->isEmpty()) {
            return 0;
        }

        $delivery = app(ImageDelivery::class);
        $staged = [];

        try {
            foreach ($images as $image) {
                $record = $delivery->stageUnpublish($image);
                if ($record !== null) {
                    $staged[] = $record;
                }
            }

            $deleted = DB::transaction(function () use ($images) {
                $userIds = [];
                $count = 0;

                foreach ($images as $image) {
                    $image->album?->decrement('image_num');
                    $image->tags()->detach();
                    $userId = $image->user_id;
                    $image->delete();
                    $count++;

                    if ($userId !== null) {
                        $userIds[$userId] = $userId;
                    }
                }

                foreach (User::query()->whereIn('id', array_values($userIds))->get() as $affectedUser) {
                    $affectedUser->image_num = $affectedUser->images()->count();
                    $affectedUser->save();
                }

                return $count;
            });
        } catch (\Throwable $e) {
            foreach (array_reverse($staged) as $record) {
                try {
                    $delivery->restoreUnpublish($record);
                } catch (\Throwable $restoreError) {
                    Log::error('恢复图片公开视图失败', [
                        'path' => $record['path'] ?? null,
                        'error' => $restoreError->getMessage(),
                    ]);
                }
            }

            throw $e;
        }

        foreach ($staged as $record) {
            $delivery->finalizeUnpublish($record);
        }

        foreach ($images as $image) {
            $thumbnailShared = Image::query()->where('md5', $image->md5)->exists();
            if ($thumbnailShared) {
                continue;
            }

            $thumbnails = array_unique(array_filter([
                $image->object?->thumbnail_path,
                $image->thumbnailVariantPath(),
                trim((string) config('app.thumbnail_path'), '/').'/'.$image->md5.'.png',
            ]));
            foreach ($thumbnails as $thumbnail) {
                @unlink(public_path($thumbnail));
            }
            ImageObject::query()
                ->where('md5', $image->md5)
                ->update(['thumbnail_available' => false]);
        }

        $objects = $images
            ->pluck('object')
            ->filter(fn ($object) => $object instanceof ImageObject)
            ->unique('id');

        foreach ($objects as $object) {
            try {
                app(ImageObjectService::class)->deleteIfUnreferenced($object);
            } catch (\Throwable $e) {
                Log::warning('删除图片对象失败，稍后由维护命令重试', [
                    'object_id' => $object->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        foreach ($images as $image) {
            if ($image->object_id !== null) {
                continue;
            }

            $stillShared = Image::query()
                ->where('strategy_id', $image->strategy_id)
                ->where('md5', $image->md5)
                ->where('sha1', $image->sha1)
                ->exists();
            if ($stillShared) {
                continue;
            }

            try {
                $image->filesystem()->delete($image->pathname);
                @unlink(public_path($image->getThumbnailPathname()));
                @unlink(public_path(trim((string) config('app.thumbnail_path'), '/').'/'.$image->md5.'.png'));
                Cache::forget($image->contentCacheKey());
                Cache::forget('image_'.$image->key);
            } catch (\Throwable $e) {
                Log::warning('删除未回填图片的源文件失败', [
                    'image_id' => $image->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $deleted;
    }
}
