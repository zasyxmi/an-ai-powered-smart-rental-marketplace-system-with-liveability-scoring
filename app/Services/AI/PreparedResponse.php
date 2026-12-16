<?php

namespace App\Services\AI;

final readonly class PreparedResponse
{
    /**
     * @param  list<array{role: string, content: string}>  $messages
     * @param  array<string, mixed>  $metadata
     * @param  list<array<string, mixed>>  $sources
     * @param  array<string, GroundingContext>  $google
     */
    public function __construct(private array $messages, private array $metadata, private array $sources, #[\SensitiveParameter] private array $google) {}

    /**
     * Explicit generation boundary: never pass the whole preparation object to an LLM.
     *
     * @return list<array{role: string, content: string}>
     */
    public function messagesForLLM(): array
    {
        return $this->messages;
    }

    /** @return array<string, mixed> */
    public function metadata(): array
    {
        return $this->metadata;
    }

    /**
     * Request-scoped provider summaries, citations and attribution remain intact.
     *
     * @return array<string, GroundingContext>
     */
    public function restrictedGrounding(): array
    {
        return $this->google;
    }

    /**
     * Safe diagnostic data deliberately excludes Google content and raw questions.
     *
     * @return array<string, mixed>
     */
    public function diagnostic(): array
    {
        return ['metadata' => $this->metadata, 'messages' => $this->messages, 'supporting_sources' => $this->sources];
    }
}
