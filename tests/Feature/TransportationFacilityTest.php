<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\User;
use App\Services\GooglePlacesService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class TransportationFacilityTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Transportation tests require SQLite :memory:.');
        }
        config(['google-maps.server_key' => 'test-server-key']);
        Http::preventStrayRequests();
        Mail::fake();
    }

    private function place(string $id, string $type, string $name, array $modes = [], float $latitude = 3.0734): array
    {
        return ['id' => $id, 'types' => [$type], 'primaryType' => $type, 'displayName' => ['text' => $name],
            'location' => ['latitude' => $latitude, 'longitude' => 101.4884],
            'transitStation' => ['agencies' => [['lines' => array_map(fn (string $mode): array => ['vehicleType' => $mode], $modes)]]]];
    }

    private function search(Property $property): TestResponse
    {
        return $this->postJson(route('properties.nearby.detect', $property), ['categories' => ['transportation']]);
    }

    public function test_all_modes_use_five_shared_targeted_searches_with_reliable_labels_and_deduplication(): void
    {
        $property = Property::factory()->create(['liveability_score' => 80])->refresh();
        $before = $property->getAttributes();
        $this->actingAs(User::factory()->create());
        Http::fake([GooglePlacesService::ENDPOINT => function (Request $request) {
            $type = $request['includedTypes'][0];
            $places = match ($type) {
                'bus_stop' => [$this->place('bus', $type, 'Apartment mosque MRT entrance')],
                'bus_station' => [$this->place('terminal', $type, 'Terminal')],
                'train_station' => [$this->place('train', $type, 'Train', ['COMMUTER_TRAIN']),
                    $this->place('mono', $type, 'Shared station', ['MONORAIL', 'COMMUTER_TRAIN'])],
                'light_rail_station' => [$this->place('metro', $type, 'Metro', ['METRO_RAIL']),
                    $this->place('mono', $type, 'Shared station', ['MONORAIL'])],
                'subway_station' => [$this->place('metro', $type, 'Metro', ['SUBWAY'])],
            };

            return Http::response(['places' => $places]);
        }]);

        $response = $this->search($property);

        $response->assertOk();
        $html = $response->json('html');
        foreach (['bus_stops', 'metro', 'trains', 'bus_terminals', 'monorail'] as $subcategory) {
            $this->assertStringContainsString('id="transport-'.$subcategory.'-results"', $html);
        }
        foreach (['Bus stop', 'Light rail / metro station', 'Train station', 'Bus station / terminal', 'Monorail station', '111.20 m'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
        $this->assertSame(1, substr_count($html, 'Shared station'));
        $this->assertSame(1, substr_count($html, '>Metro</strong>'));
        $this->assertSame($before, $property->fresh()->getAttributes());
        $this->assertDatabaseCount('nearby_facilities', 0);
        $this->assertDatabaseCount('liveability_scores', 0);
        Http::assertSentCount(5);
        foreach (['bus_stop', 'bus_station', 'light_rail_station', 'subway_station', 'train_station'] as $type) {
            Http::assertSent(fn (Request $request): bool => $request['includedTypes'] === [$type]
                && $request['maxResultCount'] === 10 && $request['rankPreference'] === 'DISTANCE'
                && $request['locationRestriction']['circle']['radius'] === 5000.0
                && str_contains($request->header('X-Goog-FieldMask')[0], 'places.primaryType'));
        }
        Http::assertSent(fn (Request $request): bool => $request['includedTypes'] === ['train_station']
            && str_contains($request->header('X-Goog-FieldMask')[0], 'places.transitStation.agencies.lines.vehicleType'));
        Http::assertNotSent(fn (Request $request): bool => $request['includedTypes'] === ['transit_station']);
    }

    public function test_bus_stop_names_do_not_become_rail_labels_and_results_are_sorted(): void
    {
        $property = Property::factory()->create();
        $this->actingAs(User::factory()->create());
        Http::fake([GooglePlacesService::ENDPOINT => Http::response(['places' => [
            $this->place('far', 'bus_stop', 'Mosque KTM', [], 3.0924),
            $this->place('near', 'bus_stop', 'Apartment LRT', [], 3.0734),
            $this->place('near', 'bus_stop', 'Apartment LRT', [], 3.0734),
        ]])]);

        $response = $this->search($property);

        $response->assertOk();
        $html = $response->json('html');
        $this->assertLessThan(strpos($html, 'Mosque KTM'), strpos($html, 'Apartment LRT'));
        $this->assertSame(2, substr_count($html, '>Bus stop</span>'));
        $this->assertStringContainsString('2.22 km', $html);
        $this->assertStringNotContainsString('Monorail station', $html);
        Http::assertSentCount(5);
        Http::assertSent(fn (Request $request): bool => $request['includedTypes'] === ['bus_stop']
            && ! str_contains($request->header('X-Goog-FieldMask')[0], 'transitStation'));
    }

    public function test_monorail_requires_explicit_vehicle_metadata_not_station_name(): void
    {
        $property = Property::factory()->create();
        $this->actingAs(User::factory()->create());
        Http::fake([GooglePlacesService::ENDPOINT => function (Request $request) {
            $type = $request['includedTypes'][0];
            if (! in_array($type, ['light_rail_station', 'subway_station', 'train_station'], true)) {
                return Http::response('{}');
            }

            return Http::response(['places' => [$this->place('unverified', $type, 'Monorail MRT KTM', []),
                $this->place('verified', $type, 'Verified mode', ['MONORAIL'])]]);
        }]);

        $response = $this->search($property);

        $response->assertOk();
        $this->assertStringContainsString('Verified mode', $response->json('html'));
        $this->assertStringContainsString('Monorail MRT KTM', $response->json('html'));
        $this->assertSame(1, substr_count($response->json('html'), '>Monorail station (verified transit mode)</span>'));
        Http::assertSentCount(5);
    }

    public function test_primary_landuse_type_is_not_misrepresented_as_a_stop(): void
    {
        $property = Property::factory()->create();
        $this->actingAs(User::factory()->create());
        $place = $this->place('not-stop', 'bus_stop', 'Not a stop');
        $place['primaryType'] = 'mosque';
        Http::fake([GooglePlacesService::ENDPOINT => Http::response(['places' => [$place]])]);

        $response = $this->search($property);

        $response->assertOk();
        $this->assertStringNotContainsString('Not a stop', $response->json('html'));
        $this->assertStringContainsString('No verified facilities', $response->json('html'));
        Http::assertSentCount(5);
    }

    public function test_partial_rail_failure_keeps_successful_results_and_does_not_claim_absence(): void
    {
        $property = Property::factory()->create();
        $this->actingAs(User::factory()->create());
        Http::fake([GooglePlacesService::ENDPOINT => fn (Request $request) => $request['includedTypes'] === ['light_rail_station']
            ? Http::response([], 503) : Http::response(['places' => [$this->place('metro', 'subway_station', 'Available metro', ['SUBWAY'])]])]);

        $response = $this->search($property);

        $response->assertOk();
        $this->assertStringContainsString('Available metro', $response->json('html'));
        $this->assertStringContainsString('searches failed', $response->json('html'));
        Http::assertSentCount(5);
    }

    public function test_empty_results_explain_radius_and_missing_metadata(): void
    {
        $property = Property::factory()->create();
        $this->actingAs(User::factory()->create());
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $response = $this->search($property);

        $response->assertOk();
        $this->assertStringContainsString('5.0 km', $response->json('html'));
        $this->assertStringContainsString('sufficient transit details', $response->json('html'));
        Http::assertSentCount(5);
    }

    public static function ignoredClientSelections(): array
    {
        return ['subset' => [['bus_stops']], 'empty' => [[]], 'unknown' => [['monorail_station']], 'duplicate' => [['metro', 'metro']], 'nested' => [[['metro']]]];
    }

    #[DataProvider('ignoredClientSelections')]
    public function test_client_subcategories_cannot_override_the_server_selection(array $selected): void
    {
        $property = Property::factory()->create();
        $this->actingAs(User::factory()->create());
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $this->postJson(route('properties.nearby.detect', $property), ['categories' => ['transportation'], 'transportation' => $selected])->assertOk();

        Http::assertSentCount(5);
    }

    public function test_budget_reserves_all_five_requests_before_searching(): void
    {
        $property = Property::factory()->create();
        $this->actingAs(User::factory()->create());
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        config(['google-maps.exploration.calls_per_minute' => 4]);

        $this->search($property)->assertTooManyRequests();

        Http::assertNothingSent();
    }

    public function test_transport_quota_failure_is_not_reported_as_absence(): void
    {
        $property = Property::factory()->create();
        $this->actingAs(User::factory()->create());
        Http::fake([GooglePlacesService::ENDPOINT => Http::response(['error' => ['message' => 'secret']], 429)]);

        $response = $this->search($property);

        $response->assertStatus(502);
        $this->assertStringContainsString('quota exceeded', $response->json('html'));
        $this->assertStringNotContainsString('No verified facilities', $response->json('html'));
        $this->assertStringNotContainsString('secret', $response->json('html'));
        Http::assertSentCount(5);
    }
}
