<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

class GroundingException extends RuntimeException implements ShouldntReport
{
    public function __construct(public readonly string $classification, string $message, public readonly ?int $httpStatus = null, public readonly bool $requestMade = false)
    {
        parent::__construct($message);
    }
}
