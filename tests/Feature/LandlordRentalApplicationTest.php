<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class LandlordRentalApplicationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Isolated SQLite required.');
        } Mail::fake();
        Http::preventStrayRequests();
    }

    private function application(Property $property): RentalApplication
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('properties.apply.store', $property), ['move_in_date' => today()->addMonth()->toDateString(), 'duration_months' => 12, 'requested_slots' => 1])->assertSessionHas('success');

        return RentalApplication::latest('id')->firstOrFail();
    }

    public function test_listing_counts_filters_pagination_and_ownership(): void
    {
        $property = Property::factory()->create();
        $first = $this->application($property);
        for ($i = 0; $i < 15; $i++) {
            $this->application($property);
        }
        $other = $this->application(Property::factory()->create());
        $first->status = 'rejected';
        $first->save();
        $this->actingAs($property->landlordProfile->user);
        $response = $this->get(route('landlord.applications.index'));
        $response->assertOk()->assertSee('Total Applications');
        $this->assertSame(16, $response->viewData('total'));
        $this->assertSame(15, $response->viewData('applications')->count());
        $filtered = $this->get(route('landlord.applications.index', ['status' => 'rejected', 'property_id' => $property->id]));
        $filtered->assertOk();
        $this->assertSame([$first->id], $filtered->viewData('applications')->modelKeys());
        $this->get(route('landlord.applications.index', ['page' => 2]))->assertOk()->assertViewHas('applications', fn ($items) => $items->count() === 1);
        $this->get(route('landlord.applications.show', $other))->assertNotFound();
        $this->patch(route('landlord.applications.update', $other), ['decision' => 'approve'])->assertNotFound();
    }

    public function test_approval_records_reviewer_preserves_property_and_prevents_conflicts_and_stale_decisions(): void
    {
        $property = Property::factory()->create()->refresh();
        $first = $this->application($property);
        $second = $this->application($property);
        $before = $property->getAttributes();
        $owner = $property->landlordProfile->user;
        $this->actingAs($owner);
        $this->get(route('landlord.applications.show', $first))->assertOk()->assertSee('Approve Application');
        $this->patch(route('landlord.applications.update', $first), ['decision' => 'approve', 'status' => 'rejected', 'reviewed_by' => 999])->assertRedirectToRoute('landlord.applications.show', $first);
        $this->assertSame('approved', $first->fresh()->status);
        $this->assertSame($owner->id, $first->fresh()->reviewed_by);
        $this->assertNotNull($first->fresh()->reviewed_at);
        $before['reserved_slots'] = 1;
        $before['status'] = 'full';
        $this->assertSame($before, $property->fresh()->getAttributes());
        $this->patch(route('landlord.applications.update', $first), ['decision' => 'reject'])->assertConflict();
        $this->patch(route('landlord.applications.update', $second), ['decision' => 'approve'])->assertConflict();
        $this->assertSame('pending', $second->fresh()->status);
    }

    public function test_rejection_reason_and_validation(): void
    {
        $property = Property::factory()->create();
        $application = $this->application($property);
        $this->actingAs($property->landlordProfile->user);
        $url = route('landlord.applications.update', $application);
        $this->patch($url, ['decision' => 'cancel'])->assertSessionHasErrors('decision');
        $this->patch($url, ['decision' => 'reject', 'rejection_reason' => str_repeat('x', 2001)])->assertSessionHasErrors('rejection_reason');
        $this->patch($url, ['decision' => 'reject', 'rejection_reason' => 'Not suitable'])->assertRedirect();
        $this->assertSame('rejected', $application->fresh()->status);
        $this->assertSame('Not suitable', $application->fresh()->rejection_reason);
        $this->patch($url, ['decision' => 'approve'])->assertConflict();
    }

    public function test_unavailable_property_blocks_approval_but_permits_rejection(): void
    {
        $property = Property::factory()->create();
        $application = $this->application($property);
        $this->actingAs($property->landlordProfile->user);
        $url = route('landlord.applications.update', $application);
        $reserved = $this->application($property);
        $reserved->status = 'approved';
        $reserved->save();
        $this->actingAs($property->landlordProfile->user);
        $this->patch($url, ['decision' => 'approve'])->assertConflict();
        $property->reserved_slots = 0;
        $property->status = 'inactive';
        $property->save();
        $this->patch($url, ['decision' => 'approve'])->assertConflict();
        $this->patch($url, ['decision' => 'reject'])->assertRedirect();
    }

    public function test_authentication_role_and_filter_validation(): void
    {
        $url = route('landlord.applications.index');
        $this->get($url)->assertRedirectToRoute('login');
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $property = Property::factory()->create();
        $this->actingAs($property->landlordProfile->user)->get(route('landlord.applications.index', ['status' => 'invalid']))->assertSessionHasErrors('status');
    }
}
