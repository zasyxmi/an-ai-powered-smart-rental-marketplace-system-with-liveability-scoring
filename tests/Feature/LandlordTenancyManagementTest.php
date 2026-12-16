<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use App\Services\MonthlyRentalScheduleService;
use App\Services\TenancyAgreementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class LandlordTenancyManagementTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Isolated SQLite required.');
        }$this->travelTo(CarbonImmutable::parse('2026-11-19'));
        Mail::fake();
        Http::preventStrayRequests();
    }

    private function tenancy(Property $p, string $status = 'awaiting_acceptance', string $amount = '850.00', bool $future = false): Rental
    {
        $customer = User::factory()->create(['name' => 'Tenant '.(string) Str::uuid()]);
        $profile = $customer->tenantProfile()->create([]);
        $start = $future ? '2026-12-19' : '2026-11-19';
        $a = new RentalApplication;
        $a->forceFill(['property_id' => $p->id, 'tenant_profile_id' => $profile->id, 'move_in_date' => $start, 'duration_months' => 12, 'requested_slots' => 1, 'status' => 'approved', 'submitted_at' => now()])->save();
        $terms = app(MonthlyRentalScheduleService::class)->build(['start_date' => $start, 'duration_months' => 12, 'monthly_rent' => $amount, 'payment_due_day' => 19, 'first_payment_due_date' => $start]);
        $rows = $terms['schedule'];
        unset($terms['schedule']);
        $r = new Rental;
        $r->forceFill($terms + ['rental_application_id' => $a->id, 'property_id' => $p->id, 'landlord_id' => $p->landlordProfile->user_id, 'customer_id' => $customer->id, 'occupied_slots' => 1, 'status' => 'awaiting_acceptance'])->save();
        foreach ($rows as $row) {
            $s = new RentalPaymentSchedule;
            $s->forceFill($row + ['rental_id' => $r->id])->save();
        }app(TenancyAgreementService::class)->snapshot($r);
        $r->status = $status;
        if ($status === 'active') {
            $r->customer_accepted_at = now();
            $r->activated_at = now();
            $r->accepted_agreement_version = $r->agreement_version;
            $r->accepted_agreement_hash = $r->agreement_hash;
        }if ($status === 'declined') {
            $r->declined_at = now();
            $a->reservation_released_at = now();
            $a->save();
            $r->paymentSchedules()->update(['status' => 'cancelled']);
        }$r->save();

        return $r->fresh();
    }

    public function test_owner_statistics_future_commitments_occupancy_and_read_only_details(): void
    {
        $p = Property::factory()->create(['total_slots' => 4]);
        $active = $this->tenancy($p, 'active', '850.00');
        $future = $this->tenancy($p, 'active', '900.00', true);
        $awaiting = $this->tenancy($p, 'awaiting_acceptance', '700.00');
        $declined = $this->tenancy($p, 'declined', '1000.00');
        $this->tenancy(Property::factory()->create(), 'active', '9999.00');
        $this->actingAs($p->landlordProfile->user);
        $before = $active->getAttributes();
        $rows = $active->paymentSchedules->map->getAttributes()->all();
        DB::enableQueryLog();
        $response = $this->get(route('landlord.tenancies.index'));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $response->assertOk()->assertSee('Manage Tenancies')->assertSee('1,750.00')->assertSee('Future-start contractual commitments')->assertDontSee('9,999.00');
        $this->assertSame(4, $response->viewData('total'));
        $this->assertSame(2, (int) $response->viewData('counts')['active']);
        $this->assertSame(1750.0, (float) $response->viewData('expected'));
        $this->assertSame(850.0, (float) $response->viewData('current'));
        $this->assertSame(900.0, (float) $response->viewData('future'));
        $this->assertSame(['occupied' => 2, 'reserved' => 1, 'available' => 1, 'inconsistent' => false], $response->viewData('occupancies')[$p->id]);
        $this->assertLessThan(25, count($queries));
        $oldTitle = $active->agreement_snapshot['property']['title'];
        $p->title = 'Current edited property';
        $p->save();
        $this->get(route('landlord.tenancies.show', $active))->assertOk()->assertSee($oldTitle)->assertSee('Current edited property')->assertSee($active->agreement_reference)->assertSee('850.00')->assertDontSee('900.00')->assertSee('12 monthly payments');
        $this->assertSame($before, $active->fresh()->getAttributes());
        $this->assertSame($rows, $active->fresh()->paymentSchedules->map->getAttributes()->all());
        $this->assertDatabaseCount('payments', 0);
        Http::assertNothingSent();
    }

    public function test_filter_search_pagination_empty_state_and_full_property(): void
    {
        $p = Property::factory()->create(['total_slots' => 20]);
        $first = $this->tenancy($p, 'active');
        $r2 = $this->tenancy($p, 'declined');
        for ($i = 0; $i < 14; $i++) {
            $this->tenancy($p);
        }$this->actingAs($p->landlordProfile->user);
        $response = $this->get(route('landlord.tenancies.index'));
        $response->assertOk();
        $this->assertSame(16, $response->viewData('tenancies')->total());
        $this->assertSame(15, $response->viewData('tenancies')->count());
        $this->assertSame($first->id, $this->get(route('landlord.tenancies.index', ['page' => 2]))->viewData('tenancies')->first()->id);
        foreach ([['status' => 'declined'], ['q' => $r2->agreement_reference], ['q' => '#'.$r2->id], ['q' => $r2->tenantProfile->user->name]] as $filter) {
            $filtered = $this->get(route('landlord.tenancies.index', $filter));
            $filtered->assertOk();
            $this->assertSame([$r2->id], $filtered->viewData('tenancies')->modelKeys());
        }
        $this->get(route('landlord.tenancies.index', ['property_id' => $p->id, 'q' => $p->title]))->assertOk()->assertSee('property_id='.$p->id);
        $this->get(route('landlord.tenancies.index', ['q' => 'Does not exist']))->assertOk()->assertSee('No tenancies match your filters');
        $p->total_slots = 15;
        $p->save();
        $this->get(route('landlord.tenancies.index'))->assertOk()->assertSee('Full');
    }

    public function test_authentication_ownership_and_no_mutation_routes(): void
    {
        $p = Property::factory()->create();
        $r = $this->tenancy($p);
        $url = route('landlord.tenancies.show', $r);
        $this->get(route('landlord.tenancies.index'))->assertRedirectToRoute('login');
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $other = Property::factory()->create()->landlordProfile->user;
        $this->actingAs($other)->get($url)->assertNotFound();
        $this->get(route('agreements.show', $r))->assertNotFound();
        $this->get(route('landlord.tenancies.index'))->assertOk()->assertSee('No tenancies match your filters')->assertDontSee($r->agreement_reference);
        $this->actingAs($p->landlordProfile->user)->patch($url, ['status' => 'terminated'])->assertStatus(405);
        $this->patch(route('agreements.update', $r), ['decision' => 'accept'])->assertForbidden();
        $this->get(route('landlord.tenancies.index', ['status' => 'invalid']))->assertSessionHasErrors('status');
        $this->assertSame('awaiting_acceptance', $r->fresh()->status);
    }

    public function test_redesigned_dashboard_is_owned_and_rent_is_labeled_as_expected(): void
    {
        $property = Property::factory()->create(['total_slots' => 4]);
        $rental = $this->tenancy($property, 'active', '480.00');
        $this->tenancy(Property::factory()->create(), 'active', '9999.00');
        $this->actingAs($property->landlordProfile->user)->get(route('landlord.dashboard'))->assertOk()
            ->assertViewHas('propertyCount', 1)->assertViewHas('activeTenancies', 1)
            ->assertSee('480.00')->assertDontSee('9,999.00')->assertSee('Landlord navigation')->assertSee('Action Required');
        $this->get(route('landlord.tenancies.show', $rental))->assertOk()->assertSee('Rent Collection Overview')
            ->assertSee('Confirmed verified rent paid')->assertSee('Advanced Financial Details')->assertDontSee('Pay Now');
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }
}
