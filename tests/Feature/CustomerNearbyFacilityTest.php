<?php

namespace Tests\Feature;

use App\Models\LiveabilityScore;
use App\Models\NearbyFacility;
use App\Models\Property;
use App\Models\User;
use App\Services\GooglePlacesService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CustomerNearbyFacilityTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Customer tests require SQLite :memory:.');
        }
        config(['google-maps.server_key' => 'test-server-key', 'google-maps.browser_key' => '']);
        Http::preventStrayRequests();
        Mail::fake();
    }

    private function url(Property $property): string
    {
        return route('properties.nearby.detect', $property);
    }

    public function test_selected_search_uses_saved_origin_and_leaves_all_property_data_unchanged(): void
    {
        $property = Property::factory()->create(['liveability_score' => 75])->refresh();
        $score = LiveabilityScore::factory()->for($property)->create()->refresh();
        $facility = new NearbyFacility;
        $facility->forceFill(['property_id' => $property->id, 'category' => 'shopping', 'google_place_id' => 'existing', 'distance_meters' => 125])->save();
        $facility->refresh();
        $beforeProperty = $property->getAttributes();
        $beforeScore = $score->getAttributes();
        $beforeFacility = $facility->getAttributes();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response(['places' => [
            ['id' => 'far', 'displayName' => ['text' => 'Far restaurant'], 'types' => ['restaurant'], 'location' => ['latitude' => 3.0924, 'longitude' => 101.4884]],
            ['id' => 'near', 'displayName' => ['text' => '<script>Near restaurant</script>'], 'types' => ['restaurant'],
                'location' => ['latitude' => 3.0734, 'longitude' => 101.4884], 'attributions' => [
                    ['provider' => 'Example provider', 'providerUri' => 'https://example.com/provider'],
                    ['provider' => 'Unsafe link', 'providerUri' => 'javascript:alert(1)'],
                ]],
            ['id' => 'unknown', 'displayName' => ['text' => 'Unknown distance'], 'types' => ['restaurant']],
        ]])]);

        $response = $this->actingAs(User::factory()->create())->postJson($this->url($property),
            ['categories' => ['restaurants'], 'latitude' => 50, 'longitude' => 10, 'liveability_score' => 100]);

        $response->assertOk();
        $this->assertStringNotContainsString('<script>', $response->json('html'));
        $this->assertStringNotContainsString('javascript:', $response->json('html'));
        $this->assertStringContainsString('https://example.com/provider', $response->json('html'));
        $html = $response->json('html');
        $this->assertStringContainsString('111.20 m', $html);
        $this->assertStringContainsString('2.22 km', $html);
        $this->assertStringContainsString('Google Maps', $html);
        $this->assertStringContainsString('Example provider', $html);
        $this->assertStringNotContainsString('<script>Near restaurant</script>', $html);
        $this->assertTrue(strpos($html, 'Near restaurant') < strpos($html, 'Far restaurant'));
        $this->assertTrue(strpos($html, 'Far restaurant') < strpos($html, 'Unknown distance'));
        $this->assertStringNotContainsString('test-server-key', $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame($beforeProperty, $property->fresh()->getAttributes());
        $this->assertSame($beforeScore, $score->fresh()->getAttributes());
        $this->assertSame($beforeFacility, $facility->fresh()->getAttributes());
        $this->assertDatabaseCount('nearby_facilities', 1);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request['includedTypes'] === ['restaurant']
            && $request['locationRestriction']['circle']['center']['latitude'] === 3.0724
            && $request['locationRestriction']['circle']['radius'] === 5000.0
            && $request['rankPreference'] === 'DISTANCE' && $request['maxResultCount'] === 10
            && $request->hasHeader('X-Goog-FieldMask', 'places.id,places.displayName,places.formattedAddress,places.location,places.types,places.attributions'));
    }

    public function test_all_categories_issue_exactly_thirteen_correct_requests(): void
    {
        $property = Property::factory()->create();
        $expected = ['restaurants' => ['restaurant'],
            'transportation' => ['bus_stop', 'bus_station', 'train_station', 'subway_station', 'transit_station'],
            'healthcare' => ['hospital', 'medical_clinic', 'pharmacy'],
            'education' => ['school', 'primary_school', 'secondary_school', 'university'],
            'shopping_malls' => ['shopping_mall'], 'supermarkets' => ['supermarket'],
            'convenience_stores' => ['convenience_store'], 'safety' => ['police', 'fire_station'], 'petrol_stations' => ['gas_station']];
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $this->actingAs(User::factory()->create())->postJson($this->url($property), ['categories' => array_keys($expected)])->assertOk();

        Http::assertSentCount(13);
        unset($expected['transportation']);
        foreach ($expected as $types) {
            Http::assertSent(fn (Request $request): bool => $request['includedTypes'] === $types);
        }
        foreach (['bus_stop', 'bus_station', 'light_rail_station', 'subway_station', 'train_station'] as $type) {
            Http::assertSent(fn (Request $request): bool => $request['includedTypes'] === [$type]);
        }
    }

    public static function invalidCategories(): array
    {
        return ['empty' => [[]], 'unknown' => [['invalid']], 'duplicates' => [['restaurants', 'restaurants']],
            'string' => ['restaurants'], 'nested' => [[['restaurant']]], 'associative' => [['x' => 'restaurants']]];
    }

    #[DataProvider('invalidCategories')]
    public function test_invalid_categories_are_rejected_without_requests(mixed $categories): void
    {
        $property = Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $this->actingAs(User::factory()->create())->postJson($this->url($property), compact('categories'))->assertUnprocessable();

        Http::assertNothingSent();
    }

    public function test_guests_landlords_admins_and_unverified_customers_cannot_search(): void
    {
        $property = Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        $this->postJson($this->url($property), ['categories' => ['restaurants']])->assertUnauthorized();
        $this->actingAs(User::factory()->landlord()->create())->postJson($this->url($property), ['categories' => ['restaurants']])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->postJson($this->url($property), ['categories' => ['restaurants']])->assertForbidden();
        $this->actingAs(User::factory()->unverified()->create())->postJson($this->url($property), ['categories' => ['restaurants']])->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_inactive_customer_and_unpublished_property_cannot_search(): void
    {
        $property = Property::factory()->create(['status' => 'inactive']);
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        $this->actingAs(User::factory()->create())->postJson($this->url($property), ['categories' => ['restaurants']])->assertNotFound();
        $this->actingAs(User::factory()->create(['account_status' => 'suspended']))->postJson($this->url($property), ['categories' => ['restaurants']])->assertRedirect();

        Http::assertNothingSent();
    }

    public function test_partial_failure_keeps_successful_empty_distinct_from_failure(): void
    {
        $property = Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => fn (Request $request) => $request['includedTypes'] === ['restaurant']
            ? Http::response('{}') : Http::response(['error' => ['message' => 'secret']], 429)]);

        $response = $this->actingAs(User::factory()->create())->postJson($this->url($property), ['categories' => ['restaurants', 'petrol_stations']]);

        $response->assertOk();
        $this->assertStringContainsString('1 selected searches failed', $response->json('html'));
        $this->assertStringContainsString('searched successfully', $response->json('html'));
        $this->assertStringContainsString('quota exceeded', $response->json('html'));
        $this->assertStringNotContainsString('secret', $response->json('html'));
        Http::assertSentCount(2);
    }

    public function test_timeout_returns_failed_category(): void
    {
        $property = Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => Http::failedConnection()]);

        $response = $this->actingAs(User::factory()->create())->postJson($this->url($property), ['categories' => ['restaurants']]);

        $response->assertStatus(502);
        $this->assertStringContainsString('timed out', $response->json('html'));
    }

    public function test_missing_coordinates_or_key_prevent_requests(): void
    {
        $property = Property::factory()->create(['latitude' => null]);
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        $this->actingAs(User::factory()->create())->postJson($this->url($property), ['categories' => ['restaurants']])->assertUnprocessable();
        $property->latitude = 3;
        $property->save();
        $this->travel(11)->seconds();
        config(['google-maps.server_key' => '']);

        $this->postJson($this->url($property), ['categories' => ['restaurants']])->assertUnprocessable();

        Http::assertNothingSent();
    }

    public function test_user_lock_and_cooldown_prevent_duplicate_requests(): void
    {
        $property = Property::factory()->create();
        $user = User::factory()->create();
        $lock = Cache::lock('customer-nearby:'.$user->id, 60);
        $lock->get();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        $this->actingAs($user)->postJson($this->url($property), ['categories' => ['restaurants']])->assertStatus(409);
        Http::assertNothingSent();
        $lock->release();
        $this->postJson($this->url($property), ['categories' => ['restaurants']])->assertOk();

        $this->postJson($this->url($property), ['categories' => ['restaurants']])->assertTooManyRequests();

        Http::assertSentCount(1);
    }

    public function test_per_user_limit_applies_after_three_searches(): void
    {
        $property = Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        $this->actingAs(User::factory()->create());
        for ($i = 0; $i < 3; $i++) {
            $this->postJson($this->url($property), ['categories' => ['restaurants']])->assertOk();
            $this->travel(11)->seconds();
        }

        $this->postJson($this->url($property), ['categories' => ['restaurants']])->assertTooManyRequests();

        Http::assertSentCount(3);
    }

    public function test_application_budget_counts_categories_and_is_shared_between_users(): void
    {
        config(['google-maps.exploration.calls_per_minute' => 2]);
        $property = Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        $this->actingAs(User::factory()->create())->postJson($this->url($property), ['categories' => ['restaurants', 'safety']])->assertOk();

        $this->actingAs(User::factory()->create())->postJson($this->url($property), ['categories' => ['restaurants']])->assertTooManyRequests();

        Http::assertSentCount(2);
    }

    public function test_daily_budget_rejects_request_before_any_api_calls(): void
    {
        config(['google-maps.exploration.calls_per_day' => 1]);
        $property = Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $this->actingAs(User::factory()->create())->postJson($this->url($property), ['categories' => ['restaurants', 'safety']])->assertTooManyRequests();

        Http::assertNothingSent();
    }

    public function test_controls_render_without_searching_or_exposing_server_key(): void
    {
        $property = Property::factory()->create();
        $this->actingAs(User::factory()->create());
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $view = $this->view('properties._nearby-explorer', compact('property'));

        $view->assertSee('value="transportation"', false)->assertSee('data-transport-search-count="5"', false)
            ->assertDontSee('Transportation subcategories')->assertDontSee('name="transportation[]"', false)
            ->assertSee('Select All')->assertSee('Clear Selection')->assertSee('Detect Selected Facilities')->assertDontSee('test-server-key');
        Http::assertNothingSent();
    }

    public function test_hourly_limit_remains_after_minute_window_expires(): void
    {
        config(['google-maps.exploration.per_hour' => 1]);
        $property = Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        $this->actingAs(User::factory()->create())->postJson($this->url($property), ['categories' => ['safety']])->assertOk();
        $this->travel(61)->seconds();

        $this->postJson($this->url($property), ['categories' => ['safety']])->assertTooManyRequests();

        Http::assertSentCount(1);
    }

    public function test_property_hidden_during_search_is_not_returned(): void
    {
        $property = Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => function () use ($property) {
            $property->status = 'inactive';
            $property->save();

            return Http::response('{}');
        }]);

        $this->actingAs(User::factory()->create())->postJson($this->url($property), ['categories' => ['safety']])->assertNotFound();

        Http::assertSentCount(1);
    }
}
