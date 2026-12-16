<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RentalApplicationSubmissionTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Requires isolated SQLite memory database.');
        } Mail::fake();
        Http::preventStrayRequests();
    }

    private function fields(): array
    {
        return ['move_in_date' => today()->addMonth()->toDateString(), 'duration_months' => 12, 'requested_slots' => 1, 'message' => 'Interested in renting.'];
    }

    public function test_submission_uses_authenticated_identity_and_pending_status_without_reserving(): void
    {
        $property = Property::factory()->create();
        $user = User::factory()->create();
        $property->refresh();
        $before = $property->getAttributes();
        $this->actingAs($user)->get(route('properties.apply', $property))->assertOk()->assertSee('Submit Application');
        $this->post(route('properties.apply.store', $property), $this->fields() + ['status' => 'approved', 'tenant_profile_id' => 999, 'property_id' => 999, 'monthly_rent' => 1])->assertRedirectToRoute('properties.apply', $property)->assertSessionHas('success');
        $application = RentalApplication::sole();
        $this->assertSame('pending', $application->status);
        $this->assertSame($user->id, $application->tenantProfile->user_id);
        $this->assertSame($property->id, $application->property->id);
        $this->assertSame(12, $application->duration_months);
        $this->assertSame(1, $application->requested_slots);
        $this->assertSame($before, $property->fresh()->getAttributes());
        $this->post(route('properties.apply.store', $property), $this->fields())->assertSessionHasErrors('application');
        $this->assertDatabaseCount('rental_applications', 1);
        Http::assertNothingSent();
    }

    public function test_authentication_roles_and_hidden_properties_are_rejected(): void
    {
        $property = Property::factory()->create();
        $url = route('properties.apply.store', $property);
        $this->post($url, $this->fields())->assertRedirectToRoute('login');
        $this->actingAs($property->landlordProfile->user)->post($url, $this->fields())->assertForbidden();
        $this->actingAs(User::factory()->create(['email_verified_at' => null]))->post($url, $this->fields())->assertRedirectToRoute('verification.notice');
        $property->status = 'inactive';
        $property->save();
        $this->actingAs(User::factory()->create())->post($url, $this->fields())->assertNotFound();
        $this->assertDatabaseCount('rental_applications', 0);
    }

    public function test_validation_and_capacity_are_enforced(): void
    {
        $property = Property::factory()->create();
        $this->actingAs(User::factory()->create());
        $url = route('properties.apply.store', $property);
        foreach ([['move_in_date' => today()->subDay()->toDateString()], ['duration_months' => 0], ['duration_months' => 121], ['requested_slots' => 0], ['requested_slots' => 2], ['message' => str_repeat('x', 2001)]] as $invalid) {
            $this->post($url, array_replace($this->fields(), $invalid))->assertSessionHasErrors(array_key_first($invalid));
        }
        $property->status = 'inactive';
        $property->save();
        $this->post($url, $this->fields())->assertNotFound();
        $this->assertDatabaseCount('rental_applications', 0);
    }

    public function test_cancelled_application_allows_a_new_submission(): void
    {
        $property = Property::factory()->create();
        $this->actingAs(User::factory()->create());
        $url = route('properties.apply.store', $property);
        $this->post($url, $this->fields())->assertSessionHas('success');
        $application = RentalApplication::sole();
        $application->status = 'cancelled';
        $application->save();
        $this->post($url, $this->fields())->assertSessionHas('success');
        $this->assertDatabaseCount('rental_applications', 2);
    }
}
