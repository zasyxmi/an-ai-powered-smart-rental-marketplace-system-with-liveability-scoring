<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Services\GooglePlacesService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GooglePlacesServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['google-maps.server_key' => 'test-server-key']);
        Http::preventStrayRequests();
    }

    private function property(): Property
    {
        return new Property(['latitude' => '3.0724000', 'longitude' => '101.4884000']);
    }

    public function test_detects_deduplicates_and_maps_each_category_with_exact_parameters(): void
    {
        $expected = [
            'transportation' => ['bus_stop', 'bus_station', 'train_station', 'subway_station', 'transit_station'],
            'healthcare' => ['hospital', 'medical_clinic', 'pharmacy'],
            'education' => ['school', 'primary_school', 'secondary_school', 'university'],
            'shopping' => ['supermarket', 'convenience_store', 'shopping_mall'],
            'safety' => ['police', 'fire_station'],
        ];
        Http::fake([GooglePlacesService::ENDPOINT => function (Request $request) {
            $place = ['id' => 'same-id', 'displayName' => ['text' => 'Fresh facility'], 'formattedAddress' => 'Shah Alam',
                'location' => ['latitude' => 3.07, 'longitude' => 101.49], 'types' => [$request['includedTypes'][0]]];

            return Http::response(['places' => [$place, $place]]);
        }]);

        $result = app(GooglePlacesService::class)->searchNearby($this->property());

        $this->assertSame(array_keys($expected), array_keys($result));
        foreach ($expected as $category => $types) {
            $this->assertSame('success', $result[$category]['status']);
            $this->assertCount(1, $result[$category]['places']);
            $this->assertSame(3.07, $result[$category]['places'][0]['latitude']);
            $this->assertSame(101.49, $result[$category]['places'][0]['longitude']);
            Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
                && $request->url() === 'https://places.googleapis.com/v1/places:searchNearby'
                && $request->hasHeader('X-Goog-Api-Key', 'test-server-key')
                && $request->hasHeader('X-Goog-FieldMask', 'places.id,places.displayName,places.formattedAddress,places.location,places.types')
                && $request->hasHeader('Content-Type', 'application/json')
                && $request->data() === ['includedTypes' => $types, 'maxResultCount' => 10,
                    'rankPreference' => 'DISTANCE', 'languageCode' => 'en', 'regionCode' => 'MY',
                    'locationRestriction' => ['circle' => ['center' => ['latitude' => 3.0724, 'longitude' => 101.4884], 'radius' => 5000.0]]]);
        }
        Http::assertSentCount(5);
    }

    public function test_uses_configured_radius_and_limits_results_per_category(): void
    {
        config(['google-maps.nearby.radius' => 1500, 'google-maps.nearby.max_results' => 2]);
        Http::fake([GooglePlacesService::ENDPOINT => function (Request $request) {
            return Http::response(['places' => array_map(fn (int $id): array => [
                'id' => 'id-'.$id, 'types' => [$request['includedTypes'][0]],
            ], range(1, 4))]);
        }]);

        $results = app(GooglePlacesService::class)->searchNearby($this->property());

        $this->assertCount(2, $results['shopping']['places']);
        Http::assertSent(fn (Request $request): bool => $request['maxResultCount'] === 2
            && $request['locationRestriction']['circle']['radius'] === 1500.0);
    }

    public function test_empty_results_are_successful(): void
    {
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}', 200, ['Content-Type' => 'application/json'])]);

        $result = app(GooglePlacesService::class)->searchNearby($this->property());

        foreach ($result as $category) {
            $this->assertSame(['status' => 'success', 'error' => null, 'places' => []], $category);
        }
        Http::assertSentCount(5);
    }

    public static function failures(): array
    {
        return ['invalid request' => [400, 'rejected'], 'unauthenticated' => [401, 'denied'],
            'permission' => [403, 'denied'], 'quota' => [429, 'quota'], 'server' => [503, 'unavailable']];
    }

    #[DataProvider('failures')]
    public function test_returns_safe_category_errors_and_logs_no_credentials(int $status, string $message): void
    {
        Http::fake([GooglePlacesService::ENDPOINT => Http::response(['error' => ['message' => 'test-server-key secret upstream details']], $status)]);
        Log::spy();

        $result = app(GooglePlacesService::class)->searchNearby($this->property());

        $this->assertSame('failed', $result['safety']['status']);
        $this->assertStringContainsString($message, $result['safety']['error']);
        $this->assertStringNotContainsString('test-server-key', json_encode($result));
        Log::shouldHaveReceived('warning')->times(5)->with('Nearby facility category search failed.',
            \Mockery::on(fn (array $context): bool => array_keys($context) === ['category', 'status'] && $context['status'] === $status));
        Http::assertSentCount(5);
    }

    public function test_timeout_does_not_hide_successful_categories(): void
    {
        Http::fake([GooglePlacesService::ENDPOINT => function (Request $request) {
            return in_array('hospital', $request['includedTypes'], true)
                ? Http::failedConnection()($request) : Http::response('{}', 200, ['Content-Type' => 'application/json']);
        }]);

        $result = app(GooglePlacesService::class)->searchNearby($this->property());

        $this->assertSame('failed', $result['healthcare']['status']);
        $this->assertStringContainsString('timed out', $result['healthcare']['error']);
        $this->assertSame('success', $result['transportation']['status']);
    }

    public function test_missing_key_prevents_http_requests(): void
    {
        config(['google-maps.server_key' => '']);
        Http::fake([GooglePlacesService::ENDPOINT => Http::response()]);
        try {
            app(GooglePlacesService::class)->searchNearby($this->property());
            $this->fail('Expected configuration validation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('facilities', $exception->errors());
        }
        Http::assertNothingSent();
    }

    public static function invalidCoordinates(): array
    {
        return ['missing latitude' => [null, 101], 'missing longitude' => [3, null],
            'latitude above range' => [91, 101], 'longitude above range' => [3, 181],
            'latitude below range' => [-91, 101], 'longitude below range' => [3, -181]];
    }

    #[DataProvider('invalidCoordinates')]
    public function test_invalid_coordinates_prevent_http_requests(?float $latitude, ?float $longitude): void
    {
        Http::fake([GooglePlacesService::ENDPOINT => Http::response()]);
        try {
            app(GooglePlacesService::class)->searchNearby(new Property(compact('latitude', 'longitude')));
            $this->fail('Expected coordinate validation.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
        Http::assertNothingSent();
    }

    public function test_malformed_response_is_a_failure(): void
    {
        Http::fake([GooglePlacesService::ENDPOINT => Http::response(['places' => [['displayName' => ['text' => 'Missing ID']]]])]);

        $result = app(GooglePlacesService::class)->searchNearby($this->property());

        $this->assertSame('failed', $result['shopping']['status']);
        Http::assertSentCount(5);
    }

    public function test_null_places_is_a_failure_rather_than_successful_empty(): void
    {
        Http::fake([GooglePlacesService::ENDPOINT => Http::response(['places' => null])]);

        $result = app(GooglePlacesService::class)->searchNearby($this->property());

        $this->assertSame('failed', $result['shopping']['status']);
        Http::assertSentCount(5);
    }

    public function test_invalid_search_configuration_prevents_requests(): void
    {
        config(['google-maps.nearby.max_results' => 11]);
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        try {
            app(GooglePlacesService::class)->searchNearby($this->property());
            $this->fail('Expected configuration validation.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('facilities', $exception->errors());
        }
        Http::assertNothingSent();
    }
}
