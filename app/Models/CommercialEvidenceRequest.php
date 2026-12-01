<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property CarbonImmutable $anchor_at
 * @property CarbonImmutable $expires_at
 * @property array<string, mixed>|null $result
 */
class CommercialEvidenceRequest extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['result' => 'array', 'expires_at' => 'immutable_datetime', 'anchor_at' => 'immutable_datetime'];
    }
}
