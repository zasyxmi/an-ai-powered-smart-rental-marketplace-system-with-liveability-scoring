<?php

namespace Tests\Feature;

use App\Models\NearbyFacility;
use App\Models\Property;
use App\Models\User;
use App\Services\GooglePlacesService;
use App\Services\LiveabilityScoreService;
use App\Services\PropertyMatchingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class FacilityMatchingIntegrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Facility matching tests require SQLite :memory:.');
        }
        config(['google-maps.server_key' => 'test-server-key', 'google-maps.browser_key' => '']);
        Mail::fake();
        Http::preventStrayRequests();
        Schema::table('property_images', function (Blueprint $table): void {
            if (! Schema::hasColumn('property_images', 'is_cover')) {
                $table->boolean('is_cover')->default(false);
            }
        });
        Schema::table('property_views', function (Blueprint $table): void {
            foreach (['session_id', 'user_agent'] as $column) {
                if (! Schema::hasColumn('property_views', $column)) {
                    $table->string($column)->nullable();
                }
            }
            foreach (['created_at', 'updated_at'] as $column) {
                if (! Schema::hasColumn('property_views', $column)) {
                    $table->timestamp($column)->nullable();
                }
            }
        });
    }

    private function listing(array $distances): Property
    {
        $property = Property::factory()->create()->refresh();
        $results = [];
        foreach (LiveabilityScoreService::WEIGHTS as $category => $weight) {
            $places = [];
            foreach ($distances[$category] ?? [] as $index => $distance) {
                $facility = new NearbyFacility;
                $facility->forceFill(['property_id' => $property->id, 'category' => $category, 'google_place_id' => $category.'-'.$index, 'distance_meters' => $distance])->save();
                $places[] = ['distance_meters' => $distance];
            }
            $results[$category] = ['status' => 'success', 'places' => $places];
        }
        (new LiveabilityScoreService)->saveForProperty($property, $results, 5000);

        return $property->fresh()->load(['liveabilityScoreRecord', 'officialNearbyFacilities']);
    }

    public function test_nearest_distances_produce_personal_matches_without_changing_official_score(): void
    {
        $property = $this->listing(['healthcare' => [1500, 400], 'transportation' => [1500]]);
        $service = new PropertyMatchingService;
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        $before = $property->getAttributes();
        $record = $property->liveabilityScoreRecord->getAttributes();

        $healthMatch = $service->match($property, ['max_healthcare_distance' => 500]);
        $transportMatch = $service->match($property, ['max_transportation_distance' => 500]);
        $mixedMatch = $service->match($property, ['city' => $property->city, 'max_transportation_distance' => 500]);

        $this->assertSame(100.0, $healthMatch['match_percentage']);
        $this->assertSame(0.0, $transportMatch['match_percentage']);
        $this->assertSame(50.0, $mixedMatch['match_percentage']);
        $this->assertStringContainsString('400.00 m', $healthMatch['breakdown']['max_healthcare_distance']['reason']);
        $this->assertSame($before, $property->fresh()->getAttributes());
        $this->assertSame($record, $property->liveabilityScoreRecord->fresh()->getAttributes());
        $this->assertSame('38.00', $property->liveability_score);
        Http::assertNothingSent();
    }

    public static function invalidDistances(): array
    {
        return ['null' => [[null]], 'negative' => [[-1]], 'mixed known and unknown' => [[100, null]]];
    }

    #[DataProvider('invalidDistances')]
    public function test_invalid_distances_are_unavailable(array $distances): void
    {
        $property = $this->listing(['healthcare' => $distances]);
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $match = (new PropertyMatchingService)->match($property, ['max_healthcare_distance' => 500]);

        $this->assertNull($match['match_percentage']);
        $this->assertNull($match['breakdown']['max_healthcare_distance']['matched']);
        Http::assertNothingSent();
    }

    public function test_confirmed_absence_is_unmatched_and_no_preferences_have_no_percentage(): void
    {
        $property = $this->listing([]);
        $service = new PropertyMatchingService;
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $absence = $service->match($property, ['max_safety_distance' => 500]);

        $this->assertSame(0.0, $absence['match_percentage']);
        $this->assertStringContainsString('successful detection', $absence['breakdown']['max_safety_distance']['reason']);
        $this->assertNull($service->match($property, [])['match_percentage']);
        $response = $this->get(route('properties.index'));
        $response->assertOk()->assertSee('Select preferences to see your match');
        Http::assertNothingSent();
    }

    public function test_cards_and_details_display_real_scores_and_preserve_explorer(): void
    {
        $property = $this->listing(['healthcare' => [400], 'transportation' => [1500]]);
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        $filters = ['max_healthcare_distance' => 500];

        $this->get(route('properties.index', $filters))->assertOk()->assertSee('38.00 / 100')->assertSee('Match Percentage: 100%');
        $this->get(route('properties.show', ['property' => $property->id] + $filters))->assertOk()
            ->assertSee('38.00')->assertSee('Nearest: 400.00 m')->assertSee('Match Percentage: 100%')
            ->assertSee('Category scores and nearest facilities')->assertSee('Explore nearby')->assertSee('straight-line');
        Http::assertNothingSent();
    }

    public function test_best_match_ranks_before_pagination_with_unavailable_last_and_no_n_plus_one(): void
    {
        $nonMatches = [];
        for ($i = 0; $i < 11; $i++) {
            $nonMatches[] = $this->listing(['healthcare' => [2000]])->id;
        }
        $match = $this->listing(['healthcare' => [400]]);
        $unknown = Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        DB::enableQueryLog();

        $response = $this->get(route('properties.index', ['max_healthcare_distance' => 500]));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertOk();
        $this->assertSame(array_merge([$match->id], array_slice($nonMatches, 0, 8)), $response->viewData('properties')->modelKeys());
        $this->assertSame(13, $response->viewData('properties')->total());
        $pageTwo = $this->get(route('properties.index', ['max_healthcare_distance' => 500, 'page' => 2]));
        $pageTwo->assertOk()->assertSee('max_healthcare_distance=500');
        $this->assertSame(array_merge(array_slice($nonMatches, 8), [$unknown->id]), $pageTwo->viewData('properties')->modelKeys());
        $facilityQueries = array_filter($queries, fn (array $query): bool => str_contains($query['query'], 'from "nearby_facilities"'));
        $this->assertLessThanOrEqual(2, count($facilityQueries));
        $page2 = $this->get(route('properties.index', ['max_healthcare_distance' => 500, 'page' => 2]));
        $page2->assertOk();
        $this->assertSame(array_merge(array_slice($nonMatches, 8), [$unknown->id]), $page2->viewData('properties')->modelKeys());
        Http::assertNothingSent();
    }

    public function test_strict_facility_filter_and_links_preserve_preferences(): void
    {
        $match = $this->listing(['healthcare' => [400]]);
        $this->listing(['healthcare' => [2000]]);
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $response = $this->get(route('properties.index', ['max_healthcare_distance' => 500, 'preference_mode' => 'strict']));

        $response->assertOk()->assertSee('max_healthcare_distance=500');
        $this->assertSame([$match->id], $response->viewData('properties')->modelKeys());
        Http::assertNothingSent();
    }

    public function test_location_changes_and_mock_records_are_unavailable(): void
    {
        $property = $this->listing(['healthcare' => [400]]);
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        $property->latitude = 4;
        $property->save();
        $property = $property->fresh()->load(['liveabilityScoreRecord', 'officialNearbyFacilities']);

        $this->assertNull((new PropertyMatchingService)->match($property, ['max_healthcare_distance' => 500])['match_percentage']);
        $this->assertNull((new LiveabilityScoreService)->summary($property)['overall_score']);
        $this->get(route('properties.show', ['property' => $property->id, 'max_healthcare_distance' => 500]))
            ->assertOk()->assertSee('Match Percentage unavailable')->assertDontSee('Match Percentage: 100%');
        $mock = $this->listing(['healthcare' => [400]]);
        $mock->liveabilityScoreRecord->forceFill(['calculation_version' => 'development-mock-v1'])->save();
        $mock->unsetRelation('liveabilityScoreRecord');
        $this->assertNull((new PropertyMatchingService)->match($mock, ['max_healthcare_distance' => 500])['match_percentage']);
        Http::assertNothingSent();
    }

    public function test_exploration_does_not_change_official_distances_or_personal_match(): void
    {
        $property = $this->listing(['healthcare' => [400]]);
        $matching = new PropertyMatchingService;
        $before = $matching->match($property, ['max_healthcare_distance' => 500]);
        $score = $property->liveabilityScoreRecord->getAttributes();
        Http::fake([GooglePlacesService::ENDPOINT => fn (Request $request) => Http::response(['places' => [
            ['id' => 'explore', 'types' => [$request['includedTypes'][0]], 'location' => ['latitude' => 0, 'longitude' => 0]],
        ]])]);

        $response = $this->actingAs(User::factory()->create())->postJson(route('properties.nearby.detect', $property), ['categories' => ['healthcare', 'transportation']]);
        $response->assertOk();
        foreach (['bus_stops', 'metro', 'trains', 'bus_terminals', 'monorail'] as $subcategory) {
            $this->assertStringContainsString('id="transport-'.$subcategory.'-results"', $response->json('html'));
        }

        $fresh = $property->fresh()->load(['liveabilityScoreRecord', 'officialNearbyFacilities']);
        $this->assertSame($before, $matching->match($fresh, ['max_healthcare_distance' => 500]));
        $this->assertSame($score, $fresh->liveabilityScoreRecord->getAttributes());
        $this->assertSame(1, $fresh->officialNearbyFacilities->count());
        Http::assertSentCount(6);
    }

    public function test_landlord_detection_feeds_matching_without_api_calls_on_read(): void
    {
        $property = Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => fn (Request $request) => Http::response(['places' => [
            ['id' => $request['includedTypes'][0], 'types' => [$request['includedTypes'][0]], 'location' => ['latitude' => 3.0734, 'longitude' => 101.4884]],
        ]])]);

        $this->actingAs($property->landlordProfile->user)->post(route('landlord.properties.nearby.detect', $property))->assertOk();
        $this->get(route('properties.index', ['max_healthcare_distance' => 500]))->assertOk()->assertSee('Match Percentage: 100%');
        $this->get(route('properties.show', ['property' => $property->id, 'max_healthcare_distance' => 500]))->assertOk()->assertSee('Nearest: 111.20 m');

        Http::assertSentCount(5);
    }

    public function test_two_customers_get_different_matches_with_the_same_official_score(): void
    {
        $property = $this->listing(['healthcare' => [750]]);
        $beforeScore = $property->liveabilityScoreRecord->getAttributes();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $first = $this->actingAs(User::factory()->create())->get(route('properties.show', ['property' => $property->id, 'max_healthcare_distance' => 500]));
        $second = $this->actingAs(User::factory()->create())->get(route('properties.show', ['property' => $property->id, 'max_healthcare_distance' => 1000]));

        $first->assertOk()->assertSee('Match Percentage: 0%');
        $second->assertOk()->assertSee('Match Percentage: 100%');
        $this->assertSame($first->viewData('liveability'), $second->viewData('liveability'));
        $this->assertSame($beforeScore, $property->liveabilityScoreRecord->fresh()->getAttributes());
        Http::assertNothingSent();
    }

    public function test_failed_detection_status_does_not_use_retained_old_facilities(): void
    {
        $property = $this->listing(['healthcare' => [400]]);
        $record = $property->liveabilityScoreRecord;
        $details = $record->calculation_details;
        $details['category_statuses']['healthcare'] = 'failed';
        $record->calculation_details = $details;
        $record->save();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $match = (new PropertyMatchingService)->match($property, ['max_healthcare_distance' => 500]);

        $this->assertNull($match['match_percentage']);
        $this->assertSame(1, $property->officialNearbyFacilities->count());
        Http::assertNothingSent();
    }

    public function test_strict_distance_filters_and_validation(): void
    {
        $near = $this->listing(['healthcare' => [400]]);
        $this->listing(['healthcare' => [1500]]);
        Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $response = $this->get(route('properties.index', ['preference_mode' => 'strict', 'max_healthcare_distance' => 500]));

        $response->assertOk();
        $this->assertSame([$near->id], $response->viewData('properties')->modelKeys());
        $this->get(route('properties.index', ['max_healthcare_distance' => 5001]))->assertSessionHasErrors('max_healthcare_distance');
        Http::assertNothingSent();
    }

    public function test_unselected_unavailable_category_does_not_hide_a_valid_personal_match(): void
    {
        $property = $this->listing(['transportation' => [400], 'healthcare' => [null]]);
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $match = (new PropertyMatchingService)->match($property, ['max_transportation_distance' => 500]);

        $this->assertSame(100.0, $match['match_percentage']);
        $this->assertNull((new LiveabilityScoreService)->summary($property)['overall_score']);
        Http::assertNothingSent();
    }

    public function test_search_preferences_survive_pagination_details_and_return_links_and_recalculate(): void
    {
        for ($index = 0; $index < 10; $index++) {
            $this->listing(['healthcare' => [750], 'transportation' => [1500]]);
        }
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        $filters = ['max_healthcare_distance' => 1000, 'max_transportation_distance' => 500, 'sort' => 'best_match'];
        $firstPage = $this->get(route('properties.index', $filters));
        $firstPage->assertOk()->assertSee('Match Percentage: 50%');
        $nextUrl = $firstPage->viewData('properties')->nextPageUrl();
        $firstPage->assertSee($nextUrl);

        $secondPage = $this->get($nextUrl);
        $secondPage->assertOk()->assertSee('Match Percentage: 50%');
        $this->assertSame(1, preg_match('/href="([^"]+)"[^>]*>View Details<\/a>/', $secondPage->getContent(), $links));
        $details = $this->get(html_entity_decode($links[1], ENT_QUOTES));
        $details->assertOk()->assertSee('Match Percentage: 50%')->assertSee('Preference matching breakdown')
            ->assertSee('Nearest facility: 750.00 m')->assertSee('Nearest facility: 1,500.00 m');
        $persisted = $details->viewData('filters');
        $this->assertCount(4, $persisted);
        $this->assertSame('1000', $persisted['max_healthcare_distance']);
        $this->assertSame('500', $persisted['max_transportation_distance']);
        $this->assertSame('best_match', $persisted['sort']);
        $this->assertSame('2', $persisted['page']);
        $this->assertSame(1, preg_match('/href="([^"]+)"[^>]*>← Browse Properties<\/a>/', $details->getContent(), $backLinks));
        $back = $this->get(html_entity_decode($backLinks[1], ENT_QUOTES));
        $back->assertOk();
        $this->assertSame($secondPage->viewData('properties')->modelKeys(), $back->viewData('properties')->modelKeys());

        $changed = $this->get(route('properties.index', ['max_healthcare_distance' => 500, 'max_transportation_distance' => 500]));
        $changed->assertOk()->assertSee('Match Percentage: 0%');
        $this->assertSame($firstPage->viewData('liveabilities'), $changed->viewData('liveabilities'));
        Http::assertNothingSent();
    }

    public function test_saved_origin_rejects_outdated_distances_even_when_model_events_are_bypassed(): void
    {
        $property = $this->listing(['healthcare' => [400]]);
        $score = $property->liveabilityScoreRecord->getAttributes();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        Property::whereKey($property->id)->update(['latitude' => 4]);
        $fresh = $property->fresh()->load(['liveabilityScoreRecord', 'officialNearbyFacilities']);

        $this->assertNull((new LiveabilityScoreService)->summary($fresh)['overall_score']);
        $this->assertNull((new PropertyMatchingService)->match($fresh, ['max_healthcare_distance' => 500])['match_percentage']);
        $this->get(route('properties.show', ['property' => $property->id, 'max_healthcare_distance' => 500]))
            ->assertOk()->assertSee('Match Percentage unavailable')->assertDontSee('Match Percentage: 100%');
        $this->assertSame($score, $fresh->liveabilityScoreRecord->getAttributes());
        Http::assertNothingSent();
    }

    public function test_legacy_scores_without_origin_keep_existing_invalidation_behavior(): void
    {
        $property = $this->listing(['healthcare' => [400]]);
        $record = $property->liveabilityScoreRecord;
        $details = $record->calculation_details;
        unset($details['origin']);
        $record->calculation_details = $details;
        $record->save();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $this->assertSame(100.0, (new PropertyMatchingService)->match($property, ['max_healthcare_distance' => 500])['match_percentage']);
        $property->latitude = 4;
        $property->save();
        $this->assertFalse($property->relationLoaded('officialNearbyFacilities'));
        $this->assertNull((new PropertyMatchingService)->match($property, ['max_healthcare_distance' => 500])['match_percentage']);
        Http::assertNothingSent();
    }
}
