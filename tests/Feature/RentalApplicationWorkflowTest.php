<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RentalApplicationWorkflowTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Isolated SQLite required.');
        }Mail::fake();
        Http::preventStrayRequests();
    }

    private function submit(User $customer, Property $property): RentalApplication
    {
        $this->actingAs($customer)->post(route('properties.apply.store', $property), ['move_in_date' => today()->addMonth()->toDateString(), 'duration_months' => 12, 'requested_slots' => 1, 'message' => 'Workflow application', 'status' => 'approved', 'tenant_profile_id' => 999])->assertRedirectToRoute('properties.apply', $property)->assertSessionHas('success');

        return RentalApplication::latest('id')->firstOrFail();
    }

    public function test_scenario_a_submission_approval_and_tracking_preserve_property(): void
    {
        $customer = User::factory()->create();
        $property = Property::factory()->create()->refresh();
        $before = $property->getAttributes();
        $application = $this->submit($customer, $property);
        $this->assertSame('pending', $application->status);
        $this->get(route('properties.apply', $property))->assertOk()->assertSee('My Applications');
        $this->actingAs($property->landlordProfile->user)->get(route('landlord.applications.index'))->assertOk()->assertSee('View Application');
        $this->patch(route('landlord.applications.update', $application), ['decision' => 'approve'])->assertRedirect();
        $this->actingAs($customer)->get(route('tenant.applications.show', $application))->assertOk()->assertSee('Approved: Rental application accepted.')->assertSee('completed tenancy');
        $before['reserved_slots'] = 1;
        $before['status'] = 'full';
        $this->assertSame($before, $property->fresh()->getAttributes());
        Http::assertNothingSent();
    }

    public function test_scenario_b_rejection_reason_is_visible_only_to_application_owner(): void
    {
        $customer = User::factory()->create();
        $property = Property::factory()->create();
        $application = $this->submit($customer, $property);
        $this->actingAs($property->landlordProfile->user)->patch(route('landlord.applications.update', $application), ['decision' => 'reject', 'rejection_reason' => 'Dates do not suit'])->assertRedirect();
        $this->actingAs($customer)->get(route('tenant.applications.show', $application))->assertOk()->assertSee('Rejected: Rental application not accepted.')->assertSee('Dates do not suit');
        $this->actingAs(User::factory()->create())->get(route('tenant.applications.show', $application))->assertNotFound();
    }

    public function test_scenario_c_duplicate_and_conflicting_decisions_are_rejected(): void
    {
        $property = Property::factory()->create();
        $customer = User::factory()->create();
        $first = $this->submit($customer, $property);
        $this->post(route('properties.apply.store', $property), ['move_in_date' => today()->addMonth()->toDateString(), 'duration_months' => 12, 'requested_slots' => 1])->assertSessionHasErrors('application');
        $second = $this->submit(User::factory()->create(), $property);
        $this->actingAs($property->landlordProfile->user);
        $this->patch(route('landlord.applications.update', $first), ['decision' => 'approve'])->assertRedirect();
        $this->patch(route('landlord.applications.update', $first), ['decision' => 'reject'])->assertConflict();
        $this->patch(route('landlord.applications.update', $second), ['decision' => 'approve'])->assertConflict();
        $this->assertSame('pending', $second->fresh()->status);
        $this->assertDatabaseCount('rental_applications', 2);
    }

    public function test_scenario_d_cross_landlord_customer_mutation_and_archived_property_are_protected(): void
    {
        $customer = User::factory()->create();
        $property = Property::factory()->create();
        $application = $this->submit($customer, $property);
        $other = Property::factory()->create()->landlordProfile->user;
        $this->actingAs($other)->get(route('landlord.applications.show', $application))->assertNotFound();
        $this->patch(route('landlord.applications.update', $application), ['decision' => 'approve'])->assertNotFound();
        $this->actingAs($customer)->patch(route('landlord.applications.update', $application), ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($property->landlordProfile->user)->delete(route('landlord.properties.destroy', $property))->assertRedirect();
        $this->assertSame('archived', $property->fresh()->status);
        $this->assertModelExists($application);
        $this->patch(route('landlord.applications.update', $application), ['decision' => 'approve'])->assertConflict();
        $this->actingAs($customer)->get(route('tenant.applications.show', $application))->assertOk()->assertSee('no longer publicly available')->assertDontSee($property->title);
    }

    public function test_submission_and_review_require_csrf_tokens(): void
    {
        $customer = User::factory()->create();
        $property = Property::factory()->create();
        $application = $this->submit($customer, $property);
        $this->app->instance(PreventRequestForgery::class, new class($this->app, $this->app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $this->post(route('properties.apply.store', $property), ['move_in_date' => today()->addMonth()->toDateString(), 'duration_months' => 12, 'requested_slots' => 1])->assertStatus(419);
        $this->actingAs($property->landlordProfile->user)->patch(route('landlord.applications.update', $application), ['decision' => 'approve'])->assertStatus(419);
        $this->assertSame('pending', $application->fresh()->status);
        $this->assertDatabaseCount('rental_applications', 1);
    }
}
