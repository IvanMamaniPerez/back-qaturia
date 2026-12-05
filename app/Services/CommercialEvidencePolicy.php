<?php

namespace App\Services;

class CommercialEvidencePolicy
{
    /** @param array<string, mixed> $interpretation
     * @param array<string, mixed>|null $capability
     * @return array{decision: string, status: string, reasonCode: string, policyVersion: string} */
    public function decide(array $interpretation, ?array $capability = null): array
    {
        $codes = array_column($interpretation['intents'], 'code');
        $productEntities = array_filter($interpretation['entities'] ?? [], fn (array $entity): bool => in_array($entity['type'], ['PRODUCT_CODE', 'PRODUCT_CATEGORY', 'PRODUCT_NAME', 'COLOR', 'SIZE', 'ANAPHORIC_REFERENCE'], true)
        );
        $related = array_intersect($codes, ['PURCHASE_REQUEST', 'RESERVATION_REQUEST', 'PRICE_INQUIRY', 'VARIANT_INQUIRY', 'SHOW_PRODUCT', 'SHOW_AGAIN', 'AVAILABILITY_INQUIRY', 'PRODUCT_DETAILS', 'PURCHASE_INTEREST', 'PRODUCT_COMPARISON', 'PRODUCT_PREFERENCE', 'PRODUCT_REJECTION', 'PRICE_OBJECTION', 'AVAILABILITY_OBJECTION', 'PRODUCT_OBJECTION']) !== []
            || $productEntities !== [] || ($interpretation['productReferences'] ?? []) !== [];
        $useful = $related && ! in_array('SPAM', $codes, true);
        $base = ['decision' => 'evidence_not_needed', 'status' => 'not_needed', 'reasonCode' => 'NO_USEFUL_PRODUCT_EVIDENCE', 'policyVersion' => config('commercial.policy_version')];
        if (! $useful) {
            return $base;
        }
        if (! config('commercial.evidence_enabled')) {
            return [...$base, 'decision' => 'media_unavailable', 'status' => 'disabled', 'reasonCode' => 'MEDIA_DISABLED'];
        }
        if (! $capability || ! $capability['media_available']) {
            return [...$base, 'decision' => 'media_unavailable', 'status' => 'unavailable', 'reasonCode' => 'NO_MEDIA_SOURCE'];
        }
        if (! $capability['consent'] || ! $capability['capture_enabled']) {
            return [...$base, 'decision' => 'media_unavailable', 'status' => 'disabled', 'reasonCode' => 'MEDIA_DISABLED'];
        }
        if (! $capability['remaining_captures']) {
            return [...$base, 'decision' => 'media_unavailable', 'status' => 'unavailable', 'reasonCode' => 'STORAGE_LIMIT'];
        }

        return [...$base, 'decision' => 'evidence_requested', 'status' => 'pending', 'reasonCode' => in_array($interpretation['productStatus'], ['UNRESOLVED', 'SUGGESTED', 'CONFLICTING_EVIDENCE'], true) ? 'COMMERCIAL_UNRESOLVED_PRODUCT' : 'COMMERCIAL_PRODUCT_CONTEXT'];
    }
}
