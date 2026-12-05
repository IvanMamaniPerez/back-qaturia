<?php

namespace App\Services;

class CommercialEscalationPolicy
{
    /** @param array<string, mixed> $interpretation
     * @return array{called: bool, reasonCode: string} */
    public function decide(array $interpretation): array
    {
        if (config('commercial.decision_provider') === 'jev') {
            return ['called' => false, 'reasonCode' => 'JEV_DECISION_NO_LLM'];
        }
        if (in_array($interpretation['productStatus'], ['EXPLICIT_CONFIRMED', 'CONTEXT_CONFIRMED', 'NOT_APPLICABLE'], true)) {
            return ['called' => false, 'reasonCode' => 'DETERMINISTIC_INTERPRETATION_SUFFICIENT'];
        }

        return ['called' => false, 'reasonCode' => config('commercial.llm_mode') === 'off' ? 'LLM_DISABLED' : 'LLM_BENCHMARK_AND_PROVIDER_APPROVAL_REQUIRED'];
    }
}
