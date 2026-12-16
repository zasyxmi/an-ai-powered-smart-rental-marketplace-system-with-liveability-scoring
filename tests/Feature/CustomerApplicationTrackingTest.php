<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class CustomerApplicationTrackingTest extends TestCase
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

    private function application(User $user, Property $property): RentalApplication
    {
        $this->actingAs($user)->post(route('properties.apply.store', $property), ['move_in_date' => today()->addMonth()->toDateString(), 'duration_months' => 12, 'requested_slots' => 1, 'message' => 'My private message'])->assertSessionHas('success');

        return RentalApplication::latest('id')->firstOrFail();
    }

    public function test_listing_counts_filter_sort_pagination_and_no_n_plus_one(): void
    {
        $user = User::factory()->create();
        $ids = [];
        for ($i = 0; $i < 16; $i++) {
            $ids[] = $this->application($user, Property::factory()->create())->id;
        }
        $first = RentalApplication::findOrFail($ids[0]);
        $first->status = 'rejected';
        $first->save();
        $this->application(User::factory()->create(), Property::factory()->create());
        $this->actingAs($user);
        DB::enableQueryLog();
        $response = $this->get(route('tenant.applications.index'));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $response->assertOk()->assertSee('Pending: Waiting for landlord review.');
        $this->assertSame(16, $response->viewData('total'));
        $this->assertSame(15, (int) $response->viewData('counts')['pending']);
        $this->assertSame(array_reverse(array_slice($ids, 1)), $response->viewData('applications')->modelKeys());
        $this->assertLessThan(12, count($queries));
        $page = $this->get(route('tenant.applications.index', ['page' => 2]));
        $page->assertOk();
        $this->assertSame([$ids[0]], $page->viewData('applications')->modelKeys());
        $filtered = $this->get(route('tenant.applications.index', ['status' => 'rejected']));
        $filtered->assertOk()->assertSee('Rejected: Rental application not accepted.');
        $this->assertSame([$ids[0]], $filtered->viewData('applications')->modelKeys());
        Http::assertNothingSent();
    }

    public function test_landlord_decisions_are_visible_on_refresh_and_customer_cannot_update(): void
    {
        $user = User::factory()->create();
        $property = Property::factory()->create();
        $application = $this->application($user, $property);
        $this->actingAs($property->landlordProfile->user)->patch(route('landlord.applications.update', $application), ['decision' => 'approve'])->assertRedirect();
        $this->actingAs($user)->get(route('tenant.applications.show', $application))->assertOk()->assertSee('Approved: Rental application accepted.')->assertSee('My private message')->assertSee('completed tenancy');
        $this->patch(route('landlord.applications.update', $application), ['decision' => 'reject'])->assertForbidden();
        $this->patch(route('tenant.applications.show', $application), ['status' => 'rejected'])->assertStatus(405);
        $this->assertSame('approved', $application->fresh()->status);
        $secondProperty = Property::factory()->create();
        $second = $this->application($user, $secondProperty);
        $this->actingAs($secondProperty->landlordProfile->user)->patch(route('landlord.applications.update', $second), ['decision' => 'reject', 'rejection_reason' => 'Unavailable dates'])->assertRedirect();
        $this->actingAs($user)->get(route('tenant.applications.show', $second))->assertOk()->assertSee('Unavailable dates')->assertSee('Rejected: Rental application not accepted.');
    }

    public function test_unpublished_property_information_is_hidden_but_application_remains(): void
    {
        $user = User::factory()->create();
        $property = Property::factory()->create(['title' => 'Restricted secret title']);
        $application = $this->application($user, $property);
        $this->get(route('tenant.applications.show', $application))->assertOk()->assertSee('View Property');
        $property->status = 'inactive';
        $property->save();
        foreach ([route('tenant.applications.index'), route('tenant.applications.show', $application)] as $url) {
            $this->get($url)->assertOk()->assertSee('no longer publicly available')->assertDontSee('Restricted secret title')->assertDontSee('View Property');
        }
    }

    public function test_authorization_empty_state_and_validation(): void
    {
        $url = route('tenant.applications.index');
        $this->get($url)->assertRedirectToRoute('login');
        $user = User::factory()->create();
        $this->actingAs($user)->get($url)->assertOk()->assertSee('not submitted any rental applications');
        $application = $this->application(User::factory()->create(), Property::factory()->create());
        $this->actingAs($user)->get(route('tenant.applications.show', $application))->assertNotFound();
        $this->get(route('tenant.applications.index', ['status' => 'fake']))->assertSessionHasErrors('status');
        $this->actingAs($application->property->landlordProfile->user)->get($url)->assertForbidden();
        $this->actingAs(User::factory()->create(['email_verified_at' => null]))->get($url)->assertRedirectToRoute('verification.notice');
    }
}
