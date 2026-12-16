<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class ApplicationPropertyVisibilityTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Visibility tests require SQLite :memory:.');
        }
        config(['google-maps.server_key' => 'test-server-key', 'google-maps.browser_key' => '']);
        Mail::fake();
        Http::preventStrayRequests();
        Schema::table('property_images', function (Blueprint $table): void {
            if (! Schema::hasColumn('property_images', 'is_cover')) {
                $table->boolean('is_cover')->default(false);
            }
        });
        Schema::table('property_views', function (Blueprint $table): void {
            foreach (['session_id', 'user_agent'] as $column) {
                if (! Schema::hasColumn('property_views', $column)) {
                    $table->string($column)->nullable();
                }
            }
            foreach (['created_at', 'updated_at'] as $column) {
                if (! Schema::hasColumn('property_views', $column)) {
                    $table->timestamp($column)->nullable();
                }
            }
        });
    }

    private function submit(User $user, Property $property): RentalApplication
    {
        $this->actingAs($user)->post(route('properties.apply.store', $property), $this->fields())->assertSessionHas('success');

        return RentalApplication::latest('id')->firstOrFail();
    }

    private function fields(): array
    {
        return ['move_in_date' => today()->addMonth()->toDateString(), 'duration_months' => 12, 'requested_slots' => 1];
    }

    public function test_pending_approved_and_rejected_applications_never_filter_available_properties(): void
    {
        $user = User::factory()->create();
        foreach (['pending', 'approved', 'rejected'] as $status) {
            $p = Property::factory()->create(['title' => 'Visibility target', 'total_slots' => 2]);
            $a = $this->submit($user, $p);
            $a->status = $status;
            $a->save();
            foreach ([[], ['q' => 'Visibility target'], ['available_only' => 1], ['city' => $p->city, 'max_rent' => 1000, 'sort' => 'best_match'], ['city' => $p->city, 'preference_mode' => 'strict']] as $filters) {
                $response = $this->get(route('properties.index', $filters));
                $response->assertOk();
                $this->assertContains($p->id, $response->viewData('properties')->modelKeys());
            }
            $details = $this->get(route('properties.show', $p));
            $details->assertOk()->assertSee(ucfirst($status));
            if ($status === 'rejected') {
                $details->assertSee('Apply Again');
            }
            $this->actingAs(User::factory()->create())->get(route('properties.index'))->assertOk()->assertViewHas('properties', fn ($items) => $items->contains('id', $p->id));
            $this->actingAs($user);
        }
        Http::assertNothingSent();
    }

    public function test_rejection_preserves_property_and_reapplication_creates_separate_pending_history(): void
    {
        $user = User::factory()->create();
        $p = Property::factory()->create()->refresh();
        $before = $p->getAttributes();
        $original = $this->submit($user, $p);
        $this->actingAs($p->landlordProfile->user)->patch(route('landlord.applications.update', $original), ['decision' => 'reject', 'rejection_reason' => 'Dates unsuitable'])->assertRedirect();
        $history = $original->fresh()->getAttributes();
        $this->assertSame($before, $p->fresh()->getAttributes());
        $this->actingAs($user)->get(route('properties.show', $p))->assertOk()->assertSee('Apply Again');
        $this->submit($user, $p);
        $this->assertSame($history, $original->fresh()->getAttributes());
        $this->assertDatabaseCount('rental_applications', 2);
        $this->get(route('tenant.applications.index'))->assertOk()->assertSee('Rejected: Rental application not accepted.')->assertSee('Pending: Waiting for landlord review.');
        $this->post(route('properties.apply.store', $p), $this->fields())->assertSessionHasErrors('application');
    }

    public function test_approved_duplicates_remain_blocked_without_hiding_property(): void
    {
        $user = User::factory()->create();
        $p = Property::factory()->create(['total_slots' => 2]);
        $a = $this->submit($user, $p);
        $a->status = 'approved';
        $a->save();
        $this->post(route('properties.apply.store', $p), $this->fields())->assertSessionHasErrors('application');
        $this->get(route('properties.show', $p))->assertOk()->assertSee('already have an active application')->assertDontSee('Apply Again');
        $this->assertDatabaseCount('rental_applications', 1);
    }

    public function test_rented_unpublished_and_full_properties_keep_existing_restrictions(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        foreach (['inactive', 'archived'] as $status) {
            $p = Property::factory()->create(['status' => $status]);
            $this->get(route('properties.index'))->assertOk()->assertViewHas('properties', fn ($items) => ! $items->contains('id', $p->id));
            $this->post(route('properties.apply.store', $p), $this->fields())->assertNotFound();
        }
        $full = Property::factory()->create(['total_slots' => 1]);
        $reservation = $this->submit(User::factory()->create(), $full);
        $this->actingAs($full->landlordProfile->user)->patch(route('landlord.applications.update', $reservation), ['decision' => 'approve'])->assertRedirect();
        $this->actingAs($user)->get(route('properties.index', ['available_only' => 1]))->assertOk()->assertViewHas('properties', fn ($items) => ! $items->contains('id', $full->id));
        $this->post(route('properties.apply.store', $full), $this->fields())->assertNotFound();
    }
}
