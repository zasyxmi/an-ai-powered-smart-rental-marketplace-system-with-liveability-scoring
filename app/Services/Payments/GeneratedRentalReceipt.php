<?php

namespace App\Services\Payments;

final readonly class GeneratedRentalReceipt
{
    public function __construct(public string $reference, public string $filename, public string $content) {}
}
