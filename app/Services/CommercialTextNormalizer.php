<?php

namespace App\Services;

use Normalizer;

class CommercialTextNormalizer
{
    /** @return array{originalText: string, normalizedText: string, searchText: string, tokens: list<array{source: string, value: string, span: array{int, int}}>, lexiconVersion: string} */
    public function normalize(string $text, ?string $businessId = null): array
    {
        $lexicon = array_replace(config('commercial.lexicon'), config('commercial.business_overrides.'.$businessId.'.lexicon', []));
        preg_match_all('/[\p{L}\p{M}\p{N}]+(?:[-_][\p{L}\p{M}\p{N}]+)*|[^\s]/u', $text, $matches, PREG_OFFSET_CAPTURE);
        $tokens = [];
        foreach ($matches[0] as [$source, $byteOffset]) {
            $value = $this->fold($source);
            $protected = preg_match('/\d|[-_]/u', $source) === 1;
            $start = mb_strlen(substr($text, 0, $byteOffset));
            $tokens[] = ['source' => $source, 'value' => $protected ? $value : ($lexicon[$value] ?? $value), 'span' => [$start, $start + mb_strlen($source)]];
        }

        return [
            'originalText' => $text,
            'normalizedText' => Normalizer::normalize(preg_replace('/\s+/u', ' ', trim($text)), Normalizer::FORM_C),
            'searchText' => implode(' ', array_column($tokens, 'value')),
            'tokens' => $tokens,
            'lexiconVersion' => config('commercial.lexicon_version'),
        ];
    }

    public function fold(string $text): string
    {
        return strtr(mb_strtolower(Normalizer::normalize($text, Normalizer::FORM_C)), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
    }
}
