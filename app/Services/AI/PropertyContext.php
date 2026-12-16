<?php

namespace App\Services\AI;

final readonly class PropertyContext
{
    /**
     * @param  array<string, mixed>  $internal
     * @param  array<string, mixed>  $exportable
     */
    public function __construct(private array $internal, private array $exportable) {}

    /** @return array<string, mixed> */
    public function internal(): array
    {
        return $this->internal;
    }

    /**
     * Explicit export only; this object deliberately has no automatic model/JSON serialization.
     *
     * @return array<string, mixed>
     */
    public function forLLM(): array
    {
        return $this->exportable;
    }
}
