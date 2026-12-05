<?php

namespace App\Services;

class CommercialIntentJourney
{
    public const STAGES = ['EXPLORING', 'INTERESTED', 'READY_TO_BUY', 'PAYMENT_INQUIRY', 'PAYMENT_REPORTED', 'BLOCKED', 'DECLINED'];

    /** @param list<string> $codes */
    public static function stage(array $codes): ?string
    {
        if (in_array('SPAM', $codes, true)) {
            return null;
        }
        if (array_intersect($codes, CommercialActionPolicy::OBJECTIONS) !== []) {
            return 'BLOCKED';
        }

        foreach ([
            'DECLINED' => ['PRODUCT_REJECTION'],
            'PAYMENT_REPORTED' => ['PAYMENT_CLAIM'],
            'PAYMENT_INQUIRY' => ['PAYMENT_METHOD_INQUIRY'],
            'READY_TO_BUY' => ['PURCHASE_REQUEST', 'RESERVATION_REQUEST'],
            'INTERESTED' => ['PURCHASE_INTEREST', 'PRODUCT_PREFERENCE'],
            'EXPLORING' => ['PRICE_INQUIRY', 'PROMOTION_INQUIRY', 'AVAILABILITY_INQUIRY', 'VARIANT_INQUIRY', 'PRODUCT_DETAILS', 'PRODUCT_COMPARISON', 'SHOW_PRODUCT', 'SHOW_AGAIN', 'SHIPPING_INQUIRY'],
        ] as $stage => $intents) {
            if (array_intersect($codes, $intents) !== []) {
                return $stage;
            }
        }

        return null;
    }

    /** A strict advance requires the same known author, the same confirmed product/variant,
     * and two different observation instants. A payment report is never a payment confirmation.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array{stage: string, previousStage: ?string, advanced: bool}>
     */
    public function transitions(array $rows): array
    {
        usort($rows, fn (array $a, array $b): int => strcmp($a['observedAt'], $b['observedAt']) ?: strcmp($a['eventId'], $b['eventId']));
        $history = [];
        $result = [];
        $ranks = array_flip(['EXPLORING', 'INTERESTED', 'READY_TO_BUY', 'PAYMENT_INQUIRY', 'PAYMENT_REPORTED']);
        foreach ($rows as $row) {
            $stage = self::stage($row['intents']);
            if ($stage === null || empty($row['authorKey']) || $row['product'] === null) {
                continue;
            }
            $attributes = $row['product']['variationId'] === null ? array_values(array_filter($row['attributes'] ?? [], fn (array $attribute): bool => $attribute['type'] !== 'PRODUCT_CATEGORY')) : [];
            $key = json_encode([$row['authorKey'], $row['product']['productId'], $row['product']['variationId'], $attributes], JSON_THROW_ON_ERROR);
            $previous = $history[$key] ?? null;
            $previousStage = $previous !== null && $previous['time'] < $row['observedAt'] ? $previous['stage'] : null;
            $result[$row['eventId']] = [
                'stage' => $stage,
                'previousStage' => $previousStage,
                'advanced' => isset($ranks[$stage], $ranks[$previousStage ?? '']) && $ranks[$stage] > $ranks[$previousStage],
            ];
            if ($previous === null || $previous['time'] < $row['observedAt']) {
                $history[$key] = ['stage' => $stage, 'time' => $row['observedAt']];
            } elseif ($previous['stage'] !== $stage) {
                // A simultaneous conflicting observation is not an ordered stage.
                $history[$key]['stage'] = null;
            }
        }

        return $result;
    }
}
