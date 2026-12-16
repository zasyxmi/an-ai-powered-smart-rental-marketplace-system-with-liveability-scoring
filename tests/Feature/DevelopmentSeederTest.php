<?php

namespace Tests\Feature;

use App\Models\LiveabilityScore;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevelopmentSeeder;
use Database\Seeders\NotificationSeeder;
use Database\Seeders\PaymentSeeder;
use Database\Seeders\PropertySeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class DevelopmentSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Seeder write tests require SQLite :memory:; they must never run against smart_rental.');
        }
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->travelTo('2026-10-13 12:00:00');
    }

    public function test_complete_seed_is_repeatable_and_preserves_unrelated_users(): void
    {
        $unrelated = User::factory()->create(['email' => 'unrelated@example.test']);
        $this->seed(DatabaseSeeder::class);
        $before = [];
        foreach (array_keys(DevelopmentSeeder::COUNTS) as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->pluck('id')->all();
        }
        $password = User::where('email', 'admin@smart-rental.test')->sole()->password;

        $this->seed(DatabaseSeeder::class);

        foreach (DevelopmentSeeder::COUNTS as $table => $expected) {
            $this->assertDatabaseCount($table, $expected + ($table === 'users' ? 1 : 0));
            $this->assertSame($before[$table], DB::table($table)->orderBy('id')->pluck('id')->all(), $table);
        }
        $this->assertModelExists($unrelated);
        $this->assertSame($password, User::where('email', 'admin@smart-rental.test')->sole()->password);
    }

    public function test_production_refuses_default_and_individual_seeders(): void
    {
        $classes = [
            DatabaseSeeder::class, UserSeeder::class,
            PaymentSeeder::class, PropertySeeder::class,
            NotificationSeeder::class,
        ];

        foreach ($classes as $class) {
            app()->instance('env', 'production');
            try {
                app($class)->run();
                $this->fail('Production seeding was allowed for '.$class);
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Production is always refused', $exception->getMessage());
            } finally {
                app()->instance('env', 'testing');
            }
        }

        $this->assertDatabaseCount('users', 0);
    }

    public function test_nonlocal_environment_refuses_development_credentials(): void
    {
        app()->instance('env', 'staging');

        try {
            app(DatabaseSeeder::class)->run();
            $this->fail('Staging seeding was allowed');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('only allow local MySQL smart_rental', $exception->getMessage());
        } finally {
            app()->instance('env', 'testing');
        }

        $this->assertDatabaseCount('users', 0);
    }

    public function test_seed_transaction_rolls_back_when_a_later_step_fails(): void
    {
        $seeder = new class extends DevelopmentSeeder
        {
            protected function seed(): void
            {
                $this->call(UserSeeder::class);
                throw new RuntimeException('Deliberate fixture failure');
            }
        };

        try {
            $seeder->run();
            $this->fail('Expected a fixture failure');
        } catch (RuntimeException $exception) {
            $this->assertSame('Deliberate fixture failure', $exception->getMessage());
        }

        $this->assertDatabaseCount('users', 0);
    }

    public function test_overbooking_is_refused_and_existing_records_survive_rollback(): void
    {
        $this->seed(DatabaseSeeder::class);
        $property = Property::where('title', 'Furnished student room in Seksyen 7')->sole();
        $application = RentalApplication::factory()->approved()->for($property, 'property')->create(['requested_slots' => 2]);
        $extra = Rental::factory()->for($application, 'rentalApplication')->create();

        try {
            $this->seed(DatabaseSeeder::class);
            $this->fail('Expected overbooking to be rejected');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('would overbook', $exception->getMessage());
        }

        $this->assertModelExists($extra);
        $this->assertSame(3, Rental::where('status', 'active')->count());
        $this->assertSame(1, $property->fresh()->occupied_slots);
        $this->assertSame(0, $property->fresh()->reserved_slots);
    }

    public function test_factory_defaults_do_not_activate_unpaid_rentals(): void
    {
        $rental = Rental::factory()->create();
        $payment = Payment::factory()->for($rental, 'rental')->failed()->create();
        $score = LiveabilityScore::factory()->create();

        $this->assertSame('pending_payment', $rental->status);
        $this->assertSame(0, $rental->occupied_slots);
        $this->assertSame('failed', $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertSame('1624.00', $payment->total_amount);
        $this->assertSame('79.40', $score->overall_score);
        $this->assertSame('development_mock', $payment->gateway);
    }
}
