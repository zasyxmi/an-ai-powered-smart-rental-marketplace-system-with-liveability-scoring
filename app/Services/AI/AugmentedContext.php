<?php

namespace App\Services\AI;

final readonly class AugmentedContext
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $metadata
     * @param  array<string, GroundingContext>  $grounding
     */
    public function __construct(private array $payload, private array $metadata, #[\SensitiveParameter] private array $grounding) {}

    /** @return array<string, mixed> */
    public function forLLM(): array
    {
        return $this->payload;
    }

    /** @return array<string, mixed> */
    public function metadata(): array
    {
        return $this->metadata;
    }

    /** @return array<string, GroundingContext> */
    public function restrictedGrounding(): array
    {
        return $this->grounding;
    }
}
