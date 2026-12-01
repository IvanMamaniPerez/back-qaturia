<?php

namespace App\Models;

use Database\Factories\CommercialEvidenceFrameFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $image_id
 * @property string $position
 * @property int $offset_ms
 * @property string $timing_quality
 * @property string $source_sha256
 * @property-read CommercialEvidenceImage $image
 * @property-read CommercialEvidenceRequest $evidenceRequest
 */
class CommercialEvidenceFrame extends Model
{
    /** @use HasFactory<CommercialEvidenceFrameFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /** @return BelongsTo<CommercialEvidenceImage, $this> */
    public function image(): BelongsTo
    {
        return $this->belongsTo(CommercialEvidenceImage::class, 'image_id');
    }

    /** @return BelongsTo<CommercialEvidenceRequest, $this> */
    public function evidenceRequest(): BelongsTo
    {
        return $this->belongsTo(CommercialEvidenceRequest::class, 'evidence_request_id');
    }
}
