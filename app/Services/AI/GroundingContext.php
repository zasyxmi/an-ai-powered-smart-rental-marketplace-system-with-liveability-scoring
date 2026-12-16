<?php

namespace App\Services\AI;

final readonly class GroundingContext
{
    /**
     * The provider content is intentionally private and has no automatic JSON serialization.
     *
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>  $diagnostic
     */
    public function __construct(#[\SensitiveParameter] private array $content, private array $diagnostic) {}

    /**
     * Request-scoped, restricted Google content for a future compliant presentation layer.
     *
     * @return array<string, mixed>
     */
    public function restrictedContent(): array
    {
        return $this->content;
    }

    /**
     * Counts and status only: safe for the local diagnostic terminal.
     *
     * @return array<string, mixed>
     */
    public function diagnostic(): array
    {
        return $this->diagnostic;
    }

    /** @return array{status: string, llm_export_eligible: false} */
    public function forLLM(): array
    {
        return ['status' => 'withheld_google_grounding_content', 'llm_export_eligible' => false];
    }
}
