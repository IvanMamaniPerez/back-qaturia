<?php

namespace App\Services;

class CommercialInterpreter
{
    public const INTENTS = [
        'PRICE_INQUIRY', 'AVAILABILITY_INQUIRY', 'VARIANT_INQUIRY', 'PRODUCT_DETAILS', 'SHIPPING_INQUIRY',
        'PAYMENT_METHOD_INQUIRY', 'PROMOTION_INQUIRY', 'PURCHASE_INTEREST', 'PURCHASE_REQUEST', 'RESERVATION_REQUEST',
        'PAYMENT_CLAIM', 'ORDER_STATUS_INQUIRY', 'COMPLAINT', 'HUMAN_ASSISTANCE', 'SHOW_PRODUCT', 'SHOW_AGAIN',
        'PRODUCT_COMPARISON', 'PRODUCT_PREFERENCE', 'PRODUCT_REJECTION', 'GREETING', 'SOCIAL_INTERACTION', 'SPAM', 'UNKNOWN',
        ...CommercialActionPolicy::OBJECTIONS,
    ];

    public const ENTITY_TYPES = ['PRODUCT_CODE', 'PRODUCT_CATEGORY', 'PRODUCT_NAME', 'COLOR', 'SIZE', 'QUANTITY', 'CURRENCY_AMOUNT', 'DESTINATION', 'NEGATION', 'TEMPORAL_REFERENCE', 'ANAPHORIC_REFERENCE', 'PAYMENT_METHOD'];

    public const PRODUCT_STATES = ['EXPLICIT_CONFIRMED', 'CONTEXT_CONFIRMED', 'SUGGESTED', 'UNRESOLVED', 'NOT_APPLICABLE', 'CONFLICTING_EVIDENCE'];

    public function __construct(private CommercialTextNormalizer $normalizer) {}

    /** @return array<string, mixed> */
    public function interpret(string $text, ?string $businessId = null, bool $classifyIntents = true): array
    {
        $normalized = $this->normalizer->normalize($text, $businessId);
        $search = $normalized['searchText'];
        $rules = [
            'PRICE_INQUIRY' => '/\b(precio|cuanto|cuesta|costo|vale)\b/u',
            'AVAILABILITY_INQUIRY' => '/\b(hay|queda|tienes|tienen|tendra|tendran|tendras|disponible|stock)\b/u',
            'VARIANT_INQUIRY' => '/\b(talla|tallas|color|colores|medida)\b/u',
            'PRODUCT_DETAILS' => '/\b(material|tela|marca|calidad|caracteristicas|seda|forro|stretch|medir|cadera|cintura|por unidad|por docena|por media docena|que mas vende|que mas venden|cada estilo|escoger tallas|viene surtidas)\b/u',
            'SHIPPING_INQUIRY' => '/\b(envian|envio|envios|envias|delivery|entrega|entregan|entregas|mandan|recoger|recojo|retiro|direccion|ubicacion|donde se ubican|donde se encuentran|donde queda (?:su |la )?tienda)\b/u',
            'PAYMENT_METHOD_INQUIRY' => '/\b(aceptan|aceptas|como pago|donde (?:pago|yapeo|deposito)|medios de pago|metodos de pago|contra entrega|contraentrega)\b/u',
            'PROMOTION_INQUIRY' => '/\b(oferta|promocion|descuento|rebaja)\b/u',
            'PURCHASE_INTEREST' => '/\b(me interesa|me gusta|compraria)\b/u',
            'PURCHASE_REQUEST' => '/\b(quiero|dame|vendame|vendeme|compro|llevare|me llevo|lo llevo|la llevo)\b/u',
            'RESERVATION_REQUEST' => '/\b(separa|separame|reserva|reservame|guardame|apartame)\b/u',
            'PAYMENT_CLAIM' => '/\b(pague|ya deposite|ya transferi|ya yapee|(?:he|hemos|esta) pagado)\b/u',
            'ORDER_STATUS_INQUIRY' => '/\b(mi pedido|mi orden|mi compra|seguimiento)\b/u',
            'COMPLAINT' => '/\b(reclamo|estafa|roto|defectuoso|no llego|queja|no (?:me )?(?:envia|envian|responde|responden|respond))\b/u',
            'HUMAN_ASSISTANCE' => '/\b(asesor|hablar con (?:un )?humano|atencion humana|ayudame|ayuda|atiendeme|whatsapp|wsp|numero de contacto)\b/u',
            'SHOW_PRODUCT' => '/\b(muestra|muestrame|muestre|muestreme|muestren|ensen[ae]|ensen[ae]me|enseñ[ae]|enseñ[ae]me|enseñen|quiero ver|puedes mostrar)\b/u',
            'SHOW_AGAIN' => '/\b(otra vez|de nuevo|muestra la anterior)\b/u',
            'PRODUCT_COMPARISON' => '/\b(diferencia|comparar|mejor que|versus)\b/u',
            'PRODUCT_PREFERENCE' => '/\b(prefiero|me gusta)\b/u',
            'PRODUCT_REJECTION' => '/\b(no quiero|no me gusta|no negro|no azul|no roja)\b/u',
            'GREETING' => '/\b(hola|buenas|buenos dias|buenas tardes|buenas noches)\b/u',
            'SOCIAL_INTERACTION' => '/(?:\b(gracias|jaja(?:ja)*|jajaj|jajajs|saludos|hermosa|felicidades|felicitaciones)\b|[\x{1F602}\x{1F923}]|\[ laughcry \])/u',
            'SPAM' => '/(?:https?\s*:\s*\/\s*\/|\b(sigueme|gana dinero|visita mi perfil)\b)/u',
        ];
        $intents = [];
        foreach ($classifyIntents ? $rules : [] as $intent => $pattern) {
            if (preg_match($pattern, $search)) {
                $intents[] = ['code' => $intent, 'score' => null, 'origin' => 'rules', 'evidenceSpans' => $this->ruleSpans($pattern, $normalized['tokens'])];
            }
        }
        if ($classifyIntents && (preg_match('/\b(?:alguien|quien|ella|el|ellos|ellas) (?:ya )?compro\b/u', $search) || preg_match('/\bquiero (?:saber|consultar|preguntar|ver|conocer|informacion)\b/u', $search))) {
            $intents = array_values(array_filter($intents, fn (array $intent): bool => $intent['code'] !== 'PURCHASE_REQUEST'));
        }
        if ($classifyIntents && preg_match('/\b\d+ (?:sol|soles|dolar|dolares) \?/u', $search) && ! in_array('PRICE_INQUIRY', array_column($intents, 'code'), true)) {
            $intents[] = ['code' => 'PRICE_INQUIRY', 'score' => null, 'origin' => 'rules', 'evidenceSpans' => $this->ruleSpans('/\b\d+ (?:sol|soles|dolar|dolares) \?/u', $normalized['tokens'])];
        }
        $entities = [];
        $numericSizes = $this->numericSizes($normalized['tokens']);
        $moneyPattern = '/(?|(?:S\s*\/\s*\.?|PEN\s*|USD\s*|US\$\s*|\$\s*)\s*(\d+(?:[.,]\d{1,2})?)|(\d+(?:[.,]\d{1,2})?)\s*(?:sol(?:es)?|d[oó]lar(?:es)?)\b)/iu';
        preg_match_all($moneyPattern, $text, $money, PREG_OFFSET_CAPTURE);
        $moneySpans = array_map(fn (array $match): array => [mb_strlen(substr($text, 0, $match[1])), mb_strlen(substr($text, 0, $match[1])) + mb_strlen($match[0])], $money[0]);
        $negative = false;
        $hadNegation = false;
        $positivePurchase = false;
        $numbers = ['un' => 1, 'una' => 1, 'uno' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9, 'diez' => 10];
        $colors = ['negro' => 'negro', 'negra' => 'negro', 'negros' => 'negro', 'negras' => 'negro', 'azul' => 'azul', 'azules' => 'azul', 'rojo' => 'rojo', 'roja' => 'rojo', 'rojas' => 'rojo', 'rojos' => 'rojo', 'blanco' => 'blanco', 'blanca' => 'blanco', 'blancos' => 'blanco', 'blancas' => 'blanco', 'verde' => 'verde', 'marron' => 'marron', 'rosada' => 'rosado', 'rosadas' => 'rosado', 'rosado' => 'rosado', 'rosa' => 'rosado', 'beige' => 'beige', 'amarillo' => 'amarillo'];
        $values = array_column($normalized['tokens'], 'value');
        $apparelContext = array_intersect($values, ['vestido', 'falda', 'pantalon', 'blusa', 'camisa', 'polo', 'casaca']) !== [];
        $standaloneAlphaSize = preg_match('/^(?:en )?(?:xxs|xs|s|m|l|xl|xxl|xxxl)\s*[?!.]*$/u', $search) === 1;
        $ambiguousNumericReply = preg_match('/^\s*(?:(?:yo|en)\s*)?\d{1,4}\s*[!?.,]*\s*$/iu', $text) === 1;
        foreach ($normalized['tokens'] as $index => $token) {
            $value = $token['value'];
            $previous = $normalized['tokens'][$index - 1]['value'] ?? '';
            $insideMoney = count(array_filter($moneySpans, fn (array $span): bool => $token['span'][0] >= $span[0] && $token['span'][1] <= $span[1])) > 0;
            if (in_array($value, [',', '.', ';', 'pero'], true)) {
                $negative = false;
            }
            if (in_array($value, ['quiero', 'prefiero', 'dame', 'compro'], true) && $previous !== 'no') {
                $negative = false;
                $positivePurchase = true;
            }
            if (in_array($value, ['no', 'sin', 'nunca'], true)) {
                $negative = true;
                $hadNegation = true;
                $entities[] = $this->entity('NEGATION', $token, $value, 'negative');
            }
            $polarity = $negative ? 'negative' : 'positive';
            $numericSize = $numericSizes[$index] ?? null;
            if ($numericSize !== null && ! $insideMoney) {
                $entities[] = $this->entity('SIZE', ['source' => mb_substr($text, $numericSize['span'][0], $numericSize['span'][1] - $numericSize['span'][0]), 'span' => $numericSize['span']], $numericSize['value'], $polarity);
            }
            if (isset($colors[$value])) {
                $entities[] = $this->entity('COLOR', $token, $colors[$value], $polarity);
            }
            $alphaSize = preg_match('/^(xxs|xs|s|m|l|xl|xxl|xxxl)$/', $value) === 1;
            $explicitAlphaSize = $alphaSize && ($apparelContext || $standaloneAlphaSize || in_array($previous, ['talla', 'tallas'], true) || $token['source'] === mb_strtoupper($token['source']));
            if ($numericSize === null && ! $insideMoney && ($explicitAlphaSize || $previous === 'talla' && preg_match('/^\d{1,2}$/', $value))) {
                $entities[] = $this->entity('SIZE', $token, mb_strtoupper($value), $polarity);
            }
            if (isset($numbers[$value]) || preg_match('/^x?\d{1,4}$/', $value)) {
                $quantity = $numbers[$value] ?? (int) ltrim($value, 'x');
                $unitPrice = ($normalized['tokens'][$index + 1]['value'] ?? '') === 'cada' && in_array($normalized['tokens'][$index + 2]['value'] ?? '', ['par', 'unidad'], true);
                if (! $ambiguousNumericReply && $previous !== 'yo' && ! $unitPrice && $numericSize === null && ! $insideMoney && ! in_array($previous, ['talla', 'tallas'], true) && $quantity > 0 && ! in_array($previous, ['s', '$', '/'], true)) {
                    $entities[] = $this->entity('QUANTITY', $token, $quantity, $polarity);
                }
            }
            if (preg_match('/^(?=.*\p{L})(?=.*\d)[\p{L}\p{N}]+(?:[-_][\p{L}\p{N}]+)*$/u', $value) && ! preg_match('/^(?:x|yo)\d+$/', $value)) {
                $entities[] = $this->entity('PRODUCT_CODE', $token, $token['source'], $polarity);
            }
            if (in_array($value, ['casaca', 'polo', 'polos', 'pantalon', 'vestido', 'falda', 'blusa', 'camisa', 'zapatillas', 'zapato', 'botin', 'tacon', 'pantufla', 'deportivo', 'repuesto', 'filtro'], true)) {
                $entities[] = $this->entity('PRODUCT_CATEGORY', $token, $value, $polarity);
            }
            if ($value === 'docena' || $value === 'unidad') {
                $half = $value === 'docena' && $previous === 'media';
                $first = $half ? $normalized['tokens'][$index - 1] : $token;
                $span = [$first['span'][0], $token['span'][1]];
                $entities[] = $this->entity('QUANTITY', ['source' => mb_substr($text, $span[0], $span[1] - $span[0]), 'span' => $span], $value === 'unidad' ? 1 : ($half ? 6 : 12), $polarity);
            }
            if (in_array($value, ['esa', 'ese', 'eso', 'anterior', 'aquella', 'este', 'esta'], true)) {
                $entities[] = $this->entity('ANAPHORIC_REFERENCE', $token, $value, $polarity);
            }
            if (in_array($value, ['ayer', 'hoy', 'mañana', 'antes', 'anterior'], true)) {
                $entities[] = $this->entity('TEMPORAL_REFERENCE', $token, $value, $polarity);
            }
            if (in_array($value, ['yape', 'plin', 'efectivo', 'transferencia', 'tarjeta'], true)) {
                $entities[] = $this->entity('PAYMENT_METHOD', $token, $value, $polarity);
            }
            if ($previous === 'a' && preg_match('/\b(envian|envias|envio|mandan|delivery)\b/u', $search) && preg_match('/^\p{L}{3,}$/u', $value)) {
                $entities[] = $this->entity('DESTINATION', $token, $token['source'], $polarity);
            }
        }
        if ($classifyIntents && in_array('SIZE', array_column($entities, 'type'), true) && ! array_intersect(['PURCHASE_REQUEST', 'RESERVATION_REQUEST'], array_column($intents, 'code')) && ! in_array('VARIANT_INQUIRY', array_column($intents, 'code'), true)) {
            $intents[] = ['code' => 'VARIANT_INQUIRY', 'score' => null, 'origin' => 'rules', 'evidenceSpans' => array_values(array_map(fn (array $entity): array => $entity['sourceSpan'], array_filter($entities, fn (array $entity): bool => $entity['type'] === 'SIZE')))];
        }
        foreach ($this->ruleSpans('/\b(contra entrega|contraentrega)\b/u', $normalized['tokens']) as $span) {
            $entities[] = $this->entity('PAYMENT_METHOD', ['source' => mb_substr($text, $span[0], $span[1] - $span[0]), 'span' => $span], 'contra_entrega', 'positive');
        }
        foreach ($money[0] as $index => [$source, $offset]) {
            $start = mb_strlen(substr($text, 0, $offset));
            $entities[] = $this->entity('CURRENCY_AMOUNT', ['source' => $source, 'span' => [$start, $start + mb_strlen($source)]], ['amount' => str_replace(',', '.', $money[1][$index][0]), 'currency' => preg_match('/S\s*\/|\b(?:PEN|sol(?:es)?)\b/iu', $source) ? 'PEN' : 'USD'], 'positive');
        }
        if ($classifyIntents && $hadNegation && ! $positivePurchase) {
            $intents = array_values(array_filter($intents, fn (array $intent): bool => ! in_array($intent['code'], ['PURCHASE_REQUEST', 'PURCHASE_INTEREST'], true)));
        }
        if ($classifyIntents && $hadNegation && $positivePurchase) {
            $intents[] = ['code' => 'PRODUCT_PREFERENCE', 'score' => null, 'origin' => 'rules', 'evidenceSpans' => []];
        }
        if ($intents === []) {
            $intents[] = ['code' => 'UNKNOWN', 'score' => null, 'origin' => 'rules', 'evidenceSpans' => []];
        }
        if ($classifyIntents && preg_match('/\b(no|nunca) (?:(?:he|hemos|esta) )?(pague|pagado|deposite|transferi|yapee)\b/u', $search)) {
            $intents = array_values(array_filter($intents, fn (array $intent): bool => $intent['code'] !== 'PAYMENT_CLAIM'));
            if ($intents === []) {
                $intents[] = ['code' => 'UNKNOWN', 'score' => null, 'origin' => 'rules', 'evidenceSpans' => []];
            }
        }
        $intents = array_values(array_reduce($intents, function (array $unique, array $intent): array {
            $unique[$intent['code']] = $intent;

            return $unique;
        }, []));
        $codes = array_column($intents, 'code');
        $productRelevant = array_intersect($codes, ['PRICE_INQUIRY', 'AVAILABILITY_INQUIRY', 'VARIANT_INQUIRY', 'PRODUCT_DETAILS', 'PURCHASE_REQUEST', 'PURCHASE_INTEREST', 'RESERVATION_REQUEST', 'SHOW_PRODUCT', 'SHOW_AGAIN', 'PRODUCT_COMPARISON', 'PRODUCT_PREFERENCE', 'PRODUCT_REJECTION']) !== [] || array_intersect(['PRODUCT_CODE', 'PRODUCT_CATEGORY', 'COLOR', 'SIZE'], array_column($entities, 'type')) !== [];

        return [
            'schemaVersion' => 1, 'taxonomyVersion' => config('commercial.taxonomy_version'),
            'analyzerVersion' => config('commercial.analyzer_version'), 'lexiconVersion' => $normalized['lexiconVersion'],
            'language' => 'es-PE', 'normalizedText' => $normalized['normalizedText'], 'searchText' => $search,
            'spanUnit' => 'unicode_code_points', 'tokens' => $normalized['tokens'], 'intents' => $intents, 'entities' => $entities,
            'productStatus' => $productRelevant ? 'UNRESOLVED' : 'NOT_APPLICABLE', 'productReferences' => [],
            'uncertainty' => in_array('UNKNOWN', $codes, true) ? 'uncertain' : ($productRelevant ? 'unresolved' : null),
            'reasonCodes' => $productRelevant ? ['PRODUCT_CONTEXT_MISSING'] : [],
            'action' => in_array('HUMAN_ASSISTANCE', $codes, true) || in_array('COMPLAINT', $codes, true) ? 'REQUIRE_APPROVAL' : ($productRelevant ? 'RECOMMEND' : 'OBSERVE'),
            'llm' => ['called' => false, 'reasonCode' => 'LLM_DISABLED'],
        ];
    }

    /** Explicit numeric garment variants are not order quantities. Bare numbers stay ambiguous.
     * @param  list<array{source: string, value: string, span: array{int, int}}>  $tokens
     * @return array<int, array{value: string, span: array{int, int}}>
     */
    private function numericSizes(array $tokens): array
    {
        $values = array_column($tokens, 'value');
        $sizeContext = array_intersect($values, ['zapatillas', 'zapato', 'botin', 'tacon', 'pantufla', 'talla', 'tallas', 'vestido', 'falda', 'pantalon']) !== [];
        $sizes = [];
        foreach ($tokens as $index => $token) {
            if (! preg_match('/^\d{1,2}$/', $token['value']) || (int) $token['value'] < 1 || (int) $token['value'] > 55) {
                continue;
            }
            $previous = $values[$index - 1] ?? '';
            $half = ($values[$index + 1] ?? '') === 'y' && ($values[$index + 2] ?? '') === 'medio' && (int) $token['value'] >= 15;
            $range = $sizeContext && (in_array($values[$index + 1] ?? '', ['al', 'a', '-'], true) && preg_match('/^\d{1,2}$/', $values[$index + 2] ?? '') || in_array($previous, ['al', 'a', '-'], true) && preg_match('/^\d{1,2}$/', $values[$index - 2] ?? ''));
            if ($half || $range || $previous === 'en' && preg_match('/\b(larga|largas|largita|corta|cortas|cortita|stretch)\b/u', implode(' ', $values)) || in_array($previous, ['talla', 'tallas', 'zapatillas', 'zapato', 'botin', 'tacon', 'pantufla', 'vestido', 'falda', 'pantalon'], true)) {
                $sizes[$index] = ['value' => $token['value'].($half ? '.5' : ''), 'span' => [$token['span'][0], $half ? $tokens[$index + 2]['span'][1] : $token['span'][1]]];
            }
        }

        return $sizes;
    }

    /** @param array{source: string, span: array{int, int}} $token
     * @return array<string, mixed> */
    private function entity(string $type, array $token, mixed $value, string $polarity): array
    {
        return ['type' => $type, 'sourceText' => $token['source'], 'sourceSpan' => $token['span'], 'normalizedValue' => $value, 'polarity' => $polarity, 'origin' => 'explicit'];
    }

    /** @param list<array{source: string, value: string, span: array{int, int}}> $tokens
     * @return list<array{int, int}> */
    private function ruleSpans(string $pattern, array $tokens): array
    {
        $search = implode(' ', array_column($tokens, 'value'));
        preg_match_all($pattern, $search, $matches, PREG_OFFSET_CAPTURE);
        $spans = [];
        foreach ($matches[0] as [$match, $offset]) {
            $position = 0;
            $start = null;
            $end = 0;
            foreach ($tokens as $token) {
                if ($position + strlen($token['value']) > $offset && $position < $offset + strlen($match)) {
                    $start ??= $token['span'][0];
                    $end = $token['span'][1];
                }
                $position += strlen($token['value']) + 1;
            }
            if ($start !== null) {
                $spans[] = [$start, $end];
            }
        }

        return $spans;
    }
}
