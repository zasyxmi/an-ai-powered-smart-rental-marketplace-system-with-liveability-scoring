<?php

namespace Tests\Feature;

use App\Models\Property;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class NearbyFacilityDistanceMigrationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Migration tests require SQLite :memory:.');
        }
    }

    public function test_migration_preserves_type_and_data_and_accepts_unknown_distance(): void
    {
        Schema::table('nearby_facilities', function (Blueprint $table): void {
            $table->decimal('distance_meters', 10, 2)->nullable(false)->change();
        });
        $property = Property::factory()->create();
        $id = DB::table('nearby_facilities')->insertGetId(['property_id' => $property->id, 'category' => 'shopping', 'distance_meters' => 123.45]);
        $type = Schema::getColumnType('nearby_facilities', 'distance_meters', true);
        $migration = require database_path('migrations/2026_11_17_135408_make_distance_meters_nullable_on_nearby_facilities_table.php');

        $migration->up();

        $this->assertSame($type, Schema::getColumnType('nearby_facilities', 'distance_meters', true));
        $this->assertDatabaseHas('nearby_facilities', ['id' => $id, 'distance_meters' => 123.45]);
        DB::table('nearby_facilities')->insert(['property_id' => $property->id, 'category' => 'safety', 'google_place_id' => 'unknown-distance']);
        $this->assertDatabaseHas('nearby_facilities', ['google_place_id' => 'unknown-distance', 'distance_meters' => null]);
        $migration->down();
        $this->assertDatabaseHas('nearby_facilities', ['google_place_id' => 'unknown-distance', 'distance_meters' => null]);
    }
}
