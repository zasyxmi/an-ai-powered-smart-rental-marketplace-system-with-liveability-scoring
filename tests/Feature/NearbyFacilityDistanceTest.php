<?php

namespace Tests\Feature;

use App\Models\NearbyFacility;
use App\Models\Property;
use App\Services\GooglePlacesService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

class NearbyFacilityDistanceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Distance tests require SQLite :memory:.');
        }
        config(['google-maps.server_key' => 'test-server-key']);
        Http::preventStrayRequests();
        Mail::fake();
    }

    public function test_saves_and_displays_distances_and_recalculates_on_repeat_without_extra_requests(): void
    {
        $property = Property::factory()->create()->refresh();
        $destinationLatitude = 3.0734;
        Http::fake([GooglePlacesService::ENDPOINT => function (Request $request) use (&$destinationLatitude) {
            $place = ['id' => 'same-place', 'displayName' => ['text' => 'Facility'], 'types' => [$request['includedTypes'][0]],
                'location' => ['latitude' => $destinationLatitude, 'longitude' => 101.4884]];

            return Http::response(['places' => [$place, $place]]);
        }]);

        $this->actingAs($property->landlordProfile->user)->post(route('landlord.properties.nearby.detect', $property))
            ->assertOk()->assertSee('111.20 m')->assertSee('straight-line');

        $this->assertDatabaseCount('nearby_facilities', 5);
        $ids = $property->nearbyFacilities()->pluck('id')->all();
        $this->assertSame(5, $property->nearbyFacilities()->where('distance_meters', 111.20)->count());
        $this->assertNull($property->nearbyFacilities()->first()->latitude);
        $destinationLatitude = 3.0924;
        $this->travel(61)->seconds();
        $this->post(route('landlord.properties.nearby.detect', $property))->assertOk()->assertSee('2.22 km');
        $this->assertSame($ids, $property->nearbyFacilities()->pluck('id')->all());
        $this->assertSame(5, $property->nearbyFacilities()->where('distance_meters', 2223.90)->count());
        $property->latitude = 3.0824;
        $property->save();
        $this->assertSame(5, $property->nearbyFacilities()->whereNull('distance_meters')->count());
        $this->travel(61)->seconds();
        $this->post(route('landlord.properties.nearby.detect', $property))->assertOk()->assertSee('1.11 km');
        $this->assertSame(5, $property->nearbyFacilities()->where('distance_meters', 1111.95)->count());
        $this->assertDatabaseCount('nearby_facilities', 5);
        Http::assertSentCount(15);
    }

    public function test_invalid_facility_coordinates_clear_old_distance_without_dropping_place(): void
    {
        $property = Property::factory()->create()->refresh();
        $facility = new NearbyFacility;
        $facility->forceFill(['property_id' => $property->id, 'google_place_id' => 'same-place', 'category' => 'shopping', 'distance_meters' => 125])->save();
        Http::fake([GooglePlacesService::ENDPOINT => fn (Request $request) => Http::response(['places' => [
            ['id' => 'same-place', 'types' => [$request['includedTypes'][0]], 'location' => ['latitude' => 91, 'longitude' => null]],
        ]])]);

        $this->actingAs($property->landlordProfile->user)->post(route('landlord.properties.nearby.detect', $property))
            ->assertOk()->assertSee('Distance unavailable');

        $this->assertNull($facility->fresh()->distance_meters);
        $this->assertSame(5, $property->nearbyFacilities()->whereNull('distance_meters')->count());
        Http::assertSentCount(5);
    }

    public function test_location_changes_invalidate_distances_without_deleting_associations_or_searching(): void
    {
        $property = Property::factory()->create()->refresh();
        $other = Property::factory()->create();
        $facility = new NearbyFacility;
        $facility->forceFill(['property_id' => $property->id, 'category' => 'shopping', 'distance_meters' => 125])->save();
        $otherFacility = new NearbyFacility;
        $otherFacility->forceFill(['property_id' => $other->id, 'category' => 'shopping', 'distance_meters' => 250])->save();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        $property->title = 'Updated title';
        $property->save();
        $this->assertSame('125.00', $facility->fresh()->distance_meters);

        $property->latitude = null;
        $property->save();

        $this->assertNull($facility->fresh()->distance_meters);
        $this->assertSame('250.00', $otherFacility->fresh()->distance_meters);
        $this->assertDatabaseCount('nearby_facilities', 2);
        Http::assertNothingSent();
    }

    public function test_failed_category_preserves_existing_distance(): void
    {
        $property = Property::factory()->create()->refresh();
        $facility = new NearbyFacility;
        $facility->forceFill(['property_id' => $property->id, 'google_place_id' => 'keep', 'category' => 'shopping', 'distance_meters' => 125])->save();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response([], 503)]);

        $this->actingAs($property->landlordProfile->user)->post(route('landlord.properties.nearby.detect', $property))->assertStatus(502);

        $this->assertSame('125.00', $facility->fresh()->distance_meters);
        Http::assertSentCount(5);
    }
}
