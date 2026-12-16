<?php

namespace Tests\Feature;

use App\Models\AdminActionAudit;
use App\Models\LiveabilityScore;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Notifications\PropertyModerated;
use App\Services\AdminAuditService;
use App\Services\AI\PropertyRetrievalService;
use App\Services\GmailApiService;
use App\Services\LiveabilityScoreService;
use App\Services\SlotAvailabilityService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AdminPropertyManagementTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([]);
        config(['gmail.enabled' => false, 'ask-ai.enabled' => true]);
    }

    public function test_admin_can_filter_sort_paginate_and_read_scoped_records(): void
    {
        $listing = Property::factory()->create(['title' => 'Cedar Rental', 'monthly_rent' => '333.00', 'pricing_type' => 'per_pax', 'total_slots' => 4]);
        $listing->forceFill(['liveability_score' => '79.40'])->save();
        LiveabilityScore::factory()->create(['property_id' => $listing->id, 'calculation_version' => LiveabilityScoreService::VERSION]);
        Property::factory()->count(12)->create(['title' => 'Cedar Listing', 'pricing_type' => 'per_pax', 'monthly_rent' => '500.00']);
        $tenantProfile = User::factory()->tenant()->create()->tenantProfile()->create([]);
        $application = $this->application($listing, $tenantProfile->id, 2);
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'property_id' => $listing->id,
            'monthly_rent' => '765.00', 'status' => 'active', 'occupied_slots' => 2,
            'start_date' => today(), 'customer_id' => $tenantProfile->user_id])->save();
        $this->application(Property::factory()->create(), $tenantProfile->id, 1);

        $this->actingAs(User::factory()->admin()->create());
        $filters = ['q' => 'Cedar', 'pricing_type' => 'per_pax', 'sort' => 'rent_low', 'min_rent' => 300];
        $this->get(route('admin.properties.index', $filters))->assertOk()->assertSee('Cedar Rental')->assertSee('Per person / month')->assertSee('page=2', false);
        $this->get(route('admin.properties.index', $filters + ['page' => 2]))->assertOk()->assertDontSee('Cedar Rental');
        $this->get(route('admin.properties.index', ['min_score' => 75, 'sort' => 'score_low']))->assertOk()->assertSee('Cedar Rental')->assertDontSee('Cedar Listing');
        $this->get(route('admin.properties.show', $listing))->assertOk()->assertSee('RM 765.00')->assertSee('79.40 / 100')
            ->assertViewHas('rentals', fn ($rentals) => $rentals->modelKeys() === [$rental->id])
            ->assertViewHas('capacity', fn ($capacity) => $capacity['occupied'] === 2 && $capacity['available'] === 2);
        Http::assertNothingSent();
    }

    public function test_hide_and_restore_preserve_owner_publication_and_block_discovery_and_commitments(): void
    {
        $listing = Property::factory()->create(['status' => 'active', 'total_slots' => 3, 'reserved_slots' => 1]);
        $owner = $listing->landlordProfile->user;
        $tenantProfile = User::factory()->tenant()->create()->tenantProfile()->create([]);
        $application = $this->application($listing, $tenantProfile->id, 1);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->change($listing, 'hide')->assertRedirect(route('admin.properties.show', $listing));
        $hidden = $listing->fresh();
        $this->assertTrue($hidden->isModerationHidden());
        $this->assertSame('active', $hidden->status);
        $this->assertSame(1, $hidden->reserved_slots);
        $this->assertSame($listing->landlord_profile_id, $hidden->landlord_profile_id);
        $this->assertFalse(app(SlotAvailabilityService::class)->eligible($hidden));
        $this->assertFalse(Property::publiclyListed()->whereKey($hidden)->exists());
        $this->get(route('properties.show', $hidden))->assertNotFound();
        $this->assertSame('approved', $application->fresh()->status);
        $this->assertSame(PropertyModerated::class, $owner->notifications()->sole()->type);
        $audit = AdminActionAudit::query()->sole();
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame($listing->id, $audit->target_id);
        $this->assertSame('Listing details require review.', $audit->reason);
        $this->assertSame(['hidden' => true, 'owner_id' => $owner->id], $audit->after_values);
        $this->change($hidden, 'hide')->assertConflict();
        $this->assertDatabaseCount('admin_action_audits', 1);

        $this->actingAs($owner)->patch(route('landlord.properties.status', $hidden), ['status' => 'inactive'])->assertRedirect();
        $this->assertTrue($listing->fresh()->isModerationHidden());
        $this->get(route('landlord.tenancies.create', $application))->assertConflict();
        $this->actingAs($admin)->change($listing->fresh(), 'restore')->assertRedirect();
        $this->assertSame('inactive', $listing->fresh()->status);
        $this->assertFalse(Property::publiclyListed()->whereKey($listing)->exists());
        $this->assertDatabaseCount('notifications', 2);
        Http::assertNothingSent();
    }

    public function test_hidden_property_rejects_new_applications_and_rag_even_after_landlord_republishes(): void
    {
        $listing = Property::factory()->create(['status' => 'active', 'total_slots' => 3]);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->change($listing, 'hide')->assertRedirect();
        $this->actingAs($listing->landlordProfile->user)->patch(route('landlord.properties.status', $listing), ['status' => 'active'])->assertRedirect();
        $tenant = User::factory()->tenant()->create();
        $this->actingAs($tenant)->get(route('properties.apply', $listing))->assertNotFound();
        $this->post(route('properties.apply.store', $listing), [
            'move_in_date' => today()->addDay()->toDateString(), 'duration_months' => 6, 'requested_slots' => 1,
        ])->assertNotFound();
        $this->postJson(route('properties.ask-ai', $listing), ['question' => 'What is the rent?'])->assertNotFound();
        try {
            app(PropertyRetrievalService::class)->assertPublicAccess($listing->id, $tenant);
            $this->fail('Hidden listing was available to RAG.');
        } catch (ModelNotFoundException) {
            $this->assertDatabaseCount('rental_applications', 0);
        }
        $listing->landlordProfile->user->forceFill(['account_status' => 'suspended'])->save();
        $this->actingAs($admin)->change($listing->fresh(), 'restore')->assertRedirect();
        $this->assertFalse(Property::publiclyListed()->whereKey($listing)->exists());
        Http::assertNothingSent();
    }

    public function test_authorization_validation_and_audit_failure_leave_moderation_unchanged(): void
    {
        $listing = Property::factory()->create();
        $this->get(route('admin.properties.index'))->assertRedirect(route('admin.login'));
        foreach ([User::factory()->tenant()->create(), $listing->landlordProfile->user] as $actor) {
            $this->actingAs($actor)->get(route('admin.properties.show', $listing))->assertForbidden();
            $this->change($listing, 'hide')->assertForbidden();
        }
        $this->actingAs(User::factory()->admin()->create());
        $this->change($listing, 'hide', ['reason' => '  '])->assertSessionHasErrors('reason');
        $this->change($listing, 'hide', ['current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $this->mock(AdminAuditService::class, function ($audit): void {
            $audit->shouldReceive('available')->andReturn(true);
            $audit->shouldReceive('propertyModerated')->once()->andThrow(new \RuntimeException('Synthetic audit failure.'));
        });
        $this->change($listing, 'hide')->assertServiceUnavailable();
        $this->assertFalse($listing->fresh()->isModerationHidden());
        $this->assertDatabaseCount('admin_action_audits', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_notice_and_optional_gmail_delivery_follow_commit_without_exposing_the_reason(): void
    {
        $listing = Property::factory()->create();
        $owner = $listing->landlordProfile->user;
        config(['gmail.enabled' => true, 'gmail.sender_email' => 'sender@example.test', 'gmail.client_id' => 'fake',
            'gmail.client_secret' => 'fake', 'gmail.refresh_token' => 'fake', 'gmail.timeout' => 2]);
        Http::fake([
            GmailApiService::TOKEN_ENDPOINT => Http::response(['access_token' => 'fake', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            GmailApiService::SEND_ENDPOINT => function ($request) use ($owner) {
                $this->assertDatabaseHas('admin_action_audits', ['action' => 'property.listing.hidden']);
                $this->assertDatabaseCount('notifications', 1);
                $mime = base64_decode(strtr($request['raw'], '-_', '+/'));
                $this->assertStringContainsString('To: '.$owner->email, $mime);
                $this->assertStringNotContainsString('Listing details require review.', $mime);

                return Http::response(['id' => 'synthetic-accepted']);
            },
        ]);
        $this->actingAs(User::factory()->admin()->create());
        DB::transaction(function () use ($listing): void {
            $this->change($listing, 'hide')->assertRedirect();
            $this->assertDatabaseCount('notifications', 0);
            Http::assertNothingSent();
        });
        Http::assertSentCount(2);
    }

    private function application(Property $listing, int $tenantProfileId, int $slots): RentalApplication
    {
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $listing->id, 'tenant_profile_id' => $tenantProfileId, 'status' => 'approved',
            'requested_slots' => $slots, 'move_in_date' => today(), 'duration_months' => 6])->save();

        return $application;
    }

    private function change(Property $listing, string $action, array $overrides = []): TestResponse
    {
        return $this->patch(route('admin.properties.moderate', [$listing, $action]), array_replace([
            'reason' => 'Listing details require review.', 'current_password' => 'password', 'revision' => $listing->moderationVersion(),
        ], $overrides));
    }
}
