<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentTransactionException;
use App\Services\ApiUsageRecorder;
use App\Services\Payments\ToyyibPayCallbackService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ToyyibPayCallbackController extends Controller
{
    public function __invoke(Request $request, ToyyibPayCallbackService $callbacks): JsonResponse
    {
        $requestedAt = CarbonImmutable::now('UTC');
        $diagnostic = ['event_id' => (string) Str::uuid(), 'received_at' => now()->toIso8601String(),
            'path' => '/payments/toyyibpay/callback', 'stage' => 'received', 'hash_valid' => null,
            'transaction_found' => null, 'verification_attempted' => false, 'outcome' => 'inconclusive', 'http_status' => 503];
        try {
            if ((int) $request->header('Content-Length', 0) > 8192 || strlen($request->getContent()) > 8192 || strlen(json_encode($request->request->all(), JSON_INVALID_UTF8_SUBSTITUTE)) > 8192) {
                $diagnostic['outcome'] = 'payload_too_large';

                return $this->acknowledge('rejected', 413, $diagnostic);
            }
            if (! str_starts_with(strtolower($request->header('Content-Type', '')), 'application/x-www-form-urlencoded')
                && ! str_starts_with(strtolower($request->header('Content-Type', '')), 'multipart/form-data')) {
                $diagnostic['outcome'] = 'unsupported_content_type';

                return $this->acknowledge('rejected', 415, $diagnostic);
            }
            $diagnostic['stage'] = 'validating_callback';
            $status = $callbacks->handle($request->request->all(), static function (string $stage) use (&$diagnostic): void {
                if (! in_array($stage, ['hash_check', 'hash_validated', 'transaction_found', 'verification_started'], true)) {
                    return;
                }
                $diagnostic['stage'] = $stage;
                if ($stage === 'hash_validated') {
                    $diagnostic['hash_valid'] = true;
                }
                if ($stage === 'transaction_found') {
                    $diagnostic['transaction_found'] = true;
                }
                if ($stage === 'verification_started') {
                    $diagnostic['verification_attempted'] = true;
                }
            });
            $diagnostic['stage'] = 'completed';
            $diagnostic['outcome'] = in_array($status, ['verified', 'already_verified', 'pending', 'unavailable', 'unconfirmed', 'mismatched', 'ambiguous', 'duplicate_payment_review', 'termination_credit_review'], true) ? $status : 'inconclusive';
            $code = match ($status) {
                'verified','already_verified','pending','termination_credit_review' => 200, 'unavailable','unconfirmed' => 503, default => 409
            };

            return $this->acknowledge($code === 200 ? 'accepted' : 'verification_required', $code, $diagnostic);
        } catch (PaymentTransactionException $exception) {
            $diagnostic['outcome'] = in_array($exception->classification, ['invalid_callback', 'invalid_callback_hash', 'unknown_callback', 'callback_bill_mismatch', 'callback_unavailable', 'reconciliation_database_failure', 'verification_target_changed', 'local_obligation_mismatch', 'provider_identity_conflict'], true) ? $exception->classification : 'processing_unavailable';
            if ($exception->classification === 'invalid_callback_hash') {
                $diagnostic['hash_valid'] = false;
            }
            if ($exception->classification === 'unknown_callback') {
                $diagnostic['transaction_found'] = false;
            }
            $code = match ($exception->classification) {
                'invalid_callback' => 422, 'invalid_callback_hash' => 403, 'unknown_callback' => 404, 'callback_bill_mismatch' => 409, default => 503
            };

            return $this->acknowledge('rejected', $code, $diagnostic);
        } catch (\Throwable) {
            $diagnostic['outcome'] = 'processing_unavailable';

            return $this->acknowledge('verification_unavailable', 503, $diagnostic);
        } finally {
            ApiUsageRecorder::record('payment_callback', $diagnostic['http_status'] === 200 ? 'callback_acknowledged' : 'callback_rejected',
                $requestedAt, $diagnostic['http_status'], null);
            try {
                Log::info('payments.toyyibpay.callback', $diagnostic);
            } catch (\Throwable) {
                // Observability failure must not change a committed financial acknowledgment.
            }
        }
    }

    /** @param array<string, mixed> $diagnostic */
    private function acknowledge(string $status, int $code, array &$diagnostic): JsonResponse
    {
        $diagnostic['http_status'] = $code;

        return response()->json(['status' => $status], $code)->header('Cache-Control', 'no-store')->header('X-Callback-Diagnostic-Id', $diagnostic['event_id']);
    }
}
