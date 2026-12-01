<?php

namespace Database\Factories;

use App\Models\Business;
use App\Models\CommercialEvidenceImage;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CommercialEvidenceImage> */
class CommercialEvidenceImageFactory extends Factory
{
    public function definition(): array
    {
        return ['business_id' => Business::factory(), 'sha256' => hash('sha256', fake()->uuid()), 'perceptual_hash' => str_repeat('0', 16),
            'visual_signature' => base64_encode(str_repeat(chr(0), 192)), 'mime_type' => 'image/png', 'width' => 100, 'height' => 100,
            'captured_at' => now('UTC'), 'bytes' => 500, 'path' => 'fixtures/'.fake()->uuid(), 'expires_at' => now('UTC')->addDays(7)];
    }
}
