<?php

namespace App\Support\ApiContracts;

use Dedoc\Scramble\Support\Generator\Types\ObjectType;

/** The capture success fields are conditionally required by the runtime FormRequest. */
class CommercialEvidenceResultType extends ObjectType
{
    public function serializeAs31(): mixed
    {
        return $this->withCaptureRequirements(parent::serializeAs31());
    }

    public function serializeAs32(): mixed
    {
        return $this->withCaptureRequirements(parent::serializeAs32());
    }

    /** @param array<string, mixed> $schema
     * @return array<string, mixed> */
    private function withCaptureRequirements(array $schema): array
    {
        return [...$schema, 'additionalProperties' => false, 'allOf' => [[
            'if' => ['properties' => ['status' => ['const' => 'captured_local']], 'required' => ['status']],
            'then' => [
                'required' => ['evidenceId', 'sha256', 'width', 'height', 'timingQuality'],
                'properties' => [
                    'evidenceId' => ['type' => 'string', 'format' => 'uuid'],
                    'sha256' => ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$'],
                    'width' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 8192],
                    'height' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 8192],
                    'timingQuality' => ['type' => 'string', 'enum' => ['exact', 'estimated', 'unmapped']],
                ],
            ],
        ]]];
    }
}
