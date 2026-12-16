<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\PropertyMatchingService;
use App\Services\RentalPricingService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class FlexibleRentalPricingTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-19'));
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

    private function fields(): array
    {
        return ['move_in_date' => '2026-12-01', 'duration_months' => 4, 'requested_slots' => 2];
    }

    public function test_decimal_safe_formulas_and_invalid_inputs(): void
    {
        $s = new RentalPricingService;
        $this->assertSame('460.00', $s->calculate('per_pax', '230', 2, 4)['monthly_rent']);
        $this->assertSame('1840.00', $s->calculate('per_pax', '230', 2, 4)['total_contractual_rent']);
        $this->assertSame('920.00', $s->calculate('fixed', '230', 2, 4)['total_contractual_rent']);
        $this->assertSame('0.60', $s->calculate('per_pax', '0.10', 2, 3)['total_contractual_rent']);
        foreach ([['bad', '230', 2, 4], ['fixed', '0', 2, 4], ['fixed', '1.234', 2, 4], ['per_pax', '230', 0, 4], ['per_pax', '230', 2, 0], ['per_pax', '99999999.99', 2, 4]] as $invalid) {
            try {
                $s->calculate(...$invalid);
                $this->fail('Invalid pricing should be rejected.');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_new_application_quote_is_server_calculated_and_independent_of_later_listing_changes(): void
    {
        $p = Property::factory()->create(['total_slots' => 4, 'monthly_rent' => '230.00', 'pricing_type' => 'per_pax']);
        $customer = User::factory()->create();
        $this->actingAs($customer)->post(route('properties.apply.store', $p), $this->fields() + ['pricing_snapshot' => ['monthly_rent' => '1.00'], 'monthly_rent' => 1])->assertSessionHas('success');
        $this->get(route('tenant.applications.show', RentalApplication::sole()))->assertOk()->assertSee('/ pax / month')->assertSee('460.00');
        $a = RentalApplication::sole();
        $this->assertSame('460.00', $a->pricing_snapshot['monthly_rent']);
        $this->assertSame(0, $p->fresh()->reserved_slots);
        $p->monthly_rent = '500.00';
        $p->pricing_type = 'fixed';
        $p->save();
        $this->actingAs($p->landlordProfile->user)->get(route('landlord.applications.show', $a))->assertOk()->assertSee('460.00');
        $this->patch(route('landlord.applications.update', $a), ['decision' => 'approve'])->assertRedirect();
        $this->get(route('landlord.tenancies.create', $a))->assertOk()->assertSee('460.00');
        $this->post(route('landlord.tenancies.store', $a), ['start_date' => '2026-12-01', 'duration_months' => 4, 'monthly_rent' => '460.00', 'payment_due_day' => 1, 'first_payment_due_date' => '2026-12-01'])->assertRedirect();
        $r = Rental::sole();
        $this->assertSame('460.00', $r->monthly_rent);
        $this->assertSame('1840.00', $r->total_contractual_rent);
        $this->assertSame(['460.00'], $r->paymentSchedules->pluck('amount_due')->unique()->all());
        $this->assertCount(4, $r->paymentSchedules);
        $this->assertFalse($r->pricing_snapshot['negotiated']);
        $this->actingAs($customer)->get(route('agreements.show', $r))->assertOk()->assertSee('Per Pax pricing')->assertSee('460.00');
        $this->patch(route('agreements.update', $r), ['decision' => 'accept', 'agreement_version' => $r->agreement_version, 'agreement_hash' => $r->agreement_hash, 'acknowledged' => 1])->assertRedirect();
        $r->refresh();
        $snapshot = $r->agreement_snapshot;
        $rows = $r->paymentSchedules->map->getAttributes()->all();
        $p->monthly_rent = '999.00';
        $p->pricing_type = 'per_pax';
        $p->save();
        $this->assertSame($snapshot, $r->fresh()->agreement_snapshot);
        $this->assertSame($rows, $r->fresh()->paymentSchedules->map->getAttributes()->all());
        $this->assertSame('active', $p->fresh()->status);
        $this->actingAs($p->landlordProfile->user)->get(route('landlord.tenancies.index'))->assertOk()->assertViewHas('expected', fn ($sum) => (float) $sum === 460.0);
        Http::assertNothingSent();
    }

    public function test_fixed_default_and_capacity_validation(): void
    {
        $p = Property::factory()->create(['monthly_rent' => '230.00', 'total_slots' => 2])->refresh();
        $this->assertSame('fixed', $p->pricing_type);
        $this->actingAs(User::factory()->create())->post(route('properties.apply.store', $p), $this->fields())->assertSessionHas('success');
        $this->assertSame('230.00', RentalApplication::sole()->pricing_snapshot['monthly_rent']);
        $this->actingAs(User::factory()->create())->post(route('properties.apply.store', $p), array_replace($this->fields(), ['requested_slots' => 3]))->assertSessionHasErrors('requested_slots');
    }

    public function test_budget_matching_sorting_and_filters_use_occupant_total(): void
    {
        $per = Property::factory()->create(['pricing_type' => 'per_pax', 'monthly_rent' => '230.00']);
        $fixed = Property::factory()->create(['pricing_type' => 'fixed', 'monthly_rent' => '230.00']);
        $response = $this->get(route('properties.index', ['occupants' => 2, 'max_rent' => 400, 'preference_mode' => 'strict']));
        $response->assertOk();
        $this->assertSame([$fixed->id], $response->viewData('properties')->modelKeys());
        $both = $this->get(route('properties.index', ['max_rent' => 400, 'preference_mode' => 'strict']));
        $both->assertOk()->assertSee('single-person starting price');
        $this->assertSame(2, $both->viewData('properties')->total());
        $sort = $this->get(route('properties.index', ['occupants' => 2, 'sort' => 'rent_asc']));
        $sort->assertOk();
        $this->assertSame([$fixed->id, $per->id], $sort->viewData('properties')->modelKeys());
        $match = (new PropertyMatchingService)->match($per, ['max_rent' => 400, 'occupants' => 2]);
        $this->assertSame(0.0, $match['match_percentage']);
    }

    public function test_landlord_create_edit_pricing_type_and_invalid_type(): void
    {
        $p = Property::factory()->create();
        $owner = $p->landlordProfile->user;
        $this->actingAs($owner);
        $data = ['title' => 'Pricing listing', 'description' => 'Room listing', 'property_type' => 'room', 'address' => 'Test address', 'city' => 'Shah Alam', 'state' => 'Selangor', 'monthly_rent' => '230.00', 'platform_fee' => '0.00', 'total_slots' => 4, 'pricing_type' => 'per_pax', 'rules' => ['smoking_allowed' => 0, 'pets_allowed' => 0, 'visitors_allowed' => 1, 'cooking_allowed' => 1, 'minimum_stay_months' => 1]];
        $this->post(route('landlord.properties.store'), $data)->assertSessionHasNoErrors()->assertRedirect();
        $created = Property::latest('id')->first();
        $this->assertSame('per_pax', $created->pricing_type);
        $this->put(route('landlord.properties.update', $created), array_replace($data, ['pricing_type' => 'fixed']))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('fixed', $created->fresh()->pricing_type);
        $this->post(route('landlord.properties.store'), array_replace($data, ['pricing_type' => 'fixed']))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('fixed', Property::latest('id')->first()->pricing_type);
        $this->put(route('landlord.properties.update', $created), array_replace($data, ['pricing_type' => 'arbitrary']))->assertSessionHasErrors('pricing_type');
    }
}
