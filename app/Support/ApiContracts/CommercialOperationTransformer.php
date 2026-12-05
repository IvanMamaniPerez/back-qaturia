<?php

namespace App\Support\ApiContracts;

use App\Services\CommercialActionPolicy;
use App\Services\CommercialIntentJourney;
use App\Services\CommercialInterpreter;
use App\Services\CommercialOpportunityProjector;
use Dedoc\Scramble\Contracts\OperationTransformer;
use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\BooleanType;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\Generator\Types\NullType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type;
use Dedoc\Scramble\Support\Generator\TypeTransformer;
use Dedoc\Scramble\Support\RouteInfo;

class CommercialOperationTransformer implements OperationTransformer
{
    public function __construct(private TypeTransformer $types) {}

    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $name = $routeInfo->route->getName() ?? '';
        if (! str_starts_with($name, 'live.v1.commercial.')) {
            return;
        }
        $components = $this->types->getComponents();
        foreach ($components->schemas as $schemaName => $resultSchema) {
            if (str_ends_with($schemaName, 'StoreCommercialEvidenceResultRequest') && $resultSchema instanceof Schema && $resultSchema->type instanceof ObjectType) {
                $strictResult = new CommercialEvidenceResultType;
                $strictResult->properties = $resultSchema->type->properties;
                $strictResult->required = $resultSchema->type->required;
                $components->addSchema($schemaName, Schema::fromType($strictResult));
            }
        }
        $span = (new ArrayType)->setItems(new IntegerType)->setMin(2)->setMax(2);
        $intent = $components->addSchema('CommercialIntentPrediction', Schema::fromType($this->object([
            'code' => (new StringType)->enum(CommercialInterpreter::INTENTS), 'score' => new NullType,
            'origin' => $this->enum(['rules', 'human']), 'evidenceSpans' => $this->array($span),
        ])));
        $money = $this->object(['amount' => new StringType, 'currency' => $this->enum(['PEN', 'USD'])]);
        $entity = $components->addSchema('CommercialEntityMention', Schema::fromType($this->object([
            'type' => $this->enum(CommercialInterpreter::ENTITY_TYPES), 'sourceText' => new StringType,
            'sourceSpan' => $span, 'normalizedValue' => (new AnyOf)->setItems([new StringType, new IntegerType, $money, new NullType]),
            'polarity' => $this->enum(['positive', 'negative', 'neutral']), 'origin' => $this->enum(['explicit', 'inferred', 'catalog', 'human']),
        ])));
        $reference = $components->addSchema('CommercialProductReference', Schema::fromType($this->object([
            'productId' => new StringType, 'variationId' => (new StringType)->nullable(true),
            'status' => $this->enum(CommercialInterpreter::PRODUCT_STATES), 'origin' => $this->enum(['catalog', 'inferred', 'human']),
            'match' => $this->enum(['exact_code', 'exact_alias', 'lexical_candidate', 'same_author_prior_event', 'human_review']),
            'polarity' => $this->enum(['positive', 'negative']), 'contextEventId' => (new StringType)->format('uuid'),
        ], ['contextEventId'])));
        $evidenceDecision = $components->addSchema('CommercialEvidenceDecision', Schema::fromType($this->object([
            'decision' => $this->enum(['evidence_not_needed', 'evidence_requested', 'media_unavailable']),
            'status' => $this->enum(['not_needed', 'pending', 'unavailable', 'disabled', 'expired']),
            'reasonCode' => new StringType, 'policyVersion' => new StringType, 'requestId' => (new StringType)->format('uuid'),
        ], ['requestId'])));
        $interpretation = $components->addSchema('CommercialInterpretation', Schema::fromType($this->object([
            'schemaVersion' => (new IntegerType)->enum([1]), 'taxonomyVersion' => new StringType,
            'analyzerVersion' => new StringType, 'lexiconVersion' => new StringType, 'language' => $this->enum(['es-PE']),
            'normalizedText' => new StringType, 'searchText' => new StringType, 'spanUnit' => $this->enum(['unicode_code_points']),
            'tokens' => $this->array($this->object(['source' => new StringType, 'value' => new StringType, 'span' => $span])),
            'intents' => $this->array($intent), 'entities' => $this->array($entity),
            'productStatus' => $this->enum(CommercialInterpreter::PRODUCT_STATES), 'productReferences' => $this->array($reference),
            'uncertainty' => $this->enum(['uncertain', 'unresolved', 'conflicting'])->nullable(true),
            'reasonCodes' => $this->array(new StringType), 'action' => $this->enum(['OBSERVE', 'RECOMMEND', 'DRAFT_RESPONSE', 'REQUIRE_APPROVAL', 'ABSTAIN', ...array_keys(CommercialActionPolicy::RULES)]),
            'actionCategory' => $this->enum(CommercialActionPolicy::CATEGORIES)->nullable(true),
            'objectionCodes' => $this->array($this->enum(CommercialActionPolicy::OBJECTIONS)),
            'intentStage' => $this->enum(CommercialIntentJourney::STAGES)->nullable(true),
            'llm' => $this->object(['called' => (new BooleanType)->enum([false]), 'reasonCode' => new StringType]),
            'evidence' => $evidenceDecision, 'catalogRevision' => new StringType, 'cacheStatus' => $this->enum(['cache_hit_exact', 'cache_miss']),
        ], ['catalogRevision', 'cacheStatus', 'actionCategory', 'objectionCodes', 'intentStage'])));
        $analysis = $components->addSchema('CommercialAnalysisResource', Schema::fromType($this->object([
            'id' => (new StringType)->format('uuid'), 'liveSessionId' => (new StringType)->format('uuid'),
            'sourceEventId' => (new StringType)->format('uuid'), 'analyzerVersion' => new StringType,
            'revision' => new IntegerType, 'active' => new BooleanType, 'status' => $this->enum(['queued', 'processing', 'completed', 'failed']),
            'interpretation' => (new AnyOf)->setItems([$interpretation, new NullType]), 'failureCode' => (new StringType)->nullable(true),
            'durationMs' => (new IntegerType)->nullable(true), 'createdAt' => (new StringType)->format('date-time'), 'updatedAt' => (new StringType)->format('date-time'),
        ])));
        $result = $this->object([
            'connectorInstanceId' => (new StringType)->format('uuid'), 'connectionEpoch' => (new StringType)->format('uuid'),
            'streamGeneration' => (new StringType)->format('uuid'),
            'status' => $this->enum(['uploaded', 'captured_local', 'not_needed', 'unavailable', 'disabled', 'expired', 'failed', 'canceled']),
            'reasonCode' => (new StringType)->nullable(true), 'evidenceId' => (new StringType)->format('uuid')->nullable(true),
            'sha256' => (new StringType)->nullable(true), 'width' => (new IntegerType)->nullable(true), 'height' => (new IntegerType)->nullable(true),
            'offsetMs' => (new IntegerType)->nullable(true), 'timingQuality' => $this->enum(['exact', 'estimated', 'unmapped'])->nullable(true),
            'localHandle' => (new StringType)->format('uuid')->nullable(true),
        ], ['reasonCode', 'evidenceId', 'sha256', 'width', 'height', 'offsetMs', 'timingQuality', 'localHandle']);
        $frame = $components->addSchema('CommercialEvidenceFrame', Schema::fromType($this->object([
            'position' => $this->enum(['start', 'middle', 'end']), 'offsetMs' => new IntegerType,
            'timingQuality' => $this->enum(['exact', 'estimated']), 'imageId' => (new StringType)->format('uuid'),
            'sourceSha256' => new StringType, 'sha256' => new StringType, 'mimeType' => $this->enum(['image/jpeg', 'image/png', 'image/webp']),
            'width' => new IntegerType, 'height' => new IntegerType, 'bytes' => new IntegerType, 'available' => new BooleanType,
            'capturedAt' => (new StringType)->format('date-time'), 'expiresAt' => (new StringType)->format('date-time'), 'contentPath' => new StringType,
        ])));
        $command = $components->addSchema('CommercialEvidenceResource', Schema::fromType($this->object([
            'requestId' => (new StringType)->format('uuid'), 'liveSessionId' => (new StringType)->format('uuid'),
            'sourceEventId' => (new StringType)->format('uuid'), 'connectorInstanceId' => (new StringType)->format('uuid'),
            'connectionEpoch' => (new StringType)->format('uuid'), 'streamGeneration' => (new StringType)->format('uuid'),
            'capturePolicyVersion' => new StringType, 'reasonCode' => new StringType,
            'status' => $this->enum(['pending', 'delivered', 'acknowledged', 'uploaded', 'captured_local', 'not_needed', 'unavailable', 'disabled', 'expired', 'failed', 'canceled']),
            'target' => $this->object(['anchorType' => $this->enum(['comment_observed_at']), 'anchorAt' => (new StringType)->format('date-time'),
                'relativeStartMs' => new IntegerType, 'relativeEndMs' => new IntegerType, 'alignmentQuality' => $this->enum(['estimated'])]),
            'capture' => (new AnyOf)->setItems([$this->array($this->object(['position' => $this->enum(['start', 'middle', 'end']), 'offsetMs' => new IntegerType])), new NullType]),
            'images' => $this->array($frame),
            'storagePolicy' => $this->enum(['private_upload', 'local_only']), 'expiresAt' => (new StringType)->format('date-time'),
            'result' => (new AnyOf)->setItems([$result, new NullType]),
        ])));
        $success = match ($name) {
            'live.v1.commercial.recommendations.index' => $this->copilotSnapshot(),
            'live.v1.commercial.recommendations.decisions.store' => $this->object(['data' => $this->object([
                'id' => (new StringType)->format('uuid'), 'key' => new StringType, 'evidenceVersion' => new StringType,
                'decision' => $this->enum(['attended', 'snoozed', 'dismissed']),
                'decidedAt' => (new StringType)->format('date-time'), 'untilAt' => (new StringType)->format('date-time'),
            ])]),
            'live.v1.commercial.analyses.index' => $this->page($analysis),
            'live.v1.commercial.evidence.index' => $this->page($command),
            'live.v1.commercial.analyses.feedback' => $this->object(['data' => $analysis]),
            'live.v1.commercial.evidence.ack', 'live.v1.commercial.evidence.result' => $this->object(['data' => $command]),
            'live.v1.commercial.images.prepare' => $this->object(['uploadRequired' => new BooleanType, 'uploadToken' => (new StringType)->nullable(true), 'evidence' => $command]),
            'live.v1.commercial.images.store' => $this->object(['reused' => new BooleanType, 'evidence' => $command]),
            'live.v1.commercial.images.show' => (new StringType)->format('binary'),
            'live.v1.commercial.capabilities.update' => $this->object(['connectorInstanceId' => (new StringType)->format('uuid'), 'expiresAt' => (new StringType)->format('date-time')]),
            'live.v1.commercial.config' => $this->object(['analysisEnabled' => new BooleanType, 'evidenceEnabled' => new BooleanType, 'uploadEnabled' => new BooleanType, 'storagePolicy' => $this->enum(['private_upload']),
                'imageMaxBytes' => new IntegerType, 'imageMimeTypes' => $this->array($this->enum(['image/jpeg', 'image/png', 'image/webp'])), 'shortWindowThresholdMs' => new IntegerType, 'schemaVersion' => (new IntegerType)->enum([1]), 'taxonomyVersion' => new StringType]),
            default => $this->object([
                'analysisStates' => $this->array($this->object(['status' => $this->enum(['queued', 'processing', 'completed', 'failed']), 'total' => new IntegerType])),
                'signals' => $this->array($this->object(['signal_key' => new StringType, 'polarity' => $this->enum(['positive', 'negative', 'neutral']), 'comments' => new IntegerType, 'authors' => new IntegerType])),
                'completedComments' => new IntegerType, 'totalComments' => new IntegerType, 'semantics' => $this->enum(['comment_signals_not_sales']),
            ]),
        };
        $operation->tags = ['LIVE Commercial'];
        $operation->responses = array_values(array_filter($operation->responses ?? [], fn ($response): bool => ! $response instanceof Response || (int) $response->code >= 400));
        if ($name === 'live.v1.commercial.images.show') {
            $operation->addResponse(Response::make(200)->setContent('image/jpeg', Schema::fromType($success))->setContent('image/png', Schema::fromType($success))->setContent('image/webp', Schema::fromType($success)));
        } else {
            $operation->addResponse(Response::make(200)->setContent('application/json', Schema::fromType($success)));
        }
        foreach ([404 => 'Resource hidden outside the authorized business, session or device.', 409 => 'Closed request, generation, revision or idempotency conflict.', 422 => str_starts_with($name, 'live.v1.commercial.images.') ? 'Validation failed. JPEG, PNG and WebP uploads only; URLs, video and local paths are forbidden.' : 'Validation failed. Arbitrary image bytes, URLs and local paths are forbidden.'] as $code => $description) {
            if (! collect($operation->responses)->contains(fn ($response): bool => $response instanceof Response && (int) $response->code === $code)) {
                $operation->addResponse(Response::make($code)->setDescription($description)->setContent('application/json', Schema::fromType($this->object(['message' => new StringType]))));
            }
        }
    }

    private function copilotSnapshot(): ObjectType
    {
        $product = $this->object([
            'productId' => new StringType, 'variationId' => (new StringType)->nullable(true),
            'productName' => new StringType, 'variationName' => (new StringType)->nullable(true),
        ]);
        $attributes = $this->array($this->object(['type' => $this->enum(['PRODUCT_CATEGORY', 'COLOR', 'SIZE']), 'value' => new StringType]));
        $recommendation = $this->object([
            'key' => new StringType, 'evidenceVersion' => new StringType,
            'action' => $this->enum([...array_keys(CommercialOpportunityProjector::RULES), 'EXPLAIN_PURCHASE_PROCESS', 'EXPLAIN_DETAILS']), 'title' => new StringType,
            'category' => $this->enum(CommercialActionPolicy::CATEGORIES), 'reason' => new StringType, 'nextStep' => new StringType,
            'priority' => new IntegerType, 'priorityScore' => new IntegerType, 'requestedAttributes' => $attributes,
            'objectionCodes' => $this->array($this->enum(CommercialActionPolicy::OBJECTIONS)),
            'intentStages' => $this->array($this->object(['stage' => $this->enum(CommercialIntentJourney::STAGES), 'authors' => new IntegerType])),
            'advancedAuthors' => new IntegerType, 'stageTransitions' => $this->array($this->object(['from' => $this->enum(CommercialIntentJourney::STAGES), 'to' => $this->enum(CommercialIntentJourney::STAGES), 'authors' => new IntegerType])), 'product' => (new AnyOf)->setItems([$product, new NullType]),
            'productAssociation' => $this->enum(['unresolved_or_not_applicable', 'confirmed_catalog_reference']),
            'comments' => new IntegerType, 'authors' => new IntegerType,
            'intentCodes' => $this->array($this->enum(CommercialInterpreter::INTENTS)),
            'firstObservedAt' => (new StringType)->format('date-time'), 'lastObservedAt' => (new StringType)->format('date-time'),
        ]);

        return $this->object([
            'status' => $this->enum(['ready', 'disabled', 'inactive', 'insufficient_coverage']),
            'generatedAt' => (new StringType)->format('date-time'), 'windowStart' => (new StringType)->format('date-time'),
            'windowEnd' => (new StringType)->format('date-time'), 'observedComments' => new IntegerType,
            'opportunityCount' => new IntegerType, 'recommendations' => $this->array($recommendation),
            'demand' => $this->array($this->object([
                'product' => (new AnyOf)->setItems([$product, new NullType]),
                'requestedAttributes' => $attributes,
                'productAssociation' => $this->enum(['unresolved_or_not_applicable', 'confirmed_catalog_reference']),
                'comments' => new IntegerType, 'authors' => new IntegerType, 'purchaseIntentAuthors' => new IntegerType,
                'intentCodes' => $this->array($this->enum(CommercialInterpreter::INTENTS)),
            ])),
            'semantics' => $this->enum(['comment_signals_not_sales']), 'canDecide' => new BooleanType,
        ]);
    }

    /** @param array<string, Type> $fields
     * @param list<string> $optional */
    private function object(array $fields, array $optional = []): ObjectType
    {
        $object = new ObjectType;
        foreach ($fields as $name => $type) {
            $object->addProperty($name, $type);
        }

        return $object->setRequired(array_values(array_diff(array_keys($fields), $optional)));
    }

    private function array(Type $items): ArrayType
    {
        return (new ArrayType)->setItems($items);
    }

    /** @param list<string> $values */
    private function enum(array $values): StringType
    {
        return (new StringType)->enum($values);
    }

    private function page(Type $item): ObjectType
    {
        return $this->object(['data' => $this->array($item), 'nextCursor' => (new StringType)->nullable(true), 'hasMore' => new BooleanType]);
    }
}
