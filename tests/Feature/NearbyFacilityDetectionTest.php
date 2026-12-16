<?php

namespace Tests\Feature;

use App\Models\LandlordProfile;
use App\Models\NearbyFacility;
use App\Models\Property;
use App\Models\User;
use App\Services\GooglePlacesService;
use App\Services\PropertyMatchingService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class NearbyFacilityDetectionTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Facility write tests require SQLite :memory:.');
        }
        config(['google-maps.server_key' => 'test-server-key']);
        Http::preventStrayRequests();
        Mail::fake();
    }

    private function listing(): Property
    {
        return Property::factory()->create()->refresh();
    }

    private function url(Property $property): string
    {
        return route('landlord.properties.nearby.detect', $property);
    }

    private function association(Property $property, string $category, string $id): NearbyFacility
    {
        $facility = new NearbyFacility;
        $facility->forceFill(['property_id' => $property->id, 'category' => $category, 'google_place_id' => $id])->save();

        return $facility;
    }

    public function test_owner_detects_fresh_results_but_only_ids_and_associations_are_persisted(): void
    {
        $property = $this->listing();
        $original = $property->getAttributes();
        Http::fake([GooglePlacesService::ENDPOINT => function (Request $request) {
            $place = ['id' => 'shared-place', 'types' => [$request['includedTypes'][0]],
                'displayName' => ['text' => '<script>Fresh name</script>'], 'formattedAddress' => 'Fresh address'];

            return Http::response(['places' => [$place, $place]]);
        }]);

        $response = $this->actingAs($property->landlordProfile->user)->post($this->url($property), ['latitude' => 50, 'longitude' => 10]);

        $response->assertOk()->assertSee('5 facilities detected')->assertSee('Google Maps')
            ->assertSee('<script>Fresh name</script>')->assertDontSee('<script>Fresh name</script>', false)
            ->assertSee('Fresh address')->assertDontSee('test-server-key');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertDatabaseCount('nearby_facilities', 5);
        foreach ($property->nearbyFacilities as $facility) {
            $this->assertSame('shared-place', $facility->google_place_id);
            foreach (['name', 'facility_name', 'address', 'latitude', 'longitude', 'distance_meters'] as $column) {
                $this->assertNull($facility->getRawOriginal($column));
            }
        }
        $this->assertSame($original, $property->refresh()->getAttributes());
        $this->assertFalse(session()->has('results'));
        Http::assertSent(fn (Request $request): bool => $request['locationRestriction']['circle']['center']['latitude'] === 3.0724);
        $this->travel(61)->seconds();
        $this->post($this->url($property))->assertOk();
        $this->assertDatabaseCount('nearby_facilities', 5);
        Http::assertSentCount(10);
    }

    public function test_successful_empty_results_clear_only_google_associations(): void
    {
        $property = $this->listing();
        $this->association($property, 'shopping', 'old-id');
        $legacy = new NearbyFacility;
        $legacy->forceFill(['property_id' => $property->id, 'category' => 'shopping', 'facility_name' => 'Existing manual facility'])->save();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}', 200, ['Content-Type' => 'application/json'])]);

        $this->actingAs($property->landlordProfile->user)->post($this->url($property))
            ->assertOk()->assertSee('0 facilities detected')->assertSee('completed successfully');

        $this->assertDatabaseCount('nearby_facilities', 1);
        $this->assertModelExists($legacy);
        Http::assertSentCount(5);
    }

    public function test_partial_failure_preserves_failed_category_and_updates_successful_category(): void
    {
        $property = $this->listing();
        $existing = $this->association($property, 'healthcare', 'old-hospital');
        $this->association($property, 'shopping', 'old-shop');
        Http::fake([GooglePlacesService::ENDPOINT => function (Request $request) {
            return in_array('hospital', $request['includedTypes'], true)
                ? Http::response(['error' => ['message' => 'secret']], 403) : Http::response('{}', 200, ['Content-Type' => 'application/json']);
        }]);

        $this->actingAs($property->landlordProfile->user)->post($this->url($property))
            ->assertOk()->assertSee('1 categories failed')->assertSee('denied access');

        $this->assertModelExists($existing);
        $this->assertDatabaseCount('nearby_facilities', 1);
        Http::assertSentCount(5);
    }

    public function test_total_failure_returns_502_and_preserves_associations(): void
    {
        $property = $this->listing();
        $existing = $this->association($property, 'safety', 'old-police');
        Http::fake([GooglePlacesService::ENDPOINT => Http::response(['error' => ['message' => 'test-server-key']], 429)]);

        $this->actingAs($property->landlordProfile->user)->post($this->url($property))
            ->assertStatus(502)->assertSee('5 categories failed')->assertDontSee('test-server-key');

        $this->assertModelExists($existing);
        Http::assertSentCount(5);
    }

    public function test_guests_and_other_landlords_cannot_trigger_searches(): void
    {
        $property = $this->listing();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response()]);
        $this->post($this->url($property))->assertRedirectToRoute('login');
        $other = LandlordProfile::factory()->create()->user;

        $this->actingAs($other)->post($this->url($property))->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_tenants_and_restricted_owners_cannot_trigger_searches(): void
    {
        $property = $this->listing();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response()]);
        $this->actingAs(User::factory()->create())->post($this->url($property))->assertForbidden();
        $property->forceFill(['status' => 'suspended'])->save();

        $this->actingAs($property->landlordProfile->user)->post($this->url($property))->assertForbidden();

        Http::assertNothingSent();
    }

    public function test_missing_key_and_missing_coordinates_show_validation_errors_without_searches(): void
    {
        $property = $this->listing();
        config(['google-maps.server_key' => '']);
        Http::fake([GooglePlacesService::ENDPOINT => Http::response()]);
        $this->actingAs($property->landlordProfile->user)->from(route('landlord.properties.show', $property))
            ->post($this->url($property))->assertSessionHasErrors('facilities');
        $this->travel(61)->seconds();
        config(['google-maps.server_key' => 'test-server-key']);
        $property->forceFill(['latitude' => null])->save();

        $this->post($this->url($property))->assertSessionHasErrors('latitude');

        Http::assertNothingSent();
    }

    public function test_concurrent_and_repeated_searches_are_rejected_before_http(): void
    {
        $property = $this->listing();
        $lock = Cache::lock('nearby-detection:'.$property->id, 60);
        $lock->get();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}', 200, ['Content-Type' => 'application/json'])]);
        $this->actingAs($property->landlordProfile->user)->post($this->url($property))->assertStatus(409);
        Http::assertNothingSent();
        $lock->release();
        $this->post($this->url($property))->assertOk();

        $this->post($this->url($property))->assertTooManyRequests();

        Http::assertSentCount(5);
    }

    public function test_property_page_never_searches_on_get(): void
    {
        $property = $this->listing();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response()]);

        $this->actingAs($property->landlordProfile->user)->get(route('landlord.properties.show', $property))
            ->assertOk()->assertSee('Detect Nearby Facilities')->assertDontSee('test-server-key');

        Http::assertNothingSent();
    }

    public function test_changed_coordinates_do_not_save_stale_results(): void
    {
        $property = $this->listing();
        $existing = $this->association($property, 'shopping', 'keep-me');
        Http::fake([GooglePlacesService::ENDPOINT => function () use ($property) {
            $property->forceFill(['latitude' => 4])->save();

            return Http::response('{}', 200, ['Content-Type' => 'application/json']);
        }]);

        $this->actingAs($property->landlordProfile->user)->post($this->url($property))->assertSessionHasErrors('facilities');

        $this->assertModelExists($existing);
        Http::assertSentCount(5);
    }

    public function test_public_page_excludes_identifier_only_associations_and_makes_no_search(): void
    {
        // Match the existing location tests' isolated fixture for historical schema drift.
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
        $property = $this->listing();
        $this->association($property, 'shopping', 'private-id');
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $response = $this->get(route('properties.show', $property));

        $response->assertOk()->assertSee('No nearby facilities have been recorded')->assertDontSee('private-id');
        $this->assertCount(0, $response->viewData('property')->nearbyFacilities);
        Http::assertNothingSent();
    }

    public function test_account_limit_applies_across_properties(): void
    {
        $property = $this->listing();
        $owner = $property->landlordProfile->user;
        $others = Property::factory()->count(3)->for($owner->landlordProfile)->create();
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);
        $this->actingAs($owner)->post($this->url($property))->assertOk();
        $this->post($this->url($others[0]))->assertOk();
        $this->post($this->url($others[1]))->assertOk();

        $this->post($this->url($others[2]))->assertTooManyRequests();

        Http::assertSentCount(15);
    }

    public function test_failed_database_write_rolls_back_deletions_and_returns_friendly_error(): void
    {
        $property = $this->listing();
        $existing = $this->association($property, 'transportation', 'keep-me');
        $existing->forceFill(['distance_meters' => 125])->save();
        Schema::table('nearby_facilities', function (Blueprint $table): void {
            $table->unsignedInteger('distance_meters')->nullable(false)->change();
        });
        Http::fake([GooglePlacesService::ENDPOINT => fn (Request $request) => Http::response(['places' => [
            ['id' => 'new-id', 'types' => [$request['includedTypes'][0]]],
        ]])]);

        $response = $this->actingAs($property->landlordProfile->user)->post($this->url($property));

        $response->assertRedirectToRoute('landlord.properties.show', $property)->assertSessionHasErrors('facilities');
        $this->assertSame('125.00', $existing->fresh()->distance_meters);
        $this->assertDatabaseCount('nearby_facilities', 1);
        Http::assertSentCount(5);
    }

    public function test_unknown_distance_is_displayed_without_inventing_zero(): void
    {
        config(['google-maps.browser_key' => '']);
        $property = Property::factory()->make(['landlord_profile_id' => 1]);
        $property->id = 1;
        $landlord = LandlordProfile::factory()->make(['user_id' => 1]);
        $landlord->setRelation('user', User::factory()->make());
        $property->setRelation('landlordProfile', $landlord);
        $facility = new NearbyFacility;
        $facility->forceFill(['name' => 'Manual facility', 'category' => 'shopping', 'distance_meters' => null]);
        $property->setRelation('nearbyFacilities', collect([$facility]));
        $property->setRelation('images', collect());
        $property->setRelation('rules', null);
        $property->setRelation('liveabilityScoreRecord', null);
        $matchResult = app(PropertyMatchingService::class)->match($property, []);
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $view = $this->view('properties.show', ['property' => $property, 'filters' => [], 'matchResult' => $matchResult]);

        $view->assertSee('Distance not calculated')->assertDontSee('0.00 km');
        $this->assertNull($facility->distance_meters);
        $this->assertNull($matchResult['match_percentage']);
        Http::assertNothingSent();
    }
}
