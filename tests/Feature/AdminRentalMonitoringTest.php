<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminRentalMonitoringTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_only_active_admins_can_monitor_and_endpoints_are_read_only(): void
    {
        foreach (['admin.applications.index', 'admin.tenancies.index'] as $name) {
            $this->get(route($name))->assertRedirect(route('admin.login'));
        }
        foreach (['tenant', 'landlord'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]));
            $this->get('/admin/applications/1')->assertForbidden();
            $this->get('/admin/tenancies/1')->assertForbidden();
        }
        $this->actingAs(User::factory()->admin()->create());
        $this->get('/admin/applications/9999')->assertNotFound();
        $this->get('/admin/tenancies/9999')->assertNotFound();
        $this->post('/admin/applications/1')->assertMethodNotAllowed();
        $this->patch('/admin/tenancies/1')->assertMethodNotAllowed();
    }

    public function test_application_filters_use_historical_landlord_and_submission_day_in_malaysia(): void
    {
        Http::fake([]);
        $property = Property::factory()->create(['title' => 'Application listing']);
        $original = User::factory()->landlord()->create(['name' => 'Original Owner']);
        $profile = $original->landlordProfile()->create([]);
        $tenant = User::factory()->tenant()->create(['name' => '<script>Applicant</script>']);
        $application = $this->application($property, $tenant, [
            'landlord_profile_id' => $profile->id, 'status' => 'approved', 'submitted_at' => '2026-12-14 17:00:00', 'reviewed_at' => '2026-12-15 05:00:00',
        ]);
        foreach (range(1, 11) as $index) {
            $this->application($property, $tenant);
        }
        $this->actingAs(User::factory()->admin()->create());
        $this->get(route('admin.applications.index', ['q' => 'Application listing', 'sort' => 'newest']))
            ->assertOk()->assertViewHas('records', fn ($records) => $records->total() === 12 && $records->count() === 10)->assertSee('page=2');
        $this->get(route('admin.applications.index', ['q' => 'Original Owner', 'landlord_id' => $original->id, 'submitted_from' => '2026-12-15', 'submitted_to' => '2026-12-15']))
            ->assertOk()->assertViewHas('records', fn ($records) => $records->getCollection()->modelKeys() === [$application->id]);
        $this->get(route('admin.applications.show', $application))->assertOk()->assertSee('Original Owner')
            ->assertSee('Awaiting agreement preparation')->assertSee('15 Dec 2026, 01:00')
            ->assertSee(route('admin.properties.show', $property))
            ->assertDontSee('<script>Applicant</script>', false)->assertDontSee('Tenancy activated');
        $this->assertSame('approved', $application->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_tenancy_monitoring_uses_signed_terms_and_reports_past_end_without_writing(): void
    {
        Http::fake([]);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 00:30:00', 'Asia/Kuala_Lumpur'));
        $property = Property::factory()->create(['title' => 'Current listing', 'monthly_rent' => 900, 'pricing_type' => 'per_pax', 'moderation_hidden_at' => now()]);
        $tenant = User::factory()->tenant()->create(['name' => 'Current tenant', 'account_status' => 'suspended']);
        $application = $this->application($property, $tenant, ['status' => 'approved']);
        $landlord = $property->landlordProfile->user;
        $rental = new Rental;
        $rental->forceFill([
            'rental_application_id' => $application->id, 'property_id' => $property->id,
            'landlord_id' => $landlord->id, 'customer_id' => $tenant->id, 'status' => 'active',
            'monthly_rent' => '460.00', 'occupied_slots' => 2, 'start_date' => '2026-11-01', 'end_date' => '2026-12-14',
            'customer_accepted_at' => now()->subMonth(), 'activated_at' => now()->subMonth(), 'agreement_created_at' => now()->subMonths(2),
            'agreement_reference' => (string) Str::uuid(), 'agreement_snapshot' => [
                'customer' => ['name' => 'Recorded tenant name'], 'landlord' => ['name' => 'Recorded landlord name'],
                'terms' => ['monthly_rent' => '460.00', 'start_date' => '2026-11-01', 'end_date' => '2026-12-14'],
            ],
        ])->save();
        $bill = RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id, 'amount_due' => '460.00', 'due_date' => '2026-12-01']);
        $before = $bill->fresh()->getAttributes();
        $rentalBefore = $rental->fresh()->getAttributes();

        $this->actingAs(User::factory()->admin()->create());
        $this->get(route('admin.tenancies.index', ['q' => $rental->agreement_reference, 'agreement' => 'accepted', 'stage' => 'past_end']))
            ->assertOk()->assertSee('MYR 460.00')->assertViewHas('summary', fn ($summary) => $summary['Confirmed active'] === 1 && $summary['Ending within 30 days'] === 0);
        $this->get(route('admin.tenancies.index', ['q' => 'Recorded tenant name']))
            ->assertOk()->assertViewHas('records', fn ($records) => $records->getCollection()->modelKeys() === [$rental->id]);
        $this->get(route('admin.tenancies.show', $rental))->assertOk()->assertSee('Recorded tenant name')->assertSee('Current tenant')
            ->assertSee('Suspended')->assertSee('Hidden by administrator')->assertSee('Recorded end date has passed')
            ->assertSee(route('admin.applications.show', $application))->assertSee('Overdue bills')
            ->assertViewHas('summary', fn ($summary) => $summary['outstanding'] === '460.00')
            ->assertDontSee('MYR 920.00');
        $this->assertSame($rentalBefore, $rental->fresh()->getAttributes());
        $this->assertSame($before, $bill->fresh()->getAttributes());
        $this->assertDatabaseCount('rental_payment_schedules', 1);
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_expiry_includes_today_and_day_thirty_and_keeps_prepared_agreements_separate(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 00:30:00', 'Asia/Kuala_Lumpur'));
        $property = Property::factory()->create();
        $tenant = User::factory()->tenant()->create();
        foreach (['2026-12-15', '2027-01-14', '2027-01-15', '2026-12-16'] as $index => $end) {
            $rental = new Rental;
            $rental->forceFill([
                'rental_application_id' => $this->application($property, $tenant, ['status' => 'approved'])->id,
                'property_id' => $property->id, 'customer_id' => $tenant->id, 'end_date' => $end,
                'status' => $index === 3 ? 'awaiting_acceptance' : 'active',
                'agreement_created_at' => now()->subDay(),
                'customer_accepted_at' => $index === 3 ? null : now(),
                'activated_at' => $index === 3 ? null : now(),
            ])->save();
        }
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.tenancies.index', ['stage' => 'expiring', 'sort' => 'end_first']))
            ->assertOk()->assertViewHas('records', fn ($records) => $records->getCollection()->map(fn ($record) => $record->end_date->toDateString())->all() === ['2026-12-15', '2027-01-14'])
            ->assertViewHas('summary', fn ($summary) => $summary['Confirmed active'] === 3 && $summary['Agreements awaiting acceptance'] === 1);
    }

    private function application(Property $property, User $tenant, array $overrides = []): RentalApplication
    {
        $profile = $tenant->tenantProfile()->firstOrCreate();
        $record = new RentalApplication;
        $record->forceFill(array_replace(['property_id' => $property->id, 'tenant_profile_id' => $profile->id,
            'status' => 'pending', 'requested_slots' => 1, 'duration_months' => 2, 'move_in_date' => today()], $overrides))->save();

        return $record;
    }
}
