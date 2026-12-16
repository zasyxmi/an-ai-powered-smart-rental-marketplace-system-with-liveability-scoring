<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\RentalApplication;
use App\Models\User;
use App\Notifications\RentalApplicationAlert;
use App\Notifications\RentalPaymentDueReminder;
use App\Services\RentalApplicationNotificationService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RentalApplicationNotificationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake([]);
        Http::preventStrayRequests();
    }

    private function submit(Property $property, ?User $tenant = null): RentalApplication
    {
        $this->actingAs($tenant ?? User::factory()->create())->post(route('properties.apply.store', $property),
            ['move_in_date' => today()->addMonth()->toDateString(), 'duration_months' => 12, 'requested_slots' => 1])->assertSessionHas('success');

        return RentalApplication::latest('id')->firstOrFail();
    }

    private function draft(Property $property): RentalApplication
    {
        $profile = User::factory()->create()->tenantProfile()->create([]);

        $application = new RentalApplication;
        $attributes = RentalApplication::factory()->raw(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'requested_slots' => 1]);
        unset($attributes['preferences']);
        $application->forceFill($attributes)->save();

        return $application;
    }

    public function test_submission_notifies_only_owner_and_duplicate_submission_or_refresh_does_not_repeat_alert(): void
    {
        $property = Property::factory()->create();
        $otherLandlord = User::factory()->landlord()->create();
        $application = $this->submit($property);
        $owner = $property->landlordProfile->user;
        $alert = $owner->notifications()->sole();
        $this->assertSame(RentalApplicationAlert::class, $alert->type);
        $this->assertSame('submitted', $alert->data['event']);
        $this->assertSame($application->id, $alert->data['application_id']);
        $this->assertSame($property->title, $alert->data['property_title']);
        $this->assertStringContainsString('New rental application received', $alert->data['message']);
        $this->assertNull($alert->read_at);
        $this->assertSame(0, $otherLandlord->notifications()->count());
        $tenant = $application->tenantProfile->user;
        $this->assertSame(0, $tenant->notifications()->count());
        $this->post(route('properties.apply.store', $property), ['move_in_date' => today()->addMonth()->toDateString(), 'duration_months' => 12, 'requested_slots' => 1])->assertSessionHasErrors('application');
        app(RentalApplicationNotificationService::class)->send($application->id, 'submitted');
        $this->get(route('tenant.applications.show', $application))->assertOk();
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseCount('rental_applications', 1);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    #[DataProvider('decisions')]
    public function test_committed_decision_alert_goes_to_applicant_once_and_detail_marks_only_it_read(string $decision, string $status): void
    {
        $property = Property::factory()->create();
        $application = $this->submit($property);
        $tenant = $application->tenantProfile->user;
        $other = User::factory()->create();
        $this->actingAs($property->landlordProfile->user)->patch(route('landlord.applications.update', $application), ['decision' => $decision])->assertSessionHas('success');
        $this->assertSame($status, $application->fresh()->status);
        $alert = $tenant->notifications()->sole();
        $this->assertSame($status, $alert->data['status']);
        $this->assertSame(0, $other->notifications()->count());
        $this->patch(route('landlord.applications.update', $application), ['decision' => $decision])->assertStatus(409);
        $this->get(route('landlord.applications.show', $application))->assertOk();
        $this->assertSame(1, $tenant->notifications()->count());
        $this->actingAs($tenant)->get(route('tenant.dashboard'))->assertOk()->assertSee('View rental application')->assertSee($property->title);
        $this->assertNull($alert->fresh()->read_at);
        $this->get(route('tenant.applications.show', $application))->assertOk();
        $this->assertNotNull($alert->fresh()->read_at);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public static function decisions(): array
    {
        return [['approve', 'approved'], ['reject', 'rejected']];
    }

    public function test_dashboard_highlight_is_owned_unseen_applications_and_detail_clears_only_one(): void
    {
        $property = Property::factory()->create();
        $first = $this->submit($property);
        $second = $this->submit($property);
        $foreign = $this->submit(Property::factory()->create());
        $owner = $property->landlordProfile->user;
        $this->actingAs($owner)->get(route('landlord.dashboard'))->assertOk()->assertViewHas('unseenApplications', 2)
            ->assertSee('border-danger')->assertSee('bg-danger-subtle')->assertSee('NEW');
        $this->get(route('landlord.applications.show', $foreign))->assertNotFound();
        $this->get(route('landlord.applications.show', $first))->assertOk();
        $this->get(route('landlord.dashboard'))->assertOk()->assertViewHas('unseenApplications', 1);
        $this->get(route('landlord.applications.show', $second))->assertOk();
        $this->get(route('landlord.dashboard'))->assertOk()->assertViewHas('unseenApplications', 0)->assertDontSee('bg-danger-subtle')->assertDontSee('NEW');
        $this->assertNull($foreign->property->landlordProfile->user->notifications()->sole()->read_at);
        Http::assertNothingSent();
    }

    public function test_seen_list_policy_respects_page_filter_and_preserves_payment_reminders(): void
    {
        $property = Property::factory()->create();
        $owner = $property->landlordProfile->user;
        for ($i = 0; $i < 16; $i++) {
            $application = $this->draft($property);
            app(RentalApplicationNotificationService::class)->send($application->id, 'submitted');
        }
        $this->actingAs($owner)->get(route('landlord.applications.index', ['status' => 'rejected']))->assertOk();
        $this->assertSame(16, app(RentalApplicationNotificationService::class)->unseenCount($owner));
        $this->get(route('landlord.applications.index'))->assertOk();
        $this->assertSame(1, app(RentalApplicationNotificationService::class)->unseenCount($owner));
        $this->get(route('landlord.applications.index', ['page' => 2]))->assertOk();
        $this->assertSame(0, app(RentalApplicationNotificationService::class)->unseenCount($owner));
        $tenant = $application->tenantProfile->user;
        $tenant->notifyNow(new RentalPaymentDueReminder(['bill_id' => 999, 'stage' => 'due_today', 'due_date' => today()->toDateString(),
            'currency' => 'MYR', 'amount' => '230.00', 'message' => 'Synthetic reminder', 'url' => '/ignored', 'created_at' => now()->toIso8601String()]));
        app(RentalApplicationNotificationService::class)->markSeen($tenant, [$application->id]);
        $this->assertNull($tenant->notifications()->where('type', RentalPaymentDueReminder::class)->sole()->read_at);
        Http::assertNothingSent();
    }

    public function test_notification_is_not_created_until_commit_and_is_discarded_on_rollback(): void
    {
        $application = $this->draft(Property::factory()->create());
        DB::beginTransaction();
        app(RentalApplicationNotificationService::class)->afterCommit($application->id, 'submitted');
        $this->assertDatabaseCount('notifications', 0);
        DB::rollBack();
        $this->assertDatabaseCount('notifications', 0);
        DB::transaction(function () use ($application): void {
            app(RentalApplicationNotificationService::class)->afterCommit($application->id, 'submitted');
            $this->assertDatabaseCount('notifications', 0);
        });
        $this->assertDatabaseCount('notifications', 1);
        Http::assertNothingSent();
    }

    public function test_tenant_cannot_open_another_application_or_consume_its_alert(): void
    {
        $application = $this->submit(Property::factory()->create());
        $tenant = $application->tenantProfile->user;
        $this->actingAs($application->property->landlordProfile->user)->patch(route('landlord.applications.update', $application), ['decision' => 'reject'])->assertSessionHas('success');
        $this->actingAs(User::factory()->create())->get(route('tenant.applications.show', $application))->assertNotFound();
        $this->assertNull($tenant->notifications()->sole()->read_at);
        Http::assertNothingSent();
    }

    public function test_shared_bell_count_preserves_unread_payment_reminders_after_application_is_seen(): void
    {
        $property = Property::factory()->create();
        $application = $this->submit($property);
        $tenant = $application->tenantProfile->user;
        $this->actingAs($property->landlordProfile->user)->patch(route('landlord.applications.update', $application), ['decision' => 'reject'])->assertSessionHas('success');
        $tenant->notifyNow(new RentalPaymentDueReminder(['bill_id' => 999, 'stage' => 'due_today', 'due_date' => today()->toDateString(),
            'currency' => 'MYR', 'amount' => '230.00', 'message' => 'Synthetic payment reminder', 'url' => '/ignored', 'created_at' => now()->toIso8601String()]));
        $alert = $tenant->notifications()->where('type', RentalApplicationAlert::class)->sole();
        $alert->data = $alert->data + ['url' => 'https://evil.test/steal'];
        $alert->save();
        $this->actingAs($tenant)->get(route('tenant.dashboard'))->assertOk()->assertSee('2<span class="visually-hidden"> unread', false)
            ->assertSee('View rental application')->assertSee('View rental bill')->assertDontSee('evil.test');
        $this->get(route('tenant.applications.show', $application))->assertOk()->assertSee('1<span class="visually-hidden"> unread', false);
        $this->assertNotNull($alert->fresh()->read_at);
        $this->assertNull($tenant->notifications()->where('type', RentalPaymentDueReminder::class)->sole()->read_at);
        $this->patch(route('tenant.payment-notifications.read', $alert->id))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_dashboard_and_bell_queries_remain_bounded_with_many_alerts(): void
    {
        $property = Property::factory()->create();
        for ($i = 0; $i < 20; $i++) {
            $application = $this->draft($property);
            app(RentalApplicationNotificationService::class)->send($application->id, 'submitted');
        }
        $this->actingAs($property->landlordProfile->user);
        DB::enableQueryLog();
        $response = $this->get(route('landlord.dashboard'));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertOk()->assertViewHas('unseenApplications', 20);
        $this->assertLessThanOrEqual(10, count($queries));
        $this->assertSame(5, substr_count($response->getContent(), '>View rental application</a>'));
        Http::assertNothingSent();
    }

    public function test_saved_tenancy_notifies_tenant_once_and_only_agreement_view_acknowledges_it(): void
    {
        $property = Property::factory()->create(['total_slots' => 4]);
        $application = $this->submit($property);
        $tenant = $application->tenantProfile->user;
        $this->actingAs($property->landlordProfile->user)->patch(route('landlord.applications.update', $application), ['decision' => 'approve'])->assertSessionHas('success');
        $start = today()->addMonth()->startOfMonth()->addMonth()->toDateString();
        $terms = ['start_date' => $start, 'duration_months' => 4, 'monthly_rent' => '230.00', 'payment_due_day' => 1, 'first_payment_due_date' => $start];
        $this->post(route('landlord.tenancies.store', $application), $terms)->assertSessionHas('success');
        $rental = $application->fresh()->rental;
        $alert = $tenant->notifications()->where('data->event', 'agreement_ready')->sole();
        $this->assertSame($rental->id, $alert->data['tenancy_id']);
        $this->assertNull($alert->read_at);
        app(RentalApplicationNotificationService::class)->send($application->id, 'agreement_ready');
        $this->post(route('landlord.tenancies.store', $application), $terms)->assertStatus(409);
        $this->assertSame(1, $tenant->notifications()->where('data->event', 'agreement_ready')->count());
        $this->actingAs($tenant)->get(route('tenant.dashboard'))->assertOk()->assertSee('Review Tenancy Agreement');
        $this->get(route('tenant.applications.show', $application))->assertOk();
        $this->assertNull($alert->fresh()->read_at);
        $this->get(route('agreements.show', $rental))->assertOk();
        $this->assertNotNull($alert->fresh()->read_at);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_invalid_tenancy_proposal_does_not_send_agreement_alert(): void
    {
        $property = Property::factory()->create(['total_slots' => 4]);
        $application = $this->submit($property);
        $this->actingAs($property->landlordProfile->user)->patch(route('landlord.applications.update', $application), ['decision' => 'approve'])->assertSessionHas('success');
        $this->post(route('landlord.tenancies.store', $application), ['monthly_rent' => '0'])->assertSessionHasErrors();
        $this->assertSame(0, $application->tenantProfile->user->notifications()->where('data->event', 'agreement_ready')->count());
        Http::assertNothingSent();
    }
}
