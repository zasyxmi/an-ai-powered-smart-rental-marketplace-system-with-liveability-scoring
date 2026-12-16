<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

class GmailApiException extends RuntimeException implements ShouldntReport
{
    public function __construct(public readonly string $classification, public readonly bool $retryable = false, public readonly bool $uncertain = false)
    {
        parent::__construct('Gmail reminder operation unavailable ['.$classification.'].');
    }
}
