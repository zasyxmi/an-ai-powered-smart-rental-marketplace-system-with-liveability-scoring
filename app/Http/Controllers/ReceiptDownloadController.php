<?php

namespace App\Http\Controllers;

use App\Exceptions\RentalReceiptException;
use App\Services\Payments\ReceiptAccessService;
use App\Services\Payments\RentalReceiptService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\HeaderUtils;

class ReceiptDownloadController extends Controller
{
    private const PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store, no-cache, max-age=0, must-revalidate',
        'Pragma' => 'no-cache', 'Expires' => '0', 'X-Content-Type-Options' => 'nosniff', 'Cross-Origin-Resource-Policy' => 'same-origin'];

    public function __invoke(Request $request, string $transaction, ReceiptAccessService $access, RentalReceiptService $receipts): Response
    {
        $transactionId = filter_var($transaction, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($transactionId === false) {
            return response('Receipt not found.', 404, self::PRIVATE_HEADERS);
        }
        $authorized = $access->findAuthorized($request->user(), $transactionId);
        if (! $authorized) {
            return response('Receipt not found.', 404, self::PRIVATE_HEADERS);
        }
        try {
            $document = $receipts->generate($authorized->id);
            if (preg_match('/\ARCP-[0-9A-HJKMNP-TV-Z]{26}\z/', $document->reference) !== 1) {
                throw new RentalReceiptException('rendering_failed');
            }
        } catch (RentalReceiptException $exception) {
            $renderingFailed = $exception->classification === 'rendering_failed';

            return response($renderingFailed ? 'The receipt is temporarily unavailable. Please try again later.'
                : 'A verified receipt is not available for this payment.', $renderingFailed ? 503 : 409, self::PRIVATE_HEADERS);
        }
        $filename = 'SmartRental-Receipt-'.$document->reference.'.pdf';

        return response($document->content, 200, self::PRIVATE_HEADERS + ['Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $filename)]);
    }
}
