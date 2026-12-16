<?php

namespace Tests\Feature;

use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\Payments\PaymentReconciliationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminUserDetailsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function occupancy(User $tenant, User $landlord, Property $property): Rental
    {
        $application = new RentalApplication;
        $application->forceFill([
            'property_id' => $property->id, 'tenant_profile_id' => $tenant->tenantProfile()->firstOrCreate()->id,
            'status' => 'approved', 'move_in_date' => '2026-10-01', 'duration_months' => 12, 'requested_slots' => 1,
            'submitted_at' => now()->subDays(3), 'reviewed_at' => now()->subDays(2),
        ])->save();

        $rental = new Rental;
        $rental->forceFill([
            'rental_application_id' => $application->id, 'property_id' => $property->id, 'landlord_id' => $landlord->id, 'customer_id' => $tenant->id,
            'status' => 'active', 'currency' => 'MYR', 'monthly_rent' => '360.50', 'start_date' => '2026-10-01',
            'customer_accepted_at' => now()->subDay(), 'activated_at' => now()->subDay(), 'occupied_slots' => 1,
            'agreement_created_at' => now()->subDays(2), 'agreement_snapshot' => ['property' => ['title' => 'Recorded property title'], 'private' => 'sealed agreement secret'],
        ])->save();

        return $rental;
    }

    private function bill(Rental $rental, string $due, int $sequence): RentalPaymentSchedule
    {
        return RentalPaymentSchedule::factory()->create([
            'rental_id' => $rental->id, 'billing_sequence' => $sequence, 'amount_due' => '360.50', 'due_date' => $due,
            'period_start' => CarbonImmutable::parse($due)->startOfMonth(), 'period_end' => CarbonImmutable::parse($due)->endOfMonth(),
        ]);
    }

    public function test_details_authorize_actor_and_target_before_related_access(): void
    {
        $admin = User::factory()->admin()->create();
        $tenant = User::factory()->tenant()->create(['name' => '<script>Tenant</script>', 'account_status' => 'legacy']);
        $landlord = User::factory()->landlord()->create();
        $unsupported = User::factory()->create(['role' => 'service']);
        $url = route('admin.users.show', $tenant);
        $this->get($url)->assertRedirectToRoute('admin.login');
        $this->actingAs(User::factory()->tenant()->create())->get($url)->assertForbidden();
        $this->actingAs($landlord)->get($url)->assertForbidden();
        $this->actingAs($admin)->get($url)->assertOk()->assertSee('<script>Tenant</script>')
            ->assertDontSee('<script>Tenant</script>', false)->assertSee('Unavailable')->assertDontSee($tenant->password);
        foreach ([$admin->id, $unsupported->id, 99999] as $target) {
            $this->get(route('admin.users.show', $target))->assertNotFound();
        }
        $this->getJson(route('admin.users.show', ['user' => $tenant->id, 'section' => 'properties']))->assertUnprocessable();
        $this->getJson(route('admin.users.show', ['user' => $tenant->id, 'back' => ['url' => 'https://example.test']]))->assertUnprocessable();
        $this->get(route('admin.users.show', ['user' => $tenant->id, 'section' => 'bills']))->assertOk()->assertSee('No rental bills.');
        $this->get(route('admin.users.show', ['user' => $tenant->id, 'back' => ['q' => 'Tenant', 'page' => 2]]))->assertOk()
            ->assertSee(e(route('admin.users.index', ['q' => 'Tenant', 'page' => 2])), false);
    }

    public function test_financial_sections_use_verified_credit_and_historical_landlord(): void
    {
        Http::fake([]);
        $this->travelTo(CarbonImmutable::parse('2026-11-29 10:00', 'Asia/Kuala_Lumpur'));
        $tenant = User::factory()->tenant()->create();
        $otherTenant = User::factory()->tenant()->create();
        $landlord = User::factory()->landlord()->create();
        $property = Property::factory()->create(['title' => 'Current property title', 'monthly_rent' => '800.00']);
        $currentOwner = $property->landlordProfile->user;
        $rental = $this->occupancy($tenant, $landlord, $property);
        $this->occupancy($otherTenant, $currentOwner, $property);
        $paid = $this->bill($rental, '2026-10-15', 1);
        $this->bill($rental, '2026-11-15', 2);
        $this->bill($rental, '2026-12-15', 3);
        $attempt = PaymentTransaction::factory()->create(['rental_bill_id' => $paid->id, 'status' => 'pending',
            'provider_bill_code' => 'SYNTHETIC1', 'allocation_snapshot' => ['commission_minor' => 123, 'landlord_minor' => 35927]]);
        $this->assertSame('verified', app(PaymentReconciliationService::class)->apply($attempt, [[
            'provider_reference' => 'SYNTHETIC-REFERENCE', 'provider_status' => '1', 'amount_minor' => 36050,
            'reference_matches' => true, 'channel' => 'FPX B2C',
        ]], 'verified'));
        PaymentTransaction::factory()->create(['rental_bill_id' => $paid->id, 'status' => 'successful', 'paid_at' => now(), 'verified_at' => now()]);

        $this->actingAs(User::factory()->admin()->create());
        $request = fn (User $user, string $section) => $this->get(route('admin.users.show', ['user' => $user->id, 'section' => $section]))->assertOk();
        $summary = $request($tenant, 'overview')->viewData('summary');
        $this->assertSame(1, $summary['Active tenancies']);
        $this->assertSame('RM 360.50', $summary['Outstanding rent']);
        $this->assertSame('RM 360.50', $summary['Future rental commitments']);
        $this->assertSame('RM 360.50', $summary['Verified Sandbox payments']);
        $request($tenant, 'tenancies')->assertSee('Recorded property title')->assertSee('MYR 360.50')->assertDontSee('sealed agreement secret')->assertDontSee('800.00');
        $this->assertSame(3, $request($tenant, 'bills')->viewData('records')->total());
        $this->assertSame(0, $request($otherTenant, 'payments')->viewData('records')->total());
        $this->assertSame(0, $request($currentOwner, 'payments')->viewData('records')->total());
        $response = $request($landlord, 'payments')->assertSee('RM 359.27')->assertSee('RM 1.23')
            ->assertSee('Sandbox figures are for demonstration.')->assertDontSee('SYNTHETIC-REFERENCE');
        $this->assertSame(1, $response->viewData('records')->total());
        $request($landlord, 'properties')->assertSee('No owned properties.');
        $request($currentOwner, 'properties')->assertSee('Current property title');

        $events = $request($tenant, 'activities')->viewData('activities');
        $this->assertSame(1, $events->where('category', 'payment')->count());
        $this->assertSame($events->sortByDesc('at')->pluck('id')->all(), $events->pluck('id')->all());
        $this->assertCount($events->count(), $events->unique('id'));
        $this->assertLessThanOrEqual(8, $events->count());
        Http::assertNothingSent();
    }

    public function test_application_pagination_and_recent_feed_stay_scoped(): void
    {
        $tenant = User::factory()->tenant()->create();
        $other = User::factory()->tenant()->create();
        $property = Property::factory()->create(['title' => 'Scoped property']);
        $unrelated = Property::factory()->create(['title' => 'Unrelated property']);
        foreach ([[$tenant, $property, 12], [$other, $unrelated, 1]] as [$owner, $listing, $count]) {
            for ($i = 0; $i < $count; $i++) {
                (new RentalApplication)->forceFill(['property_id' => $listing->id, 'tenant_profile_id' => $owner->tenantProfile()->firstOrCreate()->id,
                    'status' => 'pending', 'move_in_date' => '2027-01-01', 'duration_months' => 12, 'requested_slots' => 1,
                    'submitted_at' => now()->subHour()])->save();
            }
        }

        $this->actingAs(User::factory()->admin()->create());
        $response = $this->get(route('admin.users.show', ['user' => $tenant->id, 'section' => 'applications', 'record_page' => 2, 'account' => $other->id]))
            ->assertOk()->assertSee('Scoped property')->assertDontSee('Unrelated property');
        $this->assertSame(12, $response->viewData('records')->total());
        $this->assertSame(2, $response->viewData('records')->count());
        $events = $this->get(route('admin.users.show', ['user' => $tenant->id, 'section' => 'activities']))->assertOk()->viewData('activities');
        $this->assertCount(8, $events);
        $this->assertNotContains('submission:'.RentalApplication::max('id'), $events->pluck('id'));
    }
}
