<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property list<array{position: string, offsetMs: int}>|null $capture_plan
 * @property-read Collection<int, CommercialEvidenceFrame> $frames
 * @property CarbonImmutable $anchor_at
 * @property CarbonImmutable $expires_at
 * @property array<string, mixed>|null $result
 */
class CommercialEvidenceRequest extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** @return HasMany<CommercialEvidenceFrame, $this> */
    public function frames(): HasMany
    {
        return $this->hasMany(CommercialEvidenceFrame::class, 'evidence_request_id')->orderBy('id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['capture_plan' => 'array', 'result' => 'array', 'expires_at' => 'immutable_datetime', 'anchor_at' => 'immutable_datetime'];
    }
}
