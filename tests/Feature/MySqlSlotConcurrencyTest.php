<?php

namespace Tests\Feature;

use App\Http\Controllers\Landlord\RentalApplicationController;
use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MySqlSlotConcurrencyTest extends TestCase
{
    private ?string $isolatedDatabase = null;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('RUN_MYSQL_SLOT_TESTS') !== '1') {
            $this->markTestSkipped('Opt-in MySQL concurrency verification uses a disposable isolated database.');
        }
        $this->isolatedDatabase = 'smart_rental_slot_test_'.bin2hex(random_bytes(6));
        $connection = config('database.connections.mysql');
        config(['database.connections.slot_admin' => array_replace($connection, ['url' => null, 'database' => null])]);
        DB::connection('slot_admin')->statement('CREATE DATABASE `'.$this->isolatedDatabase.'`');
        foreach (['users', 'landlord_profiles', 'tenant_profiles', 'properties', 'rental_applications', 'rentals', 'rental_payment_schedules'] as $table) {
            DB::connection('slot_admin')->statement('CREATE TABLE `'.$this->isolatedDatabase.'`.`'.$table.'` LIKE `smart_rental`.`'.$table.'`');
        }
        config(['database.connections.slot_test' => array_replace($connection, ['url' => null, 'database' => $this->isolatedDatabase]), 'database.default' => 'slot_test']);
        $migration = require database_path('migrations/2026_11_19_085437_reconcile_slot_based_property_capacity.php');
        $migration->up();
        (require database_path('migrations/2026_11_19_100212_support_flexible_rental_pricing.php'))->up();
        Http::preventStrayRequests();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->isolatedDatabase !== null) {
                DB::purge('slot_test');
                DB::connection('slot_admin')->statement('DROP DATABASE `'.$this->isolatedDatabase.'`');
                DB::purge('slot_admin');
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_parallel_approvals_cannot_reserve_more_than_one_remaining_slot(): void
    {
        $property = Property::factory()->create(['total_slots' => 1]);
        $ids = [];
        for ($i = 0; $i < 2; $i++) {
            $profile = User::factory()->create()->tenantProfile()->create([]);
            $application = new RentalApplication;
            $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'move_in_date' => today()->addMonth(), 'duration_months' => 12, 'requested_slots' => 1, 'status' => 'pending', 'submitted_at' => now()])->save();
            $ids[] = $application->id;
        }
        $ownerId = $property->landlordProfile->user_id;
        $configuration = config('database.connections.slot_test');
        $worker = static function (int $applicationId) use ($ownerId, $configuration): \Closure {
            return static function () use ($applicationId, $ownerId, $configuration): int {
                config(['database.connections.slot_worker' => $configuration, 'database.default' => 'slot_worker']);
                DB::purge('slot_worker');
                Http::preventStrayRequests();
                RentalApplication::updated(static function (RentalApplication $application): void {
                    if ($application->status === 'approved') {
                        usleep(200000);
                    }
                });
                $request = Request::create('/landlord/applications/'.$applicationId, 'PATCH', ['decision' => 'approve']);
                $request->setUserResolver(static fn () => User::findOrFail($ownerId));
                try {
                    return app(RentalApplicationController::class)->update($request, $applicationId)->getStatusCode();
                } catch (HttpException $exception) {
                    return $exception->getStatusCode();
                }
            };
        };
        $results = Concurrency::driver('process')->run([$worker($ids[0]), $worker($ids[1])]);
        sort($results);
        $this->assertSame([302, 409], $results);
        $this->assertSame(1, RentalApplication::where('status', 'approved')->count());
        $this->assertSame(1, RentalApplication::where('status', 'pending')->count());
        $this->assertSame(1, $property->fresh()->reserved_slots);
        $this->assertSame('full', $property->fresh()->status);
    }
}
