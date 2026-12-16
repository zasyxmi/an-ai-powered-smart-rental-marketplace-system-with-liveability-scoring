<?php

namespace Tests\Feature;

use App\Models\LandlordProfile;
use App\Models\LiveabilityScore;
use App\Models\NearbyFacility;
use App\Models\Property;
use App\Models\User;
use App\Services\GooglePlacesService;
use App\Services\PropertyMatchingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class AutomaticLiveabilityScoreTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Score tests require SQLite :memory:.');
        }
        config(['google-maps.server_key' => 'test-server-key']);
        Http::preventStrayRequests();
        Mail::fake();
    }

    public function test_detection_saves_weighted_scores_and_displays_landlord_breakdown(): void
    {
        $property = Property::factory()->create(['latitude' => 0, 'longitude' => 0]);
        $beforeMatch = (new PropertyMatchingService)->match($property, ['city' => $property->city]);
        Http::fake([GooglePlacesService::ENDPOINT => function (Request $request) {
            $longitude = match ($request['includedTypes'][0]) {
                'bus_stop' => 0, 'hospital' => 0.006, 'school' => 0.012, 'supermarket' => 0.023, 'police' => 0.04,
            };

            return Http::response(['places' => [['id' => $request['includedTypes'][0], 'types' => [$request['includedTypes'][0]],
                'location' => ['latitude' => 0, 'longitude' => $longitude]]]]);
        }]);

        $this->actingAs($property->landlordProfile->user)->post(route('landlord.properties.nearby.detect', $property),
            ['liveability_score' => 100, 'category_scores' => ['safety' => 100]])->assertOk();

        $score = $property->liveabilityScoreRecord;
        $this->assertSame('67.00', $property->fresh()->liveability_score);
        $this->assertSame('67.00', $score->overall_score);
        $this->assertSame('20.00', $score->safety_score);
        $this->assertSame($beforeMatch, (new PropertyMatchingService)->match($property->fresh(), ['city' => $property->city]));
        $this->get(route('landlord.properties.show', $property))->assertOk()->assertSee('67.00 / 100')->assertSee('Transportation (30%)')->assertSee('20 / 100');
        Http::assertSentCount(5);
    }

    public function test_repeated_detection_replaces_score_without_duplicates(): void
    {
        $property = Property::factory()->create();
        $longitude = 101.4884;
        Http::fake([GooglePlacesService::ENDPOINT => function (Request $request) use (&$longitude) {
            return Http::response(['places' => [['id' => 'same', 'types' => [$request['includedTypes'][0]],
                'location' => ['latitude' => 3.0724, 'longitude' => $longitude]]]]);
        }]);
        $this->actingAs($property->landlordProfile->user)->post(route('landlord.properties.nearby.detect', $property))->assertOk();
        $this->assertSame('100.00', $property->fresh()->liveability_score);
        $id = $property->liveabilityScoreRecord->id;
        $longitude = 101.51;
        $this->travel(61)->seconds();

        $this->post(route('landlord.properties.nearby.detect', $property))->assertOk();

        $this->assertSame('40.00', $property->fresh()->liveability_score);
        $this->assertSame($id, $property->fresh()->liveabilityScoreRecord->id);
        $this->assertDatabaseCount('liveability_scores', 1);
        Http::assertSentCount(10);
    }

    public function test_failed_category_makes_score_unavailable_and_preserves_associations(): void
    {
        $property = Property::factory()->create(['liveability_score' => 80]);
        $oldScore = LiveabilityScore::factory()->for($property)->create(['overall_score' => 80]);
        $facility = new NearbyFacility;
        $facility->forceFill(['property_id' => $property->id, 'category' => 'healthcare', 'google_place_id' => 'keep', 'distance_meters' => 125])->save();
        Http::fake([GooglePlacesService::ENDPOINT => function (Request $request) {
            return in_array('hospital', $request['includedTypes'], true) ? Http::response([], 403) : Http::response('{}');
        }]);

        $this->actingAs($property->landlordProfile->user)->post(route('landlord.properties.nearby.detect', $property))->assertOk();

        $this->assertNull($property->fresh()->liveability_score);
        $this->assertModelExists($facility);
        $this->assertSame($oldScore->id, $property->liveabilityScoreRecord->id);
        $this->assertNull($property->liveabilityScoreRecord->overall_score);
        $this->assertNull($property->liveabilityScoreRecord->healthcare_score);
        $this->assertSame('0.00', $property->liveabilityScoreRecord->shopping_score);
        $this->get(route('landlord.properties.show', $property))->assertOk()->assertSee('Unavailable')->assertSee('API search failed');
        Http::assertSentCount(5);
    }

    public function test_missing_distances_are_unavailable_but_successful_empty_is_zero(): void
    {
        $property = Property::factory()->create();
        $missing = true;
        Http::fake([GooglePlacesService::ENDPOINT => function (Request $request) use (&$missing) {
            return $missing ? Http::response(['places' => [['id' => 'no-coordinates', 'types' => [$request['includedTypes'][0]]]]]) : Http::response('{}');
        }]);
        $this->actingAs($property->landlordProfile->user)->post(route('landlord.properties.nearby.detect', $property))->assertOk();
        $this->assertNull($property->fresh()->liveability_score);
        $this->assertNull($property->liveabilityScoreRecord->transport_score);
        $missing = false;
        $this->travel(61)->seconds();

        $this->post(route('landlord.properties.nearby.detect', $property))->assertOk();

        $this->assertSame('0.00', $property->fresh()->liveability_score);
        Http::assertSentCount(10);
    }

    public function test_location_changes_invalidate_scores_without_deleting_history_or_searching(): void
    {
        $property = Property::factory()->create(['liveability_score' => 80]);
        $score = LiveabilityScore::factory()->for($property)->create();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $property->longitude = 102;
        $property->save();

        $this->assertNull($property->fresh()->liveability_score);
        $this->assertNull($score->fresh()->calculated_at);
        $this->assertModelExists($score);
        Http::assertNothingSent();
    }

    public function test_other_landlords_and_tenants_cannot_trigger_scoring(): void
    {
        $property = Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        $this->actingAs(LandlordProfile::factory()->create()->user)->post(route('landlord.properties.nearby.detect', $property))->assertNotFound();
        $this->actingAs(User::factory()->create())->post(route('landlord.properties.nearby.detect', $property))->assertForbidden();

        $this->assertDatabaseCount('liveability_scores', 0);
        Http::assertNothingSent();
    }

    public function test_score_write_failure_rolls_back_facilities_and_retains_previous_score(): void
    {
        $property = Property::factory()->create(['liveability_score' => 80]);
        $score = LiveabilityScore::factory()->for($property)->create(['overall_score' => 80]);
        $facility = new NearbyFacility;
        $facility->forceFill(['property_id' => $property->id, 'category' => 'transportation', 'google_place_id' => 'keep', 'distance_meters' => 125])->save();
        Schema::table('liveability_scores', function (Blueprint $table): void {
            $table->decimal('overall_score', 5, 2)->nullable(false)->change();
        });
        Http::fake([GooglePlacesService::ENDPOINT => function (Request $request) {
            return in_array('hospital', $request['includedTypes'], true) ? Http::response([], 403) : Http::response('{}');
        }]);

        $this->actingAs($property->landlordProfile->user)->post(route('landlord.properties.nearby.detect', $property))
            ->assertRedirectToRoute('landlord.properties.show', $property)->assertSessionHasErrors('facilities');

        $this->assertModelExists($facility);
        $this->assertSame('80.00', $score->fresh()->overall_score);
        $this->assertSame('80.00', $property->fresh()->liveability_score);
        Http::assertSentCount(5);
    }
}
