<?php

namespace App\Services\AI;

final readonly class RelevantContext
{
    /**
     * @param  array<string, mixed>  $marketplace
     * @param  array<string, mixed>  $exportable
     * @param  array<string, GroundingContext>  $grounding
     * @param  array<string, mixed>  $sources
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $groundingStatus
     */
    public function __construct(private QuestionAnalysis $analysis, private array $marketplace, private array $exportable, #[\SensitiveParameter] private array $grounding, private array $sources, private array $metadata, private array $groundingStatus = []) {}

    /** @return array<string, mixed> */
    public function internal(): array
    {
        return ['analysis' => $this->analysis->internal(), 'marketplace' => $this->marketplace, 'restricted_grounding' => $this->grounding, 'sources' => $this->sources, 'metadata' => $this->metadata, 'grounding_status' => $this->groundingStatus];
    }

    /**
     * No raw questions, Google summaries, source links, or unknown-provenance listing text.
     *
     * @return array<string, mixed>
     */
    public function forLLM(): array
    {
        return ['property_id' => $this->metadata['property_id'], 'marketplace' => $this->exportable, 'user_question_exported' => false, 'google_grounding_exported' => false];
    }

    /** @return array<string, mixed> */
    public function diagnostic(): array
    {
        return ['analysis' => $this->analysis->safeMetadata(), 'marketplace' => $this->exportable, 'metadata' => $this->metadata, 'grounding_status' => $this->groundingStatus];
    }
}
