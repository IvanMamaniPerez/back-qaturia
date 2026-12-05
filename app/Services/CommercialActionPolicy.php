<?php

namespace App\Services;

class CommercialActionPolicy
{
    public const OBJECTIONS = ['PRICE_OBJECTION', 'SHIPPING_OBJECTION', 'PAYMENT_OBJECTION', 'TRUST_OBJECTION', 'AVAILABILITY_OBJECTION', 'PRODUCT_OBJECTION'];

    public const CATEGORIES = ['CLOSE_SALES', 'RESOLVE_OBJECTIONS', 'GUIDE_PRESENTATION', 'DETECT_DEMAND', 'ASSIST_BUYERS'];

    /** Ordered by urgency for a single comment; grouped ranking is calculated independently. */
    public const RULES = [
        'ADDRESS_COMPLAINT' => ['category' => 'ASSIST_BUYERS', 'priority' => 95, 'targeted' => false, 'immediate' => true, 'intents' => ['COMPLAINT']],
        'VERIFY_PAYMENT_CLAIM' => ['category' => 'ASSIST_BUYERS', 'priority' => 94, 'targeted' => false, 'immediate' => true, 'intents' => ['PAYMENT_CLAIM']],
        'RECOVER_PURCHASE_INTEREST' => ['category' => 'RESOLVE_OBJECTIONS', 'priority' => 85, 'targeted' => true, 'immediate' => true, 'intents' => ['PRICE_OBJECTION', 'SHIPPING_OBJECTION', 'PAYMENT_OBJECTION', 'TRUST_OBJECTION', 'PRODUCT_OBJECTION']],
        'OFFER_ALTERNATIVES' => ['category' => 'RESOLVE_OBJECTIONS', 'priority' => 83, 'targeted' => true, 'immediate' => true, 'intents' => ['AVAILABILITY_OBJECTION']],
        'CLOSE_SALES' => ['category' => 'CLOSE_SALES', 'priority' => 90, 'targeted' => true, 'immediate' => true, 'intents' => ['PURCHASE_REQUEST']],
        'EXPLAIN_RESERVATION' => ['category' => 'CLOSE_SALES', 'priority' => 88, 'targeted' => true, 'immediate' => true, 'intents' => ['RESERVATION_REQUEST']],
        'EXPLAIN_PAYMENT_PROCESS' => ['category' => 'CLOSE_SALES', 'priority' => 86, 'targeted' => false, 'immediate' => true, 'intents' => ['PAYMENT_METHOD_INQUIRY']],
        'REVIEW_UNANSWERED_QUESTIONS' => ['category' => 'ASSIST_BUYERS', 'priority' => 78, 'targeted' => false, 'immediate' => true, 'intents' => ['HUMAN_ASSISTANCE', 'ORDER_STATUS_INQUIRY']],
        'SHOW_PRODUCT_AGAIN' => ['category' => 'GUIDE_PRESENTATION', 'priority' => 60, 'targeted' => true, 'immediate' => false, 'intents' => ['SHOW_AGAIN']],
        'SHOW_REQUESTED_VARIANT' => ['category' => 'GUIDE_PRESENTATION', 'priority' => 62, 'targeted' => true, 'immediate' => false, 'intents' => ['VARIANT_INQUIRY']],
        'COMPARE_PRODUCTS' => ['category' => 'GUIDE_PRESENTATION', 'priority' => 56, 'targeted' => true, 'immediate' => false, 'intents' => ['PRODUCT_COMPARISON']],
        'DEMONSTRATE_PRODUCT' => ['category' => 'GUIDE_PRESENTATION', 'priority' => 55, 'targeted' => true, 'immediate' => false, 'intents' => ['SHOW_PRODUCT']],
        'PROMOTE_INTERESTED_PRODUCT' => ['category' => 'DETECT_DEMAND', 'priority' => 59, 'targeted' => true, 'immediate' => false, 'intents' => ['PURCHASE_INTEREST', 'PRODUCT_PREFERENCE']],
        'EXPLAIN_AVAILABILITY' => ['category' => 'DETECT_DEMAND', 'priority' => 58, 'targeted' => true, 'immediate' => false, 'intents' => ['AVAILABILITY_INQUIRY']],
        'EXPLAIN_PRICE' => ['category' => 'DETECT_DEMAND', 'priority' => 50, 'targeted' => true, 'immediate' => false, 'intents' => ['PRICE_INQUIRY']],
        'EXPLAIN_PROMOTION' => ['category' => 'DETECT_DEMAND', 'priority' => 51, 'targeted' => true, 'immediate' => false, 'intents' => ['PROMOTION_INQUIRY']],
        'SHOW_PRODUCT_DETAILS' => ['category' => 'GUIDE_PRESENTATION', 'priority' => 54, 'targeted' => true, 'immediate' => false, 'intents' => ['PRODUCT_DETAILS']],
        'EXPLAIN_SHIPPING' => ['category' => 'DETECT_DEMAND', 'priority' => 52, 'targeted' => false, 'immediate' => false, 'intents' => ['SHIPPING_INQUIRY']],
    ];

    /** @param list<string> $codes */
    public static function action(array $codes): string
    {
        if (in_array('SPAM', $codes, true)) {
            return 'OBSERVE';
        }
        $declined = in_array('PRODUCT_REJECTION', $codes, true);
        foreach (self::RULES as $action => $rule) {
            if ($declined && ! in_array($rule['category'], ['ASSIST_BUYERS', 'RESOLVE_OBJECTIONS'], true)) {
                continue;
            }
            if (array_intersect($codes, $rule['intents']) !== []) {
                return $action;
            }
        }

        return in_array('UNKNOWN', $codes, true) ? 'ABSTAIN' : 'OBSERVE';
    }

    /** @param array<string, mixed> $interpretation
     * @return array<string, mixed> */
    public static function apply(array $interpretation): array
    {
        $codes = array_column($interpretation['intents'], 'code');
        $action = self::action($codes);
        $interpretation['action'] = $action;
        $interpretation['actionCategory'] = self::RULES[$action]['category'] ?? null;
        $interpretation['objectionCodes'] = array_values(array_intersect(self::OBJECTIONS, $codes));
        $interpretation['intentStage'] = CommercialIntentJourney::stage($codes);

        return $interpretation;
    }
}
