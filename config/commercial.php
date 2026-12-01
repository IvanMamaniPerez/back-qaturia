<?php

return [
    'analysis_enabled' => (bool) env('COMMERCIAL_ANALYSIS_ENABLED', false),
    'analyzer_version' => 'rules-v1',
    'taxonomy_version' => 'commercial-v1',
    'lexicon_version' => env('COMMERCIAL_LEXICON_VERSION', 'es-PE-v1'),
    'llm_mode' => env('COMMERCIAL_LLM_MODE', 'off'),
    'evidence_enabled' => (bool) env('COMMERCIAL_EVIDENCE_ENABLED', false),
    'policy_version' => 'evidence-v2',
    'short_window_threshold_ms' => 3000,
    'images' => [
        'max_kilobytes' => 5120,
        'retention_days' => 7,
        'max_hash_distance' => 2,
        'max_color_error' => 6,
        'timing_tolerance_ms' => 1000,
    ],
    'request_ttl_seconds' => 120,
    'capability_ttl_seconds' => 45,
    'context_window_seconds' => 300,
    'max_requests_per_session' => 100,
    'relative_start_ms' => -5000,
    'relative_end_ms' => 3000,
    'cache_ttl_seconds' => 300,
    'lexicon' => [
        'q' => 'que', 'xq' => 'porque', 'tmb' => 'tambien', 'dispo' => 'disponible',
        'casakita' => 'casaca', 'casakitas' => 'casaca', 'casacas' => 'casaca', 'kasaka' => 'casaca',
    ],
    'business_overrides' => [],
];
