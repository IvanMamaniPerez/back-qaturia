<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\CommercialEvidenceImageFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $business_id
 * @property string $sha256
 * @property string $perceptual_hash
 * @property string $visual_signature
 * @property string $mime_type
 * @property string $path
 * @property int $width
 * @property int $height
 * @property int $bytes
 * @property CarbonImmutable $captured_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $purged_at
 */
class CommercialEvidenceImage extends Model
{
    /** @use HasFactory<CommercialEvidenceImageFactory> */
    use HasFactory, HasUuids;

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $hidden = ['path', 'visual_signature', 'perceptual_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['captured_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'purged_at' => 'immutable_datetime'];
    }

    /** @return HasMany<CommercialEvidenceFrame, $this> */
    public function frames(): HasMany
    {
        return $this->hasMany(CommercialEvidenceFrame::class, 'image_id');
    }
}
