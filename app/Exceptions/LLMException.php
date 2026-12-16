<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

class LLMException extends RuntimeException implements ShouldntReport
{
    public function __construct(public readonly string $classification, string $message, public readonly ?int $httpStatus = null)
    {
        parent::__construct($message);
    }
}
