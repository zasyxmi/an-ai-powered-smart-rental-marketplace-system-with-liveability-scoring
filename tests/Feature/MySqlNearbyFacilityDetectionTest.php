<?php

namespace Tests\Feature;

use App\Models\NearbyFacility;
use App\Models\Property;
use App\Services\GooglePlacesService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MySqlNearbyFacilityDetectionTest extends TestCase
{
    private ?string $testDatabase = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('RUN_MYSQL_FACILITY_TESTS') !== '1') {
            $this->markTestSkipped('Set RUN_MYSQL_FACILITY_TESTS=1 to verify against an isolated MySQL database.');
        }
        $connection = config('database.connections.mysql');
        $source = getenv('MYSQL_FACILITY_SOURCE') ?: 'smart_rental';
        if (! preg_match('/^[a-zA-Z0-9_]+$/', $source)) {
            throw new RuntimeException('Unsupported source schema name.');
        }
        $this->testDatabase = 'smart_rental_facility_test_'.bin2hex(random_bytes(6));
        config(['database.connections.facility_admin' => array_replace($connection, ['url' => null, 'database' => null])]);
        DB::connection('facility_admin')->statement('CREATE DATABASE `'.$this->testDatabase.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        foreach (['users', 'landlord_profiles', 'properties', 'nearby_facilities', 'liveability_scores', 'property_rules', 'property_images', 'property_views', 'tenant_profiles', 'rental_applications', 'rentals'] as $table) {
            DB::connection('facility_admin')->statement('CREATE TABLE `'.$this->testDatabase.'`.`'.$table.'` LIKE `'.$source.'`.`'.$table.'`');
        }
        config(['database.connections.facility_test' => array_replace($connection, ['url' => null, 'database' => $this->testDatabase]),
            'database.default' => 'facility_test', 'google-maps.server_key' => 'test-server-key']);
        (require database_path('migrations/2026_11_19_100212_support_flexible_rental_pricing.php'))->up();
        Http::preventStrayRequests();
        Mail::fake();
        $migration = require database_path('migrations/2026_11_17_155207_support_automatic_liveability_scoring.php');
        $migration->up();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->testDatabase !== null) {
                DB::purge('facility_test');
                DB::connection('facility_admin')->statement('DROP DATABASE `'.$this->testDatabase.'`');
                DB::purge('facility_admin');
            }
        } finally {
            parent::tearDown();
        }
    }

    public static function distanceTypes(): array
    {
        return ['live decimal' => ['decimal'], 'legacy unsigned integer' => ['integer']];
    }

    public function test_mysql_persists_scores_and_invalidates_after_location_change(): void
    {
        $property = Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => fn (Request $request) => Http::response(['places' => [
            ['id' => 'place-'.$request['includedTypes'][0], 'types' => [$request['includedTypes'][0]],
                'location' => ['latitude' => 3.0724, 'longitude' => 101.4884]],
        ]])]);

        $this->actingAs($property->landlordProfile->user)->post(route('landlord.properties.nearby.detect', $property))->assertOk();

        $this->assertSame('100.00', $property->fresh()->liveability_score);
        $score = $property->liveabilityScoreRecord;
        $this->assertSame('100.00', $score->overall_score);
        $this->assertSame(100, $score->category_scores['safety']);
        $property->latitude = null;
        $property->save();
        $this->assertNull($property->fresh()->liveability_score);
        $this->assertNull($score->fresh()->calculated_at);
        Http::assertSentCount(5);
    }

    public function test_mysql_saves_haversine_distance_and_invalidates_it_when_origin_changes(): void
    {
        $property = Property::factory()->create()->refresh();
        Http::fake([GooglePlacesService::ENDPOINT => fn (Request $request) => Http::response(['places' => [
            ['id' => 'place-'.$request['includedTypes'][0], 'types' => [$request['includedTypes'][0]],
                'location' => ['latitude' => 3.0734, 'longitude' => 101.4884]],
        ]])]);

        $this->actingAs($property->landlordProfile->user)->post(route('landlord.properties.nearby.detect', $property))->assertOk();

        $this->assertSame(5, $property->nearbyFacilities()->where('distance_meters', 111.20)->count());
        $this->assertSame('111.20', $property->nearbyFacilities()->first()->distance_meters);
        $property->latitude = 4;
        $property->save();
        $this->assertSame(5, $property->nearbyFacilities()->whereNull('distance_meters')->count());
        Http::assertSentCount(5);
    }

    public function test_mysql_public_matching_and_strict_filter_use_detected_distances(): void
    {
        $property = Property::factory()->create();
        Http::fake([GooglePlacesService::ENDPOINT => fn (Request $request) => Http::response(['places' => [
            ['id' => $request['includedTypes'][0], 'types' => [$request['includedTypes'][0]],
                'location' => ['latitude' => 3.0724, 'longitude' => 101.4884]],
        ]])]);
        $this->actingAs($property->landlordProfile->user)->post(route('landlord.properties.nearby.detect', $property))->assertOk();

        $response = $this->get(route('properties.index', ['max_healthcare_distance' => 500, 'preference_mode' => 'strict']));

        $response->assertOk()->assertSee('Match Percentage: 100%')->assertSee('100.00 / 100');
        $this->assertSame([$property->id], $response->viewData('properties')->modelKeys());
        $this->get(route('properties.show', ['property' => $property->id, 'max_healthcare_distance' => 500]))
            ->assertOk()->assertSee('Nearest: 0.00 m');
        Http::assertSentCount(5);
    }

    #[DataProvider('distanceTypes')]
    public function test_mysql_preserves_type_modifiers_and_data_and_saves_detection(string $type): void
    {
        Schema::table('nearby_facilities', function (Blueprint $table) use ($type): void {
            $column = $type === 'decimal' ? $table->decimal('distance_meters', 10, 2) : $table->unsignedInteger('distance_meters');
            $column->nullable(false)->comment('Existing distance')->change();
        });
        $property = Property::factory()->create()->refresh();
        $existing = new NearbyFacility;
        $existing->forceFill(['property_id' => $property->id, 'category' => 'shopping', 'distance_meters' => 125])->save();
        $before = collect(Schema::getColumns('nearby_facilities'))->firstWhere('name', 'distance_meters');
        $migration = require database_path('migrations/2026_11_17_135408_make_distance_meters_nullable_on_nearby_facilities_table.php');
        Http::fake([GooglePlacesService::ENDPOINT => fn (Request $request) => Http::response(['places' => [
            ['id' => 'place-'.$request['includedTypes'][0], 'types' => [$request['includedTypes'][0]]],
        ]])]);

        $migration->up();
        $response = $this->actingAs($property->landlordProfile->user)->post(route('landlord.properties.nearby.detect', $property));

        $response->assertOk();
        $after = collect(Schema::getColumns('nearby_facilities'))->firstWhere('name', 'distance_meters');
        $this->assertSame($before['type'], $after['type']);
        $this->assertSame($before['comment'], $after['comment']);
        $this->assertSame($before['default'], $after['default']);
        $this->assertTrue($after['nullable']);
        $this->assertSame('125.00', $existing->fresh()->distance_meters);
        $this->assertSame(5, $property->nearbyFacilities()->whereNotNull('google_place_id')->whereNull('distance_meters')->count());
        $this->assertDatabaseCount('nearby_facilities', 6);
        Http::assertSentCount(5);
    }

    public function test_mysql_write_failure_is_handled_and_retains_existing_facilities(): void
    {
        Schema::table('nearby_facilities', function (Blueprint $table): void {
            $table->decimal('distance_meters', 10, 2)->nullable(false)->change();
        });
        $property = Property::factory()->create()->refresh();
        $existing = new NearbyFacility;
        $existing->forceFill(['property_id' => $property->id, 'category' => 'transportation', 'google_place_id' => 'keep', 'distance_meters' => 123])->save();
        Http::fake([GooglePlacesService::ENDPOINT => fn (Request $request) => Http::response(['places' => [
            ['id' => 'replacement', 'types' => [$request['includedTypes'][0]]],
        ]])]);

        $response = $this->actingAs($property->landlordProfile->user)->post(route('landlord.properties.nearby.detect', $property));

        $response->assertRedirectToRoute('landlord.properties.show', $property)->assertSessionHasErrors('facilities');
        $this->assertSame('123.00', $existing->fresh()->distance_meters);
        $this->assertDatabaseCount('nearby_facilities', 1);
        Http::assertSentCount(5);
    }
}
