<?php

namespace App\Services;

use App\Models\Image;
use App\Models\ImageObject;
use App\Models\Strategy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use League\Flysystem\Filesystem;

class ImageObjectService
{
    /**
     * Claim the unique content object for an already-stored source file.
     *
     * @return array{0: ImageObject, 1: bool} [object, created]
     */
    public function claim(Image $image, array $fingerprint, string $sourcePath): array
    {
        return app(ImageDelivery::class)->withContentLock(
            (int) $image->strategy_id,
            (string) $fingerprint['sha256'],
            fn () => $this->claimLocked($image, $fingerprint, $sourcePath)
        );
    }

    /**
     * Claim an object and write its source while holding the same content lock
     * used by deletion. A concurrent delete therefore cannot remove a source
     * between the existence check and the file write.
     *
     * @return array{0: ImageObject, 1: bool}
     */
    public function claimWithSource(
        Image $image,
        array $fingerprint,
        string $sourcePath,
        callable $writeSource
    ): array {
        return app(ImageDelivery::class)->withContentLock(
            (int) $image->strategy_id,
            (string) $fingerprint['sha256'],
            function () use ($image, $fingerprint, $sourcePath, $writeSource) {
                $existing = $this->find((int) $image->strategy_id, $fingerprint);
                if ($existing !== null) {
                    $existing->reserved_until = now()->addMinutes(15);
                    $existing->reservation_token = $this->newReservationToken();
                    $existing->save();

                    return [$existing, false];
                }

                $writeSource();

                return $this->claimLocked($image, $fingerprint, $sourcePath);
            }
        );
    }

    public function find(int $strategyId, array $fingerprint): ?ImageObject
    {
        return ImageObject::query()
            ->where('strategy_id', $strategyId)
            ->where('sha256', $fingerprint['sha256'])
            ->where('byte_size', $fingerprint['byte_size'])
            ->first();
    }

    /**
     * Release only the lease issued to this upload. A concurrent upload that
     * re-claimed the same object has a newer token and keeps its protection.
     */
    public function releaseReservation(ImageObject $object): void
    {
        $token = $object->reservation_token;
        if (! is_string($token) || $token === '') {
            return;
        }

        ImageObject::query()
            ->whereKey($object->id)
            ->where('reservation_token', $token)
            ->update([
                'reserved_until' => null,
                'reservation_token' => null,
                'updated_at' => now(),
            ]);
    }

    public function setThumbnail(ImageObject $object, ?string $path, bool $available): void
    {
        $previousPath = $object->thumbnail_path;
        $object->thumbnail_path = $available ? $path : $object->thumbnail_path;
        $object->thumbnail_available = $available;
        $object->save();

        if ($available && $previousPath && $path && $previousPath !== $path) {
            $this->deleteThumbnailIfUnreferenced($object, $previousPath);
        }
    }

    public function deleteThumbnailIfUnreferenced(ImageObject $object, string $path): void
    {
        $path = trim($path, '/');
        if ($path === '' || ! str_starts_with($path, 'thumbnails/')) {
            return;
        }

        $shared = ImageObject::query()
            ->where('id', '<>', $object->id)
            ->where('thumbnail_path', $path)
            ->exists();
        $legacyImage = Image::query()
            ->where('md5', $object->md5)
            ->whereNull('object_id')
            ->exists();
        $sharedContent = ImageObject::query()
            ->where('md5', $object->md5)
            ->where('id', '<>', $object->id)
            ->exists();
        if (! $shared && ! $sharedContent && ! $legacyImage) {
            @unlink(public_path($path));
        }
    }

    /**
     * Delete the source and cached bytes only when the object has no image
     * references. Returning false means a later maintenance run should retry.
     */
    public function deleteIfUnreferenced(ImageObject $object): bool
    {
        return app(ImageDelivery::class)->withContentLock(
            (int) $object->strategy_id,
            (string) $object->sha256,
            function () use ($object) {
                if (! ImageObject::query()->whereKey($object->id)->exists()) {
                    return false;
                }
                $object->refresh();
                if ($object->images()->exists()) {
                    return false;
                }
                // Another upload may have reserved the content while its image
                // row is still being written. Maintenance retries later.
                if ($object->reserved_until !== null && $object->reserved_until->isFuture()) {
                    return false;
                }

                /** @var Strategy|null $strategy */
                $strategy = Strategy::query()->find($object->strategy_id);
                if ($strategy !== null) {
                    try {
                        $filesystem = new Filesystem((new ImageService())->getAdapter($strategy));
                        if ($filesystem->fileExists($object->source_path)) {
                            $filesystem->delete($object->source_path);
                        }
                    } catch (\Throwable $e) {
                        Log::warning('删除无引用图片对象源文件失败，稍后重试', [
                            'object_id' => $object->id,
                            'error' => $e->getMessage(),
                        ]);

                        return false;
                    }
                }

                app(ImageDelivery::class)->removeObject($object);

                if ($object->thumbnail_path) {
                    $this->deleteThumbnailIfUnreferenced($object, $object->thumbnail_path);
                }

                $object->delete();

                return true;
            }
        );
    }

    private function claimLocked(Image $image, array $fingerprint, string $sourcePath): array
    {
        $existing = $this->find((int) $image->strategy_id, $fingerprint);
        if ($existing !== null) {
            $existing->reserved_until = now()->addMinutes(15);
            $existing->reservation_token = $this->newReservationToken();
            $existing->save();

            return [$existing, false];
        }

        try {
            $object = ImageObject::query()->create([
                'strategy_id' => (int) $image->strategy_id,
                'sha256' => $fingerprint['sha256'],
                'byte_size' => $fingerprint['byte_size'],
                'md5' => $fingerprint['md5'],
                'sha1' => $fingerprint['sha1'],
                'source_path' => $sourcePath,
                'reserved_until' => now()->addMinutes(15),
                'reservation_token' => $this->newReservationToken(),
            ]);

            return [$object, true];
        } catch (QueryException $e) {
            $existing = $this->find((int) $image->strategy_id, $fingerprint);
            if ($existing !== null) {
                $existing->reserved_until = now()->addMinutes(15);
                $existing->reservation_token = $this->newReservationToken();
                $existing->save();

                return [$existing, false];
            }

            throw $e;
        }
    }

    private function newReservationToken(): string
    {
        return bin2hex(random_bytes(16));
    }
}
