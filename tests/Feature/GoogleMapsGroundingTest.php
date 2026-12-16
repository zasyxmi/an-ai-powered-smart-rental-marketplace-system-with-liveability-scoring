<?php

namespace Tests\Feature;

use App\Exceptions\GroundingException;
use App\Models\NearbyFacility;
use App\Models\Property;
use App\Models\User;
use App\Services\AI\GoogleMapsGroundingService;
use App\Services\AI\PropertyRetrievalService;
use App\Services\LiveabilityScoreService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GoogleMapsGroundingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const ENDPOINT = 'https://mapstools.googleapis.com/v1:searchText';

    private bool $configurationLoaded;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Grounding tests require isolated SQLite memory.');
        }
        $this->configurationLoaded = config()->has('google-maps-grounding.enabled');
        config(['google-maps-grounding.api_key' => 'dummy-grounding-key', 'google-maps-grounding.enabled' => true, 'google-maps-grounding.base_url' => 'https://mapstools.googleapis.com/v1', 'google-maps-grounding.timeout' => 30, 'google-maps-grounding.max_results' => 5, 'google-maps-grounding.radius_meters' => 5000, 'google-maps-grounding.region' => 'MY', 'google-maps-grounding.language' => 'en']);
        Http::preventStrayRequests();
        Mail::fake();
    }

    private function response(): array
    {
        return ['summary' => " Synthetic clinic [0].\n", 'places' => [['place' => 'places/synthetic-clinic', 'id' => 'synthetic-clinic', 'googleMapsLinks' => ['placeUrl' => 'https://maps.google.com/?cid=synthetic', 'reviewsUrl' => 'https://maps.google.com/?cid=synthetic&reviews=1'], 'attribution' => ['title' => 'Google Maps', 'url' => 'https://maps.google.com/'], 'location' => ['latitude' => 3.1, 'longitude' => 101.5]]], 'contentToken' => 'synthetic-restricted-token'];
    }

    private function error(int $propertyId, string $category = 'healthcare', ?User $actor = null): GroundingException
    {
        try {
            app(GoogleMapsGroundingService::class)->search($propertyId, $category, $actor);
        } catch (GroundingException $exception) {
            return $exception;
        }
        $this->fail('Expected a safe grounding error.');
    }

    public function test_configuration_loads_and_one_bounded_request_uses_saved_coordinates_and_documented_rest_shape(): void
    {
        $this->assertTrue($this->configurationLoaded);
        $property = Property::factory()->create(['latitude' => '3.0724000', 'longitude' => '101.4884000', 'description' => 'DO NOT SEND LANDLORD TEXT']);
        $options = [];
        Http::fake([self::ENDPOINT => function (Request $request, array $requestOptions) use (&$options) {
            $options = $requestOptions;

            return Http::response($this->response());
        }]);
        $context = app(GoogleMapsGroundingService::class)->search($property->id, 'healthcare', User::factory()->create());
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->url() === self::ENDPOINT
            && $request->hasHeader('X-Goog-Api-Key', 'dummy-grounding-key') && $request->hasHeader('Content-Type', 'application/json')
            && ! $request->hasHeader('Authorization')
            && $request->data() === ['textQuery' => 'Clinics and hospitals near this location', 'languageCode' => 'en', 'regionCode' => 'MY', 'pageSize' => 5, 'includeExtendedDetails' => false, 'locationBias' => ['circle' => ['center' => ['latitude' => 3.0724, 'longitude' => 101.4884], 'radiusMeters' => 5000.0]]]);
        Http::assertSentCount(1);
        $this->assertSame(30, $options['timeout']);
        $this->assertSame(5, $options['connect_timeout']);
        $this->assertFalse($options['allow_redirects']);
        $this->assertTrue($options['verify']);
        $restricted = $context->restrictedContent();
        $this->assertSame($this->response()['summary'], $restricted['summary']);
        $this->assertSame($this->response()['places'], $restricted['places']);
        $this->assertSame('synthetic-restricted-token', $restricted['contentToken']);
        $this->assertSame([['marker' => '[0]', 'place_index' => 0, 'resolved' => true]], $restricted['citations']);
        $this->assertFalse($restricted['radius_is_hard_restriction']);
        $this->assertFalse($restricted['exhaustive_results']);
        $this->assertSame('available', $context->diagnostic()['status']);
        $this->assertSame(1, $context->diagnostic()['valid_source_link_count']);
        $this->assertFalse($context->diagnostic()['deepseek_request_made']);
        $this->assertSame('{}', json_encode($context));
        $this->assertStringNotContainsString('Synthetic clinic', json_encode($context->forLLM()));
    }

    public function test_language_radius_limit_and_transportation_template_are_configurable_without_five_searches(): void
    {
        $property = Property::factory()->create();
        config(['google-maps-grounding.language' => 'ms', 'google-maps-grounding.max_results' => 2, 'google-maps-grounding.radius_meters' => 3000]);
        Http::fake([self::ENDPOINT => Http::response($this->response())]);
        app(GoogleMapsGroundingService::class)->search($property->id, 'transport:metro');
        Http::assertSent(fn (Request $request): bool => $request['textQuery'] === 'LRT and MRT stations near this location' && $request['pageSize'] === 2 && $request['languageCode'] === 'ms' && $request['locationBias']['circle']['radiusMeters'] === 3000.0 && $request['includeExtendedDetails'] === false);
        Http::assertSentCount(1);
    }

    #[DataProvider('invalidSettings')]
    public function test_invalid_configuration_or_disabled_integration_cannot_make_external_requests(string $key, mixed $value, string $classification): void
    {
        config(['google-maps-grounding.'.$key => $value]);
        $this->assertSame($classification, $this->error(999999)->classification);
        Http::assertNothingSent();
    }

    public static function invalidSettings(): array
    {
        return [['enabled', false, 'disabled'], ['enabled', 'bad', 'invalid_configuration'], ['base_url', 'http://mapstools.googleapis.com/v1', 'invalid_configuration'], ['base_url', 'https://evil.example/v1', 'invalid_configuration'], ['timeout', 0, 'invalid_configuration'], ['timeout', 61, 'invalid_configuration'], ['max_results', 6, 'invalid_configuration'], ['max_results', 0, 'invalid_configuration'], ['radius_meters', 50001, 'invalid_configuration'], ['radius_meters', 0, 'invalid_configuration'], ['language', 'not-supported', 'invalid_configuration'], ['region', 'MYS', 'invalid_configuration']];
    }

    public function test_missing_key_and_header_injection_are_safe_configuration_failures(): void
    {
        $property = Property::factory()->create();
        config(['google-maps-grounding.api_key' => '']);
        $this->assertSame('missing_api_key', $this->error($property->id)->classification);
        config(['google-maps-grounding.api_key' => "bad\r\nkey"]);
        $this->assertSame('invalid_configuration', $this->error($property->id)->classification);
        Http::assertNothingSent();
    }

    #[DataProvider('restrictedProperties')]
    public function test_restricted_property_ids_and_invalid_coordinates_fail_without_requests(string $status, mixed $latitude, string $classification): void
    {
        $property = Property::factory()->create(['status' => $status, 'latitude' => $latitude]);
        $this->assertSame($classification, $this->error($property->id)->classification);
        Http::assertNothingSent();
    }

    public static function restrictedProperties(): array
    {
        return [['inactive', 3, 'property_unavailable'], ['archived', 3, 'property_unavailable'], ['full', 3, 'property_unavailable'], ['suspended', 3, 'property_unavailable'], ['active', null, 'invalid_coordinates'], ['active', 91, 'invalid_coordinates']];
    }

    public function test_missing_property_bad_category_and_unauthorized_actor_do_not_call_google(): void
    {
        $property = Property::factory()->create();
        $this->assertSame('property_unavailable', $this->error(999999)->classification);
        $this->assertSame('unsupported_category', $this->error($property->id, 'https://evil.example')->classification);
        $this->assertSame('unauthorized', $this->error($property->id, 'healthcare', $property->landlordProfile->user)->classification);
        $property->landlordProfile->user->forceFill(['account_status' => 'suspended'])->save();
        $this->assertSame('property_unavailable', $this->error($property->id)->classification);
        Http::assertNothingSent();
    }

    #[DataProvider('httpErrors')]
    public function test_http_failures_are_classified_without_provider_bodies_credentials_or_retries(int $status, ?string $reason, string $classification): void
    {
        $property = Property::factory()->create();
        Log::spy();
        Http::fake([self::ENDPOINT => Http::response(['error' => ['message' => 'SECRET RAW RESPONSE dummy-grounding-key', 'details' => [['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'reason' => $reason]]]], $status)]);
        $error = $this->error($property->id);
        $this->assertSame($classification, $error->classification);
        $this->assertSame($status, $error->httpStatus);
        $this->assertNull($error->getPrevious());
        $this->assertStringNotContainsString('dummy-grounding-key', $error->getMessage());
        $this->assertStringNotContainsString('SECRET RAW RESPONSE', $error->getMessage());
        report($error);
        Log::shouldNotHaveReceived('error');
        Http::assertSentCount(1);
    }

    public static function httpErrors(): array
    {
        return [[400, null, 'invalid_request'], [401, null, 'authentication_failure'], [402, null, 'billing_failure'], [403, null, 'permission_failure'], [403, 'SERVICE_DISABLED', 'api_not_enabled'], [403, 'API_KEY_SERVICE_BLOCKED', 'api_key_restricted'], [403, 'API_KEY_IP_ADDRESS_BLOCKED', 'api_key_restricted'], [403, 'BILLING_DISABLED', 'billing_failure'], [400, 'API_KEY_INVALID', 'authentication_failure'], [429, null, 'quota_exceeded'], [500, null, 'provider_error'], [503, null, 'provider_error'], [504, null, 'timeout'], [302, null, 'unexpected_http_status']];
    }

    #[DataProvider('invalidResponses')]
    public function test_invalid_json_or_response_shape_is_not_confused_with_empty_results(mixed $body, string $classification): void
    {
        $property = Property::factory()->create();
        Http::fake([self::ENDPOINT => Http::response($body)]);
        $this->assertSame($classification, $this->error($property->id)->classification);
        Http::assertSentCount(1);
    }

    public static function invalidResponses(): array
    {
        return [['not-json', 'invalid_json'], ['[]', 'unexpected_response'], ['null', 'unexpected_response'], [['unknown' => 'invalid'], 'unexpected_response'], [['summary' => ['wrong']], 'unexpected_response'], [['places' => 'wrong'], 'unexpected_response'], [['places' => array_fill(0, 6, [])], 'unexpected_response'], [['places' => ['wrong']], 'unexpected_response'], [['places' => [['googleMapsLinks' => ['placeUrl' => 42]]]], 'unexpected_response']];
    }

    public function test_partial_missing_summary_links_and_unresolved_citations_keep_original_place_indexes(): void
    {
        $property = Property::factory()->create();
        $body = $this->response();
        $body['summary'] = 'Synthetic second source [1] and unresolved [9].';
        $body['places'][] = $body['places'][0];
        $body['places'][0]['googleMapsLinks']['placeUrl'] = 'https://evil.example/';
        Http::fake([self::ENDPOINT => Http::response($body)]);
        $result = app(GoogleMapsGroundingService::class)->search($property->id, 'healthcare');
        $this->assertSame($body['summary'], $result->restrictedContent()['summary']);
        $this->assertSame(1, $result->restrictedContent()['citations'][0]['place_index']);
        $this->assertTrue($result->restrictedContent()['citations'][0]['resolved']);
        $this->assertFalse($result->restrictedContent()['citations'][1]['resolved']);
        $this->assertSame('partial', $result->diagnostic()['status']);
        $this->assertContains('missing_or_invalid_source_links', $result->diagnostic()['issues']);
        $this->assertSame(1, $result->diagnostic()['valid_source_link_count']);
        Http::assertSentCount(1);
    }

    #[DataProvider('partialResponses')]
    public function test_missing_response_components_have_explicit_availability_without_fabrication(string $variant, string $status, ?string $issue): void
    {
        $property = Property::factory()->create();
        $body = $this->response();
        if ($variant === 'empty') {
            $body = '{}';
        } elseif ($variant === 'summary') {
            unset($body['summary']);
        } elseif ($variant === 'links') {
            unset($body['places'][0]['googleMapsLinks']);
        } elseif ($variant === 'places') {
            unset($body['places']);
        } elseif ($variant === 'attribution') {
            unset($body['places'][0]['attribution']);
        }
        Http::fake([self::ENDPOINT => Http::response($body)]);
        $result = app(GoogleMapsGroundingService::class)->search($property->id, 'healthcare');
        $this->assertSame($status, $result->diagnostic()['status']);
        if ($issue !== null) {
            $this->assertContains($issue, $result->diagnostic()['issues']);
        }
        Http::assertSentCount(1);
    }

    public static function partialResponses(): array
    {
        return [['empty', 'no_results', null], ['summary', 'partial', 'missing_summary'], ['links', 'partial', 'missing_or_invalid_source_links'], ['places', 'partial', 'missing_associated_sources'], ['attribution', 'partial', 'missing_or_invalid_attribution']];
    }

    #[DataProvider('connections')]
    public function test_network_errors_have_safe_classifications_and_one_attempt_only(string $message, string $classification): void
    {
        $property = Property::factory()->create();
        $attempts = 0;
        Http::fake([self::ENDPOINT => function () use (&$attempts, $message) {
            $attempts++;
            throw new ConnectionException($message.' dummy-grounding-key');
        }]);
        $error = $this->error($property->id);
        $this->assertSame($classification, $error->classification);
        $this->assertStringNotContainsString('dummy-grounding-key', $error->getMessage());
        $this->assertNull($error->getPrevious());
        $this->assertSame(1, $attempts);
    }

    public static function connections(): array
    {
        return [['cURL error 28: Operation timed out', 'timeout'], ['Could not connect', 'connection_failure']];
    }

    public function test_grounding_does_not_persist_log_modify_official_data_or_enter_exportable_context(): void
    {
        $property = Property::factory()->create();
        $facility = new NearbyFacility;
        $facility->forceFill(['property_id' => $property->id, 'category' => 'healthcare', 'google_place_id' => 'existing-synthetic', 'distance_meters' => 200])->save();
        app(LiveabilityScoreService::class)->saveForProperty($property, array_fill_keys(array_keys(LiveabilityScoreService::WEIGHTS), ['status' => 'success', 'places' => []]), 5000);
        $before = $property->fresh()->getAttributes();
        $score = $property->liveabilityScoreRecord->getAttributes();
        $facilityBefore = $facility->fresh()->getAttributes();
        $exportBefore = app(PropertyRetrievalService::class)->retrieve($property->id)->forLLM();
        Log::spy();
        Cache::spy();
        Http::fake([self::ENDPOINT => Http::response($this->response())]);
        app(GoogleMapsGroundingService::class)->search($property->id, 'healthcare');
        $exportAfter = app(PropertyRetrievalService::class)->retrieve($property->id)->forLLM();
        unset($exportBefore['retrieved_at'], $exportAfter['retrieved_at']);
        $this->assertSame($exportBefore, $exportAfter);
        $this->assertSame($before, $property->fresh()->getAttributes());
        $this->assertSame($score, $property->fresh()->liveabilityScoreRecord->getAttributes());
        $this->assertSame($facilityBefore, $facility->fresh()->getAttributes());
        $this->assertDatabaseCount('nearby_facilities', 1);
        $this->assertDatabaseCount('liveability_scores', 1);
        $this->assertStringNotContainsString('synthetic-restricted-token', json_encode($exportAfter));
        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', 'log'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
        foreach (['put', 'forever', 'remember', 'rememberForever', 'set', 'add'] as $operation) {
            Cache::shouldNotHaveReceived($operation);
        }
        Http::assertSentCount(1);
    }

    public function test_local_diagnostic_success_and_failure_print_metadata_only(): void
    {
        $property = Property::factory()->create();
        $this->app['env'] = 'local';
        Http::fake([self::ENDPOINT => Http::sequence()->push($this->response())->push(['error' => ['message' => 'SECRET dummy-grounding-key']], 403)]);
        $this->assertSame(0, Artisan::call('ai:grounding-test', ['property_id' => $property->id]));
        $output = Artisan::output();
        foreach (['Summary received: yes', 'Returned places: 1', 'Valid associated Google Maps source links: 1', 'Connection successful', 'DeepSeek request made: no'] as $text) {
            $this->assertStringContainsString($text, $output);
        }
        foreach (['Synthetic clinic', 'maps.google.com', 'synthetic-restricted-token', 'dummy-grounding-key', '3.0724'] as $text) {
            $this->assertStringNotContainsString($text, $output);
        }
        $this->assertSame(1, Artisan::call('ai:grounding-test', ['property_id' => $property->id, 'category' => 'restaurants']));
        $failureOutput = Artisan::output();
        $this->assertStringContainsString('permission_failure', $failureOutput);
        $this->assertStringNotContainsString('SECRET', $failureOutput);
        $this->assertStringNotContainsString('dummy-grounding-key', $failureOutput);
        Http::assertSentCount(2);
    }

    public function test_diagnostic_is_blocked_outside_local_and_rejects_invalid_input_without_requests(): void
    {
        $property = Property::factory()->create();
        $this->assertSame(1, Artisan::call('ai:grounding-test', ['property_id' => $property->id]));
        $this->app['env'] = 'local';
        $this->assertSame(1, Artisan::call('ai:grounding-test', ['property_id' => 'invalid']));
        $this->assertSame(1, Artisan::call('ai:grounding-test', ['property_id' => 999999]));
        $this->assertSame(1, Artisan::call('ai:grounding-test', ['property_id' => $property->id, 'category' => 'unknown']));
        Http::assertNothingSent();
    }

    #[DataProvider('categories')]
    public function test_each_supported_category_uses_only_its_own_controlled_template(string $category, string $expected): void
    {
        $property = Property::factory()->create();
        Http::fake([self::ENDPOINT => Http::response($this->response())]);
        app(GoogleMapsGroundingService::class)->search($property->id, $category);
        Http::assertSent(fn (Request $request): bool => $request['textQuery'] === $expected);
        Http::assertSentCount(1);
    }

    public static function categories(): array
    {
        return [
            ['restaurants', 'Restaurants near this location'], ['transportation', 'Public transport stations and bus stops near this location'],
            ['healthcare', 'Clinics and hospitals near this location'], ['education', 'Schools and universities near this location'],
            ['shopping_malls', 'Shopping malls near this location'], ['supermarkets', 'Supermarkets near this location'],
            ['convenience_stores', 'Convenience stores near this location'], ['safety', 'Police and fire stations near this location'],
            ['petrol_stations', 'Petrol stations near this location'], ['transport:bus_stops', 'Bus stops near this location'],
            ['transport:metro', 'LRT and MRT stations near this location'], ['transport:trains', 'KTM and train stations near this location'],
            ['transport:bus_terminals', 'Bus terminals near this location'], ['transport:monorail', 'Monorail stations near this location'],
        ];
    }

    public function test_partial_diagnostic_fails_safely_and_empty_diagnostic_does_not_claim_confirmed_absence(): void
    {
        $property = Property::factory()->create();
        $this->app['env'] = 'local';
        $partial = $this->response();
        unset($partial['summary']);
        Http::fake([self::ENDPOINT => Http::sequence()->push($partial)->push('{}')]);
        $this->assertSame(1, Artisan::call('ai:grounding-test', ['property_id' => $property->id]));
        $partialOutput = Artisan::output();
        $this->assertStringContainsString('missing_summary', $partialOutput);
        $this->assertStringNotContainsString('synthetic-clinic', $partialOutput);
        $this->assertSame(0, Artisan::call('ai:grounding-test', ['property_id' => $property->id]));
        $output = Artisan::output();
        $this->assertStringContainsString('no_results', $output);
        $this->assertStringContainsString('results are not exhaustive', $output);
        Http::assertSentCount(2);
    }
}
