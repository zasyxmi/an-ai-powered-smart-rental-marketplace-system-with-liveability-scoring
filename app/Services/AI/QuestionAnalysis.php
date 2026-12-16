<?php

namespace App\Services\AI;

final readonly class QuestionAnalysis
{
    /** @param array<string, mixed> $data */
    public function __construct(#[\SensitiveParameter] private array $data) {}

    /**
     * Untrusted question text is for internal analysis only.
     *
     * @return array<string, mixed>
     */
    public function internal(): array
    {
        return $this->data;
    }

    /** @return array<string, mixed> */
    public function safeMetadata(): array
    {
        return array_diff_key($this->data, ['normalized_question' => true]);
    }
}
