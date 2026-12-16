<?php

namespace Tests\Feature;

use App\Models\LandlordProfile;
use App\Models\NearbyFacility;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\GooglePlacesService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PropertyLocationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Location write tests require SQLite :memory:.');
        }
        config(['google-maps.browser_key' => '', 'google-maps.map_id' => 'DEMO_MAP_ID']);
        Mail::fake();
        Http::preventStrayRequests();
        Storage::fake('public');
        // Match the existing marketplace test's isolated compatibility fixture.
        Schema::table('property_rules', function (Blueprint $table): void {
            foreach (['visitors_allowed', 'cooking_allowed'] as $column) {
                if (! Schema::hasColumn('property_rules', $column)) {
                    $table->boolean($column)->default(true);
                }
            }
            if (! Schema::hasColumn('property_rules', 'minimum_stay_months')) {
                $table->unsignedInteger('minimum_stay_months')->default(1);
            }
        });
        Schema::table('property_views', function (Blueprint $table): void {
            if (! Schema::hasColumn('property_views', 'session_id')) {
                $table->string('session_id')->nullable();
            }
            if (! Schema::hasColumn('property_views', 'user_agent')) {
                $table->text('user_agent')->nullable();
            }
            foreach (['created_at', 'updated_at'] as $column) {
                if (! Schema::hasColumn('property_views', $column)) {
                    $table->timestamp($column)->nullable();
                }
            }
        });
        Schema::table('property_images', function (Blueprint $table): void {
            if (! Schema::hasColumn('property_images', 'is_cover')) {
                $table->boolean('is_cover')->default(false);
            }
        });
    }

    private function payload(): array
    {
        return ['title' => 'Shah Alam room', 'description' => 'Development room.', 'property_type' => 'room',
            'address' => '12 Jalan Kristal', 'city' => 'Shah Alam', 'state' => 'Selangor', 'postcode' => '40000',
            'latitude' => '3.0724000', 'longitude' => '101.4884000', 'monthly_rent' => '800.00', 'platform_fee' => '24.00', 'total_slots' => 4,
            'rules' => ['smoking_allowed' => 0, 'pets_allowed' => 0, 'visitors_allowed' => 1, 'cooking_allowed' => 1, 'minimum_stay_months' => 6]];
    }

    public function test_saving_changed_location_invalidates_facility_distances_without_searching(): void
    {
        $owner = LandlordProfile::factory()->create()->user;
        $property = Property::factory()->for($owner->landlordProfile)->create(['liveability_score' => 75])->refresh();
        $facility = new NearbyFacility;
        $facility->forceFill(['property_id' => $property->id, 'category' => 'shopping', 'google_place_id' => 'keep', 'distance_meters' => 125])->save();
        $payload = $this->payload();
        $payload['latitude'] = '3.0824000';
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $this->actingAs($owner)->put(route('landlord.properties.update', $property), $payload)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNull($facility->fresh()->distance_meters);
        $this->assertSame('keep', $facility->fresh()->google_place_id);
        $this->assertNull($property->fresh()->liveability_score);
        Http::assertNothingSent();
    }

    public function test_property_form_cannot_change_scores_when_coordinates_are_unchanged(): void
    {
        $owner = LandlordProfile::factory()->create()->user;
        $property = Property::factory()->for($owner->landlordProfile)->create(['liveability_score' => 75]);
        $payload = $this->payload() + ['liveability_score' => 100, 'overall_score' => 100, 'category_scores' => ['safety' => 100]];
        Http::fake([GooglePlacesService::ENDPOINT => Http::response('{}')]);

        $this->actingAs($owner)->put(route('landlord.properties.update', $property), $payload)->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('75.00', $property->fresh()->liveability_score);
        $this->assertDatabaseCount('liveability_scores', 0);
        Http::assertNothingSent();
    }

    public function test_landlord_can_create_coordinates_rules_and_image_without_maps_or_changing_protected_fields(): void
    {
        $owner = LandlordProfile::factory()->create()->user;
        $image = UploadedFile::fake()->createWithContent('room.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aFOsAAAAASUVORK5CYII='));
        $data = $this->payload() + ['images' => [$image], 'status' => 'suspended', 'occupied_slots' => 99, 'liveability_score' => 100];

        $response = $this->actingAs($owner)->post(route('landlord.properties.store'), $data);

        $response->assertSessionHasNoErrors()->assertRedirect();
        $property = Property::sole();
        $this->assertSame('3.0724000', $property->latitude);
        $this->assertSame('101.4884000', $property->longitude);
        $this->assertSame($owner->landlordProfile->id, $property->landlord_profile_id);
        $this->assertSame('active', $property->status);
        $this->assertSame(0, $property->occupied_slots);
        $this->assertNull($property->liveability_score);
        $this->assertSame(6, $property->rules->minimum_stay_months);
        Storage::disk('public')->assertExists($property->images->sole()->image_path);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_edit_loads_saved_coordinates_and_update_preserves_business_fields(): void
    {
        $property = Property::factory()->create(['latitude' => '3.0724000', 'longitude' => '101.4884000', 'total_slots' => 4,
            'occupied_slots' => 1, 'reserved_slots' => 1, 'status' => 'inactive', 'liveability_score' => '79.40']);
        $this->createOccupancySources($property);
        $this->actingAs($property->landlordProfile->user)->get(route('landlord.properties.edit', $property))
            ->assertOk()->assertSee('value="3.0724000"', false)->assertSee('value="101.4884000"', false)->assertSee('data-editable="true"', false);

        $this->put(route('landlord.properties.update', $property), array_replace($this->payload(), ['latitude' => '3.1000000', 'longitude' => '101.6000000',
            'status' => 'active', 'occupied_slots' => 0, 'reserved_slots' => 0, 'liveability_score' => 100]))->assertSessionHasNoErrors()->assertRedirect();

        $property->refresh();
        $this->assertSame('3.1000000', $property->latitude);
        $this->assertSame('101.6000000', $property->longitude);
        $this->assertSame('inactive', $property->status);
        $this->assertSame(1, $property->occupied_slots);
        $this->assertSame(1, $property->reserved_slots);
        $this->assertNull($property->liveability_score);
    }

    public static function invalidCoordinates(): array
    {
        return ['north' => ['latitude', '90.1'], 'south' => ['latitude', '-90.1'], 'east' => ['longitude', '180.1'],
            'west' => ['longitude', '-180.1'], 'non-numeric' => ['latitude', 'NaN'], 'nested' => ['longitude', ['101']],
            'precision' => ['latitude', '3.12345678'], 'missing latitude' => ['latitude', ''], 'missing longitude' => ['longitude', '']];
    }

    #[DataProvider('invalidCoordinates')]
    public function test_invalid_coordinates_fail_without_writing_and_keep_old_input(string $field, mixed $value): void
    {
        $owner = LandlordProfile::factory()->create()->user;

        $response = $this->actingAs($owner)->from(route('landlord.properties.create'))->post(route('landlord.properties.store'), array_replace($this->payload(), [$field => $value]));

        $response->assertRedirect(route('landlord.properties.create'))->assertSessionHasErrors($field)->assertSessionHasInput('address', '12 Jalan Kristal');
        $this->assertDatabaseCount('properties', 0);
    }

    public function test_validation_error_repopulates_coordinates_and_manual_address(): void
    {
        $owner = LandlordProfile::factory()->create()->user;
        $this->actingAs($owner)->from(route('landlord.properties.create'))->post(route('landlord.properties.store'), array_replace($this->payload(), ['title' => '']))
            ->assertSessionHasErrors('title');

        $this->get(route('landlord.properties.create'))->assertOk()->assertSee('value="3.0724000"', false)
            ->assertSee('value="101.4884000"', false)->assertSee('value="12 Jalan Kristal"', false);
    }

    public function test_both_coordinates_can_be_blank_for_manual_address_entry(): void
    {
        $owner = LandlordProfile::factory()->create()->user;

        $this->actingAs($owner)->post(route('landlord.properties.store'), array_replace($this->payload(), ['latitude' => '', 'longitude' => '']))
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNull(Property::sole()->latitude);
        $this->assertNull(Property::sole()->longitude);
    }

    public function test_other_landlord_cannot_load_or_change_coordinates(): void
    {
        $property = Property::factory()->create();
        $before = $property->refresh()->getAttributes();
        $other = LandlordProfile::factory()->create()->user;

        $this->actingAs($other)->get(route('landlord.properties.edit', $property))->assertNotFound();
        $this->put(route('landlord.properties.update', $property), $this->payload())->assertNotFound();

        $this->assertSame($before, $property->refresh()->getAttributes());
    }

    public function test_public_map_is_read_only_and_uses_saved_coordinates(): void
    {
        $property = Property::factory()->create(['latitude' => '3.0724000', 'longitude' => '101.4884000']);

        $this->get(route('properties.show', $property))->assertOk()->assertSee('data-editable="false"', false)
            ->assertSee('data-latitude="3.0724000"', false)->assertSee('data-longitude="101.4884000"', false)
            ->assertDontSee('data-location-search-button', false)->assertDontSee('name="latitude"', false)->assertSee('cannot be moved here');
    }

    public function test_missing_key_keeps_manual_form_available(): void
    {
        $owner = LandlordProfile::factory()->create()->user;

        $this->actingAs($owner)->get(route('landlord.properties.create'))->assertOk()->assertSee('Google Maps is not configured.')
            ->assertSee('name="latitude"', false)->assertSee('name="address"', false)->assertSee('js/property-location.js');

        Http::assertNothingSent();
    }

    public function test_configured_map_uses_config_and_loads_one_local_module_without_server_api_calls(): void
    {
        config(['google-maps.browser_key' => 'synthetic-test-configuration', 'google-maps.map_id' => 'test-map-id']);
        $owner = LandlordProfile::factory()->create()->user;

        $response = $this->actingAs($owner)->get(route('landlord.properties.create'));

        $response->assertOk()->assertSee('Loading location map')->assertSee('data-map-id="test-map-id"', false);
        $this->assertSame(1, substr_count($response->getContent(), 'src="'.asset('js/property-location.js').'"'));
        Http::assertNothingSent();
    }

    private function createOccupancySources(Property $property): void
    {
        foreach (['occupied_slots', 'reserved_slots'] as $kind) {
            $count = (int) $property->{$kind};
            if ($count === 0) {
                continue;
            }
            $profile = User::factory()->create()->tenantProfile()->create([]);
            $application = new RentalApplication;
            $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'move_in_date' => today(), 'duration_months' => 12, 'requested_slots' => $count, 'status' => 'approved', 'submitted_at' => now()])->save();
            if ($kind === 'occupied_slots') {
                $rental = new Rental;
                $rental->forceFill(['rental_application_id' => $application->id, 'start_date' => today(), 'monthly_rent' => $property->monthly_rent, 'occupied_slots' => $count, 'status' => 'active'])->save();
            }
        }
    }
}
