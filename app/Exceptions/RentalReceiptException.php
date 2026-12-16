<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ShouldntReport;
use RuntimeException;

class RentalReceiptException extends RuntimeException implements ShouldntReport
{
    public function __construct(public readonly string $classification)
    {
        parent::__construct('A reliable rental payment receipt could not be generated. ['.$classification.']');
    }
}
