<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $strategy_id
 * @property string $sha256
 * @property int $byte_size
 * @property string $md5
 * @property string $sha1
 * @property string $source_path
 * @property string|null $thumbnail_path
 * @property bool $thumbnail_available
 * @property string|null $reservation_token
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ImageObject extends Model
{
    use HasFactory;

    protected $fillable = [
        'strategy_id',
        'sha256',
        'byte_size',
        'md5',
        'sha1',
        'source_path',
        'thumbnail_path',
        'thumbnail_available',
        'reserved_until',
        'reservation_token',
    ];

    protected $casts = [
        'id' => 'integer',
        'strategy_id' => 'integer',
        'byte_size' => 'integer',
        'thumbnail_available' => 'boolean',
        'reserved_until' => 'datetime',
    ];

    public function images(): HasMany
    {
        return $this->hasMany(Image::class, 'object_id', 'id');
    }
}
