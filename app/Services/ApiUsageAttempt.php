<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

final class ApiUsageAttempt
{
    public ?CarbonImmutable $requestedAt = null;

    public ?int $duration = null;

    public ?int $status = null;

    public ?string $responseIssue = null;

    /** @var array<string, int|null> */
    public array $tokens = [];

    public ?string $connectionFailure = null;

    /** @param Closure(): Response $request */
    public function send(Closure $request): Response
    {
        $this->requestedAt = CarbonImmutable::now('UTC');
        $started = hrtime(true);

        try {
            $response = $request();
            $this->status = $response->status();

            return $response;
        } catch (ConnectionException $failure) {
            $this->connectionFailure = self::connectionOutcome($failure);

            throw $failure;
        } finally {
            $this->duration = (int) round((hrtime(true) - $started) / 1_000_000);
        }
    }

    public static function connectionOutcome(ConnectionException $failure): string
    {
        return str_contains($failure->getMessage(), 'cURL error 28') || str_contains(strtolower($failure->getMessage()), 'timed out')
            ? 'timeout' : 'connection_failure';
    }
}
