<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

class PaymentTransactionException extends RuntimeException implements ShouldntReport
{
    public function __construct(public readonly string $classification)
    {
        parent::__construct('The local payment attempt could not be initialized. ['.$classification.']');
    }
}
