<?php

namespace App\Services;

use Illuminate\Support\Arr;

class CommercialCacheKeyBuilder
{
    /** @param array<string, mixed> $context */
    public function build(string $businessId, string $text, array $context, string $catalogRevision, ?string $sessionId = null): string
    {
        return 'commercial:'.hash_hmac('sha256', json_encode([
            $businessId, $sessionId, 'es-PE', $text, $context, $catalogRevision,
            config('commercial.taxonomy_version'), config('commercial.analyzer_version'), config('commercial.lexicon_version'),
            config('commercial.business_overrides.'.$businessId, []), config('commercial.decision_provider'),
            config('commercial.decision_provider') === 'jev' ? Arr::except(config('commercial.jev'), ['token']) : null, 2,
        ], JSON_THROW_ON_ERROR), config('app.key'));
    }
}
