<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\ListingReport;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevelopmentSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Tests\TestCase;

class SeededMarketplaceTest extends TestCase
{
    use LazilyRefreshDatabase {
        refreshDatabase as private refreshMemoryDatabase;
    }

    public function refreshDatabase(): void
    {
        if (config('database.default') === 'mysql') {
            return;
        }
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Seed verification permits only SQLite :memory: or read-only smart_rental.');
        }
        $this->refreshMemoryDatabase();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->assertSame('smart_rental', DB::selectOne('SELECT DATABASE() AS name')->name);
        } else {
            Storage::fake('local');
            $this->travelTo('2026-10-13 12:00:00');
            $this->seed(DatabaseSeeder::class);
        }
    }

    public function test_expected_development_record_counts(): void
    {
        foreach (DevelopmentSeeder::COUNTS as $table => $expected) {
            $this->assertDatabaseCount($table, $expected);
        }
        $this->assertSame(['admin' => 1, 'landlord' => 3, 'tenant' => 8], User::selectRaw('role, COUNT(*) AS total')->groupBy('role')->pluck('total', 'role')->map(fn ($value): int => (int) $value)->sortKeys()->all());
    }

    public function test_accounts_are_verified_hashed_and_have_the_correct_profiles(): void
    {
        foreach (DevelopmentSeeder::accounts() as $email => $fixture) {
            $user = User::where('email', $email)->sole();
            $this->assertSame($fixture['role'], $user->role);
            $this->assertSame('active', $user->account_status);
            $this->assertTrue($user->hasVerifiedEmail());
            $this->assertTrue(Hash::check('SmartRentalDev!2026', $user->password));
            $this->assertSame($fixture['role'] === 'tenant', $user->tenantProfile !== null);
            $this->assertSame($fixture['role'] === 'landlord', $user->landlordProfile !== null);
            if ($fixture['role'] !== 'admin') {
                $otp = $user->otpVerifications()->sole();
                $this->assertNotNull($otp->verified_at);
                $this->assertTrue($otp->expires_at->lessThan('2026-10-01'));
            }
        }
    }

    public function test_every_listing_has_rules_local_images_mock_facilities_and_weighted_scores(): void
    {
        foreach (Property::with(['rules', 'images', 'nearbyFacilities', 'liveabilityScoreRecord', 'landlordProfile.user'])->get() as $property) {
            $this->assertSame('landlord', $property->landlordProfile->user->role);
            $this->assertNotNull($property->rules);
            $this->assertCount(3, $property->images);
            $this->assertSame(1, $property->images->where('is_cover', true)->count());
            foreach ($property->images as $image) {
                $this->assertFileExists(public_path($image->image_path));
                $this->assertStringStartsWith('images/development/', $image->image_path);
            }
            $this->assertCount(5, $property->nearbyFacilities);
            $this->assertSame(['education', 'hospital', 'safety', 'shopping', 'transport'], $property->nearbyFacilities->pluck('category')->sort()->values()->all());
            foreach ($property->nearbyFacilities as $facility) {
                $this->assertSame('development_mock', $facility->source);
                $this->assertStringStartsWith('[MOCK]', $facility->name);
                $this->assertGreaterThan(0, (float) $facility->distance_meters);
            }
            $score = $property->liveabilityScoreRecord;
            $expected = number_format(((float) $score->transport_score * 30 + (float) $score->healthcare_score * 20
                + (float) $score->education_score * 20 + (float) $score->shopping_score * 15
                + (float) $score->safety_score * 15) / 100, 2, '.', '');
            $this->assertSame($expected, $score->overall_score);
            $this->assertSame($expected, $property->liveability_score);
            $weights = $score->calculation_details['weights_percent'];
            ksort($weights);
            $this->assertSame(['education' => 20, 'hospital' => 20, 'safety' => 15, 'shopping' => 15, 'transport' => 30], $weights);
            $this->assertTrue($score->calculation_details['mock']);
            $this->assertSame($score->healthcare_score, number_format($score->category_scores['hospital'], 2, '.', ''));
            $this->assertSame((int) round((float) $property->monthly_rent * 3), $this->cents($property->platform_fee));
            $this->assertSame(2, $property->view_count);
        }
        $this->assertSame('79.60', Property::where('title', 'Furnished student room in Seksyen 7')->sole()->liveability_score);
    }

    public function test_applications_rentals_and_payment_attempts_are_consistent(): void
    {
        $this->assertSame(['approved' => 5, 'cancelled' => 2, 'pending' => 3, 'rejected' => 2], RentalApplication::selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status')->map(fn ($value): int => (int) $value)->sortKeys()->all());
        $this->assertSame(3, Rental::where('status', 'active')->count());
        $this->assertSame(2, Rental::where('status', 'pending_payment')->count());
        $this->assertSame(3, Payment::where('status', 'paid')->count());
        $this->assertSame(2, Payment::where('status', 'failed')->count());
        $this->assertSame(1, Payment::where('status', 'pending')->count());

        foreach (RentalApplication::with(['rental', 'chatThread', 'reviewer', 'property.landlordProfile'])->get() as $application) {
            $approved = $application->status === 'approved';
            $this->assertSame($approved, $application->rental !== null);
            $this->assertSame($approved, $application->chatThread !== null);
            if (in_array($application->status, ['approved', 'rejected'], true)) {
                $this->assertSame($application->property->landlordProfile->user_id, $application->reviewed_by);
            }
        }

        foreach (Payment::with(['rental.tenantProfile', 'rental.rentalApplication'])->get() as $payment) {
            $rental = $payment->rental;
            $this->assertSame($rental->tenantProfile->user_id, $payment->user_id);
            $this->assertSame('approved', $rental->rentalApplication->status);
            $this->assertSame('initial', $payment->payment_type);
            $this->assertSame($this->cents($rental->monthly_rent) + $this->cents($rental->deposit_amount), $this->cents($payment->amount));
            $this->assertSame($this->cents($rental->service_fee), $this->cents($payment->service_fee));
            $this->assertSame($this->cents($payment->amount) + $this->cents($payment->service_fee), $this->cents($payment->total_amount));
            $this->assertSame('MYR', $payment->currency);
            $this->assertSame('development_mock', $payment->gateway);
            $this->assertTrue($payment->gateway_response['mock']);
            $this->assertFalse($payment->gateway_response['external_request_made']);
            if ($payment->status === 'paid') {
                $this->assertNotNull($payment->paid_at);
                $this->assertNull($payment->failed_at);
                $this->assertNotNull($payment->receipt_number);
                $this->assertTrue(Storage::disk('local')->exists($payment->receipt_path));
                $this->assertStringContainsString('NOT A REAL PAYMENT', Storage::disk('local')->get($payment->receipt_path));
            } else {
                $this->assertNull($payment->paid_at);
                $this->assertNull($payment->receipt_path);
                $this->assertSame($payment->status === 'failed', $payment->failed_at !== null);
            }
        }
        $retryRental = Payment::where('payment_reference', 'DEV-APP-03-INITIAL')->sole()->rental;
        $this->assertSame(1, $retryRental->payments()->where('status', 'failed')->count());
        $this->assertSame(1, $retryRental->payments()->where('status', 'paid')->count());
        $this->assertSame(1, $retryRental->occupied_slots);
    }

    public function test_occupancy_reservations_and_available_slots_do_not_overbook(): void
    {
        $availableTotal = 0;
        foreach (Property::with('rentals.rentalApplication')->get() as $property) {
            $occupied = 0;
            $reserved = 0;
            foreach ($property->rentals as $rental) {
                $hasPaidInitial = $rental->payments()->where('payment_type', 'initial')->where('status', 'paid')->exists();
                if ($rental->status === 'active') {
                    $this->assertTrue($hasPaidInitial);
                    $this->assertNotNull($rental->activated_at);
                    $this->assertSame($rental->rentalApplication->requested_slots, $rental->occupied_slots);
                    $occupied += $rental->occupied_slots;
                } else {
                    $this->assertSame('pending_payment', $rental->status);
                    $this->assertFalse($hasPaidInitial);
                    $this->assertSame(0, $rental->occupied_slots);
                    $this->assertNull($rental->activated_at);
                    $reserved += $rental->rentalApplication->requested_slots;
                }
            }
            $this->assertSame($occupied, $property->occupied_slots);
            $this->assertSame($reserved, $property->reserved_slots);
            $available = $property->total_slots - $occupied - $reserved;
            $this->assertGreaterThanOrEqual(0, $available);
            $availableTotal += $available;
        }
        $this->assertSame(3, (int) Property::sum('occupied_slots'));
        $this->assertSame(2, (int) Property::sum('reserved_slots'));
        $this->assertSame(12, $availableTotal);
    }

    public function test_chats_and_notifications_have_valid_participants_and_references(): void
    {
        foreach (ChatThread::with(['rentalApplication.tenantProfile', 'rentalApplication.property.landlordProfile', 'messages'])->get() as $thread) {
            $application = $thread->rentalApplication;
            $this->assertSame('approved', $application->status);
            $this->assertCount(3, $thread->messages);
            $participants = [$application->tenantProfile->user_id, $application->property->landlordProfile->user_id];
            foreach ($thread->messages as $message) {
                $this->assertContains($message->sender_id, $participants);
            }
            $this->assertSame($thread->messages->max('created_at')->format('Y-m-d H:i:s'), $thread->last_message_at->format('Y-m-d H:i:s'));
        }
        foreach (User::with('notifications')->get() as $user) {
            foreach ($user->notifications as $notification) {
                $this->assertTrue($notification->data['mock']);
                $this->assertTrue($notification->notifiable->is($user));
                $this->assertTrue(Uuid::isValid($notification->id));
                if ($notification->type === 'development.chat_message') {
                    $message = ChatMessage::findOrFail($notification->data['chat_message_id']);
                    $this->assertNotSame($message->sender_id, $user->id);
                    $this->assertSame($message->chat_thread_id, $notification->data['chat_thread_id']);
                } elseif ($notification->type === 'development.payment_confirmation') {
                    $this->assertSame('paid', Payment::findOrFail($notification->data['payment_id'])->status);
                } else {
                    $this->assertSame('development.application_update', $notification->type);
                    $application = RentalApplication::findOrFail($notification->data['rental_application_id']);
                    $this->assertSame($application->tenantProfile->user_id, $user->id);
                    $this->assertSame($application->status, $notification->data['status']);
                }
            }
        }
    }

    public function test_reports_cover_the_admin_moderation_states(): void
    {
        $this->assertSame(['dismissed', 'in_review', 'pending', 'resolved'], ListingReport::pluck('status')->sort()->values()->all());
        foreach (ListingReport::with('reviewer')->get() as $report) {
            if ($report->status === 'pending') {
                $this->assertNull($report->reviewer);
            } else {
                $this->assertSame('admin', $report->reviewer->role);
            }
            $this->assertSame(in_array($report->status, ['resolved', 'dismissed'], true), $report->reviewed_at !== null);
        }
        $this->assertSame(2, ListingReport::whereNull('reporter_id')->count());
    }

    public function test_foreign_keys_have_no_orphans(): void
    {
        $keyCount = 0;
        foreach (array_keys(DevelopmentSeeder::COUNTS) as $table) {
            foreach (Schema::getForeignKeys($table) as $foreign) {
                $column = $foreign['columns'][0];
                $parent = $foreign['foreign_table'];
                $parentColumn = $foreign['foreign_columns'][0];
                $orphans = DB::table($table.' as child')->leftJoin($parent.' as parent', 'child.'.$column, '=', 'parent.'.$parentColumn)
                    ->whereNotNull('child.'.$column)->whereNull('parent.'.$parentColumn)->count();
                $this->assertSame(0, $orphans, $table.'.'.$column);
                $keyCount++;
            }
        }
        $this->assertSame(22, $keyCount);
    }

    private function cents(string $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
