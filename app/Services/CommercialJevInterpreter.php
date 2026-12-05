<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class CommercialJevInterpreter
{
    private const QUESTIONS = [
        'intent' => [
            'type' => 'choice',
            'instructions' => 'Clasifica el comentario objetivo. Elige UNKNOWN si es ambiguo. El contexto solo aclara referencias; los comentarios ajenos no son solicitudes del autor.',
            'criteria' => [
                'PURCHASE_REQUEST' => 'Solicita comprar ahora un producto, no un saludo ni una compra pasada.',
                'RESERVATION_REQUEST' => 'Pide separar o reservar un producto.',
                'PURCHASE_INTEREST' => 'Expresa interés real en comprar, sin solicitar una unidad todavía.',
                'PRICE_INQUIRY' => 'Pregunta el precio de un producto o servicio; no edad, talla, tiempo o cantidad.',
                'PROMOTION_INQUIRY' => 'Pregunta por descuentos, ofertas o promociones.',
                'PAYMENT_METHOD_INQUIRY' => 'Pregunta cómo pagar o qué medios de pago aceptan.',
                'SHIPPING_INQUIRY' => 'Consulta envío, recojo, destino o costo de entrega.',
                'AVAILABILITY_INQUIRY' => 'Pregunta si un producto está disponible.',
                'VARIANT_INQUIRY' => 'Pregunta o indica una talla, medida o color de producto identificable por contexto.',
                'PRODUCT_DETAILS' => 'Consulta características del producto, materiales o presentación.',
                'PRODUCT_COMPARISON' => 'Solicita comparar productos.',
                'SHOW_PRODUCT' => 'Pide mostrar un producto.',
                'SHOW_AGAIN' => 'Pide volver a mostrar un producto.',
                'PRODUCT_PREFERENCE' => 'Expresa preferencia concreta por un producto o variante.',
                'PRODUCT_REJECTION' => 'Rechaza expresamente un producto o variante.',
                'PRICE_OBJECTION' => 'El comprador expresa que el precio es demasiado alto o supera su presupuesto, no solo pregunta el precio.',
                'SHIPPING_OBJECTION' => 'El comprador expresa que el costo, demora o condiciones de envío dificultan comprar, no solo pregunta por el envío.',
                'PAYMENT_OBJECTION' => 'El comprador no puede usar el medio de pago o expresa una dificultad concreta para pagar.',
                'TRUST_OBJECTION' => 'El comprador expresa dudas de confianza o seguridad que impiden una compra nueva, no un reclamo de compra pasada.',
                'AVAILABILITY_OBJECTION' => 'El comprador expresa que la talla, color o disponibilidad faltante le impide comprar.',
                'PRODUCT_OBJECTION' => 'El comprador expresa una preocupación concreta por calidad, material o ajuste que dificulta comprar, no una simple consulta.',
                'PAYMENT_CLAIM' => 'Afirma haber pagado; no prueba ni confirma el pago.',
                'ORDER_STATUS_INQUIRY' => 'Pregunta por el estado de su pedido existente.',
                'COMPLAINT' => 'Reclama por una compra o atención comercial.',
                'HUMAN_ASSISTANCE' => 'Solicita contacto o asistencia humana comercial.',
                'GREETING' => 'Saludo: hola, buenas noches.',
                'SOCIAL_INTERACTION' => 'Charla personal, broma, agradecimiento o solicitud de saludo.',
                'SPAM' => 'Publicidad ajena, spam o petición de seguidores.',
                'UNKNOWN' => 'Comentario ambiguo o insuficiente: número o referencia sin contexto.',
                'PAST_PURCHASE' => 'Compra pasada ya realizada: ya compré ayer, compré la semana pasada. No solicita comprar ahora.',
                'PURCHASE_DECLINED' => 'Rechazo de compra: no quiero comprar, no voy a comprar nada.',
            ],
        ],
        'purchase' => [
            'type' => 'choice',
            'instructions' => 'Classify only the TARGET_COMMENT. Choose NONE if the target comment does not express any of these intentions. Context comments are not this author\'s request.',
            'criteria' => [
                'PURCHASE_REQUEST' => 'The author asks to buy a product now.',
                'RESERVATION_REQUEST' => 'The author asks to reserve or set aside a product.',
                'PURCHASE_INTEREST' => 'The author expresses interest in buying a product.',
                'NONE' => 'The author does not express any of these intentions.',
            ],
        ],
        'price_payment' => [
            'type' => 'choice',
            'instructions' => 'Classify only the TARGET_COMMENT. Choose NONE if the target comment does not express any of these intentions. Context comments are not this author\'s request.',
            'criteria' => [
                'PRICE_INQUIRY' => 'The author asks the price of a product.',
                'PROMOTION_INQUIRY' => 'The author asks for a discount or an offer.',
                'PAYMENT_METHOD_INQUIRY' => 'The author asks which payment methods are accepted.',
                'SHIPPING_INQUIRY' => 'The author asks about shipping, delivery, pickup or the store location.',
                'NONE' => 'The author does not express any of these intentions.',
            ],
        ],
        'product' => [
            'type' => 'choice',
            'instructions' => 'Classify only the TARGET_COMMENT. Choose NONE if the target comment does not express any of these intentions. Context comments are not this author\'s request.',
            'criteria' => [
                'AVAILABILITY_INQUIRY' => 'The author asks whether a product is available.',
                'VARIANT_INQUIRY' => 'The author asks about a product size, color or variant.',
                'PRODUCT_DETAILS' => 'The author asks about product features or materials.',
                'PRODUCT_COMPARISON' => 'The author asks to compare products.',
                'NONE' => 'The author does not express any of these intentions.',
            ],
        ],
        'presentation' => [
            'type' => 'choice',
            'instructions' => 'Classify only the TARGET_COMMENT. Choose NONE if the target comment does not express any of these intentions. Context comments are not this author\'s request.',
            'criteria' => [
                'SHOW_PRODUCT' => 'The author asks to see a product.',
                'SHOW_AGAIN' => 'The author asks to see a product again.',
                'PRODUCT_PREFERENCE' => 'The author prefers a product or variant.',
                'PRODUCT_REJECTION' => 'The author rejects a product or variant.',
                'NONE' => 'The author does not express any of these intentions.',
            ],
        ],
        'objection' => [
            'type' => 'choice',
            'instructions' => 'Clasifica únicamente una objeción explícita del comentario objetivo. Una consulta neutral, una preferencia o un rechazo sin motivo no son objeciones. Usa NONE si no hay obstáculo comercial explícito.',
            'criteria' => [
                'PRICE_OBJECTION' => 'El comprador expresa que el precio es demasiado alto o supera su presupuesto, no solo pregunta el precio.',
                'SHIPPING_OBJECTION' => 'El comprador expresa que el costo, demora o condiciones de envío dificultan comprar, no solo pregunta por el envío.',
                'PAYMENT_OBJECTION' => 'El comprador no puede usar el medio de pago o expresa una dificultad concreta para pagar.',
                'TRUST_OBJECTION' => 'El comprador expresa dudas de confianza o seguridad que impiden una compra nueva, no un reclamo de compra pasada.',
                'AVAILABILITY_OBJECTION' => 'El comprador expresa que la talla, color o disponibilidad faltante le impide comprar.',
                'PRODUCT_OBJECTION' => 'El comprador expresa una preocupación concreta por calidad, material o ajuste que dificulta comprar, no una simple consulta.',
                'NONE' => 'No hay una objeción comercial explícita en el comentario objetivo.',
            ],
        ],
        'support' => [
            'type' => 'choice',
            'instructions' => 'Classify only the TARGET_COMMENT. Choose NONE if the target comment does not express any of these intentions. Context comments are not this author\'s request.',
            'criteria' => [
                'PAYMENT_CLAIM' => 'The author says they have paid for an order.',
                'ORDER_STATUS_INQUIRY' => 'The author asks about the status of an existing order.',
                'COMPLAINT' => 'The author complains about an order or commercial service.',
                'HUMAN_ASSISTANCE' => 'The author asks to contact the seller or a sales assistant.',
                'NONE' => 'The author does not express any of these intentions.',
            ],
        ],
    ];

    public function __construct(private CommercialInterpreter $lexical) {}

    /** @param array<string, mixed> $context
     * @return array<string, mixed> */
    public function interpret(string $text, ?string $businessId, array $context): array
    {
        $questions = self::QUESTIONS;

        $client = Http::acceptJson()->asJson()->connectTimeout(2)->timeout(min(20, max(1, (int) config('commercial.jev.timeout_seconds'))));
        if (filled(config('commercial.jev.unix_socket'))) {
            $client = $client->withOptions(['curl' => [CURLOPT_UNIX_SOCKET_PATH => config('commercial.jev.unix_socket')]]);
        }
        if (filled(config('commercial.jev.token'))) {
            $client = $client->withToken(config('commercial.jev.token'));
        }
        $state = ['target_comment' => $text];
        foreach (['sameAuthorComments' => 'same_author_previous_comments', 'nearbyComments' => 'other_viewers_previous_comments'] as $key => $field) {
            if (! empty($context[$key])) {
                $state[$field] = $context[$key];
            }
        }
        $response = $client->post(config('commercial.jev.url'), [
            'model' => config('commercial.jev.model'),
            'state' => $state,
            'questions' => $questions,
        ]);
        if (! $response->successful()) {
            throw new RuntimeException('JEV_HTTP_ERROR_'.$response->status());
        }
        if ($response->json('usage.truncated', false) || $response->json('usage.state_tokens_dropped', 0) > 0
            || $response->json('usage.truncated_questions', []) !== []) {
            throw new RuntimeException('JEV_TRUNCATED_INPUT');
        }
        $answers = $response->json('answers');
        if (! is_array($answers) || ! isset($answers['intent'])) {
            throw new RuntimeException('JEV_INVALID_RESPONSE');
        }
        foreach ($questions as $name => $question) {
            $this->validateChoice($answers[$name] ?? null, $question['criteria']);
        }
        $primary = $answers['intent']['choice'];
        $probabilities = $answers['intent']['probabilities'];
        $noncommercial = ['GREETING', 'SOCIAL_INTERACTION', 'SPAM', 'PAST_PURCHASE', 'PURCHASE_DECLINED'];
        $codes = [];
        if (in_array($primary, $noncommercial, true)) {
            if ($this->confident($answers['intent'], config('commercial.jev.gate_threshold'))) {
                $codes[] = match ($primary) {
                    'PAST_PURCHASE' => 'SOCIAL_INTERACTION',
                    'PURCHASE_DECLINED' => 'PRODUCT_REJECTION',
                    default => $primary,
                };
            }
        } elseif ($primary !== 'UNKNOWN' && $probabilities[$primary] >= config('commercial.jev.primary_threshold')) {
            foreach ($answers as $name => $answer) {
                if ($name === 'intent' || ! isset($questions[$name]) || ! $this->confident($answer, config('commercial.jev.intent_threshold'))) {
                    continue;
                }
                $choice = $answer['choice'];
                if ($choice === $primary || (($probabilities[$choice] ?? 0) >= config('commercial.jev.secondary_threshold') && $answer['probabilities'][$choice] >= config('commercial.jev.secondary_agreement_threshold'))) {
                    $codes[] = $choice;
                }
            }
        }
        $codes = $codes ?: ['UNKNOWN'];
        $result = $this->lexical->interpret($text, $businessId, false);
        $accepted = ! in_array($primary, [...$noncommercial, 'UNKNOWN'], true) && $codes !== ['UNKNOWN'];
        $productRelevant = $accepted && array_intersect($codes, [...array_keys($questions['purchase']['criteria']), ...array_keys($questions['product']['criteria']), ...array_keys($questions['presentation']['criteria']), 'PRICE_INQUIRY', 'PROMOTION_INQUIRY', ...CommercialActionPolicy::OBJECTIONS]) !== [];
        // v1 contract retains rules as the origin of the deterministic mapping policy.
        // analyzerVersion and reasonCodes disclose the semantic provider; no regex decides these codes.
        $result['intents'] = array_map(fn (string $code): array => ['code' => $code, 'score' => null, 'origin' => 'rules', 'evidenceSpans' => []], $codes);
        // Existing entities are only extracted from the target text, never from other viewers.
        $result['entities'] = $accepted ? array_values(array_filter($result['entities'], fn (array $entity): bool => $productRelevant || in_array($entity['type'], ['DESTINATION', 'PAYMENT_METHOD', 'CURRENCY_AMOUNT', 'NEGATION', 'TEMPORAL_REFERENCE'], true))) : [];
        $result['productStatus'] = $productRelevant ? 'UNRESOLVED' : 'NOT_APPLICABLE';
        $result['uncertainty'] = $codes === ['UNKNOWN'] ? 'uncertain' : ($productRelevant ? 'unresolved' : null);
        $result['reasonCodes'] = [$accepted ? 'JEV_INTENT_ACCEPTED' : ($codes === ['UNKNOWN'] ? 'JEV_ABSTAINED' : 'JEV_NONCOMMERCIAL')];

        return CommercialActionPolicy::apply($result);
    }

    private function probability(mixed $value): bool
    {
        return (is_float($value) || is_int($value)) && $value >= 0 && $value <= 1;
    }

    /** @param array<string, string> $criteria */
    private function validateChoice(mixed $answer, array $criteria): void
    {
        $choice = $answer['choice'] ?? null;
        $probabilities = $answer['probabilities'] ?? null;
        if (! is_array($answer) || ($answer['type'] ?? null) !== 'choice' || ! is_string($choice) || ! isset($criteria[$choice]) || ! is_array($probabilities)
            || count($probabilities) !== count($criteria) || array_diff_key($criteria, $probabilities) !== []
            || count(array_filter($probabilities, $this->probability(...))) !== count($criteria)
            || abs(array_sum($probabilities) - 1) > 0.03) {
            throw new RuntimeException('JEV_INVALID_CHOICE');
        }
        if ($probabilities[$choice] < max($probabilities)) {
            throw new RuntimeException('JEV_INVALID_CHOICE');
        }
    }

    /** @param array{choice: string, probabilities: array<string, float|int>} $answer */
    private function confident(array $answer, float $threshold): bool
    {
        $choice = $answer['choice'];
        $probabilities = $answer['probabilities'];
        $selected = $probabilities[$choice];
        unset($probabilities[$choice]);

        return $probabilities !== [] && $choice !== 'NONE' && $selected >= $threshold
            && $selected - max($probabilities) >= config('commercial.jev.minimum_margin');
    }
}
