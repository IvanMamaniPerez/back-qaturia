<?php

namespace App\Services;

class CommercialEvaluationRunner
{
    public function __construct(private CommercialAnalysisService $analyses, private CommercialEvidencePolicy $evidence) {}

    /** @param array<string, mixed> $dataset
     * @return array<string, mixed> */
    public function run(array $dataset): array
    {
        $counts = [];
        $entityCounts = ['tp' => 0, 'fp' => 0, 'fn' => 0];
        $latencies = [];
        $failures = [];
        $negativeErrors = 0;
        $evidenceFalsePositives = 0;
        $abstentions = 0;
        foreach ($dataset['items'] as $item) {
            $start = hrtime(true);
            $result = $this->analyses->evaluate($item['text'], context: $item['context'] ?? []);
            $decision = $this->evidence->decide($result, $item['capability'] ?? null);
            $latencies[] = (hrtime(true) - $start) / 1000000;
            $actual = array_column($result['intents'], 'code');
            foreach (CommercialInterpreter::INTENTS as $intent) {
                $counts[$intent] ??= ['tp' => 0, 'fp' => 0, 'fn' => 0];
                $predicted = in_array($intent, $actual, true);
                $expected = in_array($intent, $item['intents'], true);
                if ($predicted || $expected) {
                    $counts[$intent][$predicted && $expected ? 'tp' : ($predicted ? 'fp' : 'fn')]++;
                }
            }
            $entityKey = fn (array $entity): string => json_encode([$entity['type'], $entity['normalizedValue'], $entity['polarity']], JSON_THROW_ON_ERROR);
            $predictedEntities = array_map($entityKey, $result['entities']);
            $expectedEntities = array_map($entityKey, $item['entities'] ?? []);
            $entityCounts['tp'] += count(array_intersect($predictedEntities, $expectedEntities));
            $entityCounts['fp'] += count(array_diff($predictedEntities, $expectedEntities));
            $entityCounts['fn'] += count(array_diff($expectedEntities, $predictedEntities));
            foreach ($item['entities'] ?? [] as $entity) {
                if ($entity['polarity'] === 'negative' && ! in_array($entityKey($entity), $predictedEntities, true)) {
                    $negativeErrors++;
                }
            }
            $evidenceFalsePositives += $decision['decision'] === 'evidence_requested' && ($item['evidenceDecision'] ?? null) !== 'evidence_requested' ? 1 : 0;
            $abstentions += $result['action'] === 'ABSTAIN' || in_array('UNKNOWN', $actual, true) ? 1 : 0;
            if (array_diff($actual, $item['intents']) || array_diff($item['intents'], $actual) || $result['productStatus'] !== $item['productStatus'] || $decision['decision'] !== $item['evidenceDecision']) {
                $failures[] = ['id' => $item['id'], 'actualIntents' => $actual, 'productStatus' => $result['productStatus'], 'evidenceDecision' => $decision['decision']];
            }
        }
        $totals = ['tp' => 0, 'fp' => 0, 'fn' => 0];
        $classes = [];
        foreach ($counts as $intent => $values) {
            $classes[$intent] = $this->metrics($values);
            foreach ($totals as $key => $value) {
                $totals[$key] += $values[$key];
            }
        }
        sort($latencies);
        $count = count($dataset['items']);
        $supported = array_filter($classes, fn (array $class): bool => $class['support'] > 0);

        return [
            'datasetVersion' => $dataset['datasetVersion'], 'reviewStatus' => $dataset['reviewStatus'], 'samples' => $count,
            'intentMicro' => $this->metrics($totals), 'intentMacroF1' => $supported ? array_sum(array_column($supported, 'f1')) / count($supported) : null,
            'perIntent' => $classes, 'entityValuePolarity' => $this->metrics($entityCounts), 'negationErrors' => $negativeErrors,
            'evidenceFalsePositives' => $evidenceFalsePositives, 'abstentionRate' => $count ? $abstentions / $count : null,
            'latencyMs' => ['p50' => $latencies[(int) floor(max(0, count($latencies) - 1) * .5)] ?? null, 'p95' => $latencies[(int) floor(max(0, count($latencies) - 1) * .95)] ?? null],
            'decisionProvider' => config('commercial.decision_provider'), 'llmCalls' => 0, 'transactionalActions' => 0, 'failures' => $failures,
            'limitations' => ['Synthetic corpus is a regression baseline, not a reviewed pilot holdout.', 'Entity metric compares type/value/polarity; spans are verified independently by tests.', 'No provider costs, production latency or visual accuracy measured.'],
        ];
    }

    /** @param array{tp: int, fp: int, fn: int} $counts
     * @return array<string, int|float> */
    private function metrics(array $counts): array
    {
        $precision = $counts['tp'] / max(1, $counts['tp'] + $counts['fp']);
        $recall = $counts['tp'] / max(1, $counts['tp'] + $counts['fn']);

        return [...$counts, 'support' => $counts['tp'] + $counts['fn'], 'precision' => $precision, 'recall' => $recall, 'f1' => $precision + $recall > 0 ? 2 * $precision * $recall / ($precision + $recall) : 0.0];
    }
}
