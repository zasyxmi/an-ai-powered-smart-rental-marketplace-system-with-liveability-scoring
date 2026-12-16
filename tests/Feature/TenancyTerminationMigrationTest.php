<?php

namespace Tests\Feature;

use App\Models\Rental;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TenancyTerminationMigrationTest extends TestCase
{
    public function test_preview_and_migration_preserve_existing_tenancy_dates_and_complete_partial_provider_schema(): void
    {
        Schema::create('users', fn (Blueprint $table) => $table->id());
        Schema::create('rentals', function (Blueprint $table): void {
            $table->id();
            $table->date('actual_end_date')->nullable();
            $table->dateTime('terminated_at')->nullable();
        });
        Schema::create('provider_payments', function (Blueprint $table): void {
            $table->id();
            $table->char('recognition_key', 64)->nullable();
        });
        $original = ['actual_end_date' => '2026-12-10', 'terminated_at' => '2026-12-11 12:00:00'];
        DB::table('rentals')->insert($original);
        $migration = require database_path('migrations/2026_12_15_000010_create_tenancy_terminations.php');

        $queries = DB::connection()->pretend(fn () => $migration->up());
        $sql = implode(' ', array_column($queries, 'query'));
        $this->assertStringNotContainsString('actual_end_date', $sql);
        $this->assertStringNotContainsString('terminated_at', $sql);
        $this->assertStringContainsString('provider_payments_recognition_key_unique', $sql);
        $this->assertFalse(Schema::hasTable('tenancy_terminations'));

        $migration->up();

        $this->assertDatabaseHas('rentals', $original + ['termination_billing_cutoff' => null]);
        $this->assertTrue(Schema::hasIndex('provider_payments', ['recognition_key'], 'unique'));
        $this->assertTrue(Schema::hasIndex('tenancy_terminations', ['active_rental_id'], 'unique'));
        $this->assertTrue(Schema::hasTable('tenancy_termination_events'));
        $legacy = (new Rental)->forceFill($original + ['status' => 'terminated']);
        $this->assertFalse($legacy->coversRentalPeriod('2026-12-01'));
        $this->assertFalse($legacy->excludesRentalPeriod('2026-12-12'));
    }
}
