<?php

namespace Database\Factories;

use App\Models\CommercialEvidenceFrame;
use App\Models\CommercialEvidenceImage;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CommercialEvidenceFrame> */
class CommercialEvidenceFrameFactory extends Factory
{
    public function definition(): array
    {
        return ['image_id' => CommercialEvidenceImage::factory(), 'position' => 'middle', 'offset_ms' => 0,
            'timing_quality' => 'estimated', 'source_sha256' => hash('sha256', fake()->uuid())];
    }
}
