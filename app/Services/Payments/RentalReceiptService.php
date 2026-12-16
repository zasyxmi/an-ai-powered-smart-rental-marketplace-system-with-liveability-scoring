<?php

namespace App\Services\Payments;

use App\Exceptions\RentalReceiptException;
use Barryvdh\DomPDF\PDF;
use Throwable;

class RentalReceiptService
{
    public function __construct(private ReceiptDataService $data) {}

    /**
     * Returns private, in-memory PDF bytes. Caller authorization is required before delivery.
     * The input is an internal payment transaction ID, never HTML, a URL or a file path.
     * Filename: RCP-{complete immutable ULID}.pdf. No issuance/storage record is written.
     *
     * @throws RentalReceiptException Safe classifications: not_eligible, inconsistent_payment,
     *                                missing_rental_information, snapshot_integrity_failure, rendering_failed.
     */
    public function generate(int $transactionId): GeneratedRentalReceipt
    {
        $receipt = $this->data->prepare($transactionId);
        try {
            /** @var PDF $pdf */
            $pdf = app('dompdf.wrapper');
            $pdf->setOptions($this->renderingOptions())->setPaper('a4', 'portrait');
            $content = $pdf->loadView('pdf.rental-receipt', ['receipt' => $receipt])->output();
            if (! str_starts_with($content, '%PDF-') || strlen($content) < 100) {
                throw new RentalReceiptException('rendering_failed');
            }

            return new GeneratedRentalReceipt($receipt['reference'], $receipt['reference'].'.pdf', $content);
        } catch (Throwable) {
            throw new RentalReceiptException('rendering_failed');
        }
    }

    /** @return array<string, mixed> */
    public function renderingOptions(): array
    {
        return ['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false,
            'allowedProtocols' => [], 'allowedRemoteHosts' => [], 'chroot' => [resource_path('views/pdf')],
            'defaultFont' => 'DejaVu Sans', 'isFontSubsettingEnabled' => true];
    }
}
