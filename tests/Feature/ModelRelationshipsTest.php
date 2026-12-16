<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\LandlordProfile;
use App\Models\ListingReport;
use App\Models\LiveabilityScore;
use App\Models\NearbyFacility;
use App\Models\OtpVerification;
use App\Models\Payment;
use App\Models\Property;
use App\Models\PropertyImage;
use App\Models\PropertyRule;
use App\Models\PropertyView;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\TenantProfile;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ModelRelationshipsTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Model relationship tests require DB_CONNECTION=sqlite and DB_DATABASE=:memory:. Use MySqlSchemaTest for read-only checks of smart_rental.');
        }
    }

    /** @return array<string, array{class-string<Model>, string, class-string<Model>, string}> */
    public static function relationships(): array
    {
        return [
            'TenantProfile.user' => [TenantProfile::class, 'user', User::class, 'tenantProfile'],
            'LandlordProfile.user' => [LandlordProfile::class, 'user', User::class, 'landlordProfile'],
            'OtpVerification.user' => [OtpVerification::class, 'user', User::class, 'otpVerifications'],
            'Property.landlordProfile' => [Property::class, 'landlordProfile', LandlordProfile::class, 'properties'],
            'PropertyRule.property' => [PropertyRule::class, 'property', Property::class, 'rules'],
            'PropertyImage.property' => [PropertyImage::class, 'property', Property::class, 'images'],
            'LiveabilityScore.property' => [LiveabilityScore::class, 'property', Property::class, 'liveabilityScoreRecord'],
            'NearbyFacility.property' => [NearbyFacility::class, 'property', Property::class, 'nearbyFacilities'],
            'PropertyView.property' => [PropertyView::class, 'property', Property::class, 'views'],
            'PropertyView.user' => [PropertyView::class, 'user', User::class, 'propertyViews'],
            'RentalApplication.property' => [RentalApplication::class, 'property', Property::class, 'rentalApplications'],
            'RentalApplication.tenantProfile' => [RentalApplication::class, 'tenantProfile', TenantProfile::class, 'rentalApplications'],
            'RentalApplication.reviewer' => [RentalApplication::class, 'reviewer', User::class, 'reviewedRentalApplications'],
            'Rental.rentalApplication' => [Rental::class, 'rentalApplication', RentalApplication::class, 'rental'],
            'Payment.rental' => [Payment::class, 'rental', Rental::class, 'payments'],
            'Payment.user' => [Payment::class, 'user', User::class, 'payments'],
            'ChatThread.rentalApplication' => [ChatThread::class, 'rentalApplication', RentalApplication::class, 'chatThread'],
            'ChatMessage.chatThread' => [ChatMessage::class, 'chatThread', ChatThread::class, 'messages'],
            'ChatMessage.sender' => [ChatMessage::class, 'sender', User::class, 'chatMessages'],
            'ListingReport.property' => [ListingReport::class, 'property', Property::class, 'listingReports'],
            'ListingReport.reporter' => [ListingReport::class, 'reporter', User::class, 'listingReports'],
            'ListingReport.reviewer' => [ListingReport::class, 'reviewer', User::class, 'reviewedListingReports'],
        ];
    }

    #[DataProvider('relationships')]
    public function test_relationships_retrieve_the_correct_parent_and_child(string $childClass, string $belongsTo, string $parentClass, string $inverse): void
    {
        $parent = $parentClass::factory()->create();
        $otherParent = $parentClass::factory()->create();
        $child = $childClass::factory()->for($parent, $belongsTo)->create();

        $reloaded = $child->fresh([$belongsTo]);
        $related = $parent->fresh([$inverse])->getRelation($inverse);
        $unrelated = $otherParent->fresh([$inverse])->getRelation($inverse);

        $this->assertTrue($reloaded->getRelation($belongsTo)->is($parent));
        if ($related instanceof Collection) {
            $this->assertSame([$child->getKey()], $related->modelKeys());
            $this->assertCount(0, $unrelated);
        } else {
            $this->assertTrue($related->is($child));
            $this->assertNull($unrelated);
        }
    }

    public function test_rentals_and_chats_resolve_property_and_tenant_through_the_application(): void
    {
        $rental = Rental::factory()->create();
        $application = $rental->rentalApplication;
        $thread = ChatThread::factory()->for($application, 'rentalApplication')->create();

        $rental = $rental->fresh(['property', 'tenantProfile']);
        $thread = $thread->fresh(['property', 'tenantProfile']);

        $this->assertTrue($rental->property->is($application->property));
        $this->assertTrue($rental->tenantProfile->is($application->tenantProfile));
        $this->assertTrue($thread->property->is($application->property));
        $this->assertTrue($thread->tenantProfile->is($application->tenantProfile));
        $this->assertSame([$rental->id], $application->property->rentals()->get()->modelKeys());
        $this->assertSame([$rental->id], $application->tenantProfile->rentals()->get()->modelKeys());
    }

    public function test_optional_profiles_guests_and_unconverted_applications_return_null(): void
    {
        $user = User::factory()->create();
        $application = RentalApplication::factory()->create();
        $report = ListingReport::factory()->create();
        $view = PropertyView::factory()->create();

        $this->assertNull($user->tenantProfile);
        $this->assertNull($user->landlordProfile);
        $this->assertNull($application->rental);
        $this->assertNull($application->chatThread);
        $this->assertNull($application->reviewer);
        $this->assertNull($report->reporter);
        $this->assertNull($report->reviewer);
        $this->assertNull($view->user);
    }

    public function test_authentication_hashing_and_email_verification_are_preserved(): void
    {
        $user = User::factory()->unverified()->create(['password' => 'test-password-123']);

        $this->assertTrue(Hash::check('test-password-123', $user->password));
        $this->assertTrue(Auth::attempt(['email' => $user->email, 'password' => 'test-password-123']));
        $this->assertFalse($user->hasVerifiedEmail());
        $user->markEmailAsVerified();
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertArrayNotHasKey('password', $user->toArray());
        $this->assertArrayNotHasKey('remember_token', $user->toArray());
    }

    public function test_database_notifications_can_be_saved_retrieved_and_marked_read(): void
    {
        $user = User::factory()->create();

        $user->notify(new class extends Notification
        {
            public function via(object $notifiable): array
            {
                return ['database'];
            }

            public function toDatabase(object $notifiable): array
            {
                return ['message' => 'Application approved'];
            }
        });

        $notification = $user->unreadNotifications()->sole();
        $this->assertSame(['message' => 'Application approved'], $notification->data);
        $this->assertTrue($notification->notifiable->is($user));
        $notification->markAsRead();
        $this->assertSame(0, $user->unreadNotifications()->count());
        $this->assertSame(1, $user->readNotifications()->count());
    }

    /** @return array<string, array{class-string<Model>}> */
    public static function models(): array
    {
        return [
            'User' => [User::class],
            'TenantProfile' => [TenantProfile::class],
            'LandlordProfile' => [LandlordProfile::class],
            'OtpVerification' => [OtpVerification::class],
            'Property' => [Property::class],
            'PropertyRule' => [PropertyRule::class],
            'PropertyImage' => [PropertyImage::class],
            'LiveabilityScore' => [LiveabilityScore::class],
            'NearbyFacility' => [NearbyFacility::class],
            'PropertyView' => [PropertyView::class],
            'RentalApplication' => [RentalApplication::class],
            'Rental' => [Rental::class],
            'Payment' => [Payment::class],
            'ChatThread' => [ChatThread::class],
            'ChatMessage' => [ChatMessage::class],
            'ListingReport' => [ListingReport::class],
        ];
    }

    #[DataProvider('models')]
    public function test_primary_keys_and_ownership_cannot_be_mass_assigned(string $modelClass): void
    {
        $model = new $modelClass;
        $attributes = [
            'id' => 123, 'user_id' => 123, 'property_id' => 123,
            'landlord_profile_id' => 123, 'tenant_profile_id' => 123,
            'rental_application_id' => 123, 'rental_id' => 123,
            'chat_thread_id' => 123, 'sender_id' => 123, 'reporter_id' => 123,
            'reviewed_by' => 123, 'created_at' => '2020-01-01',
        ];

        if ($model->getFillable() === []) {
            $this->expectException(MassAssignmentException::class);
            $model->fill($attributes);
        } else {
            $model->fill($attributes);
            $this->assertSame([], $model->getAttributes());
        }
    }

    public function test_privileged_user_and_workflow_fields_cannot_be_mass_assigned(): void
    {
        $user = new User;
        $application = new RentalApplication;
        $property = new Property;
        $report = new ListingReport;

        $user->fill(['name' => 'Tenant', 'phone' => '0123456789', 'role' => 'admin', 'account_status' => 'active', 'email_verified_at' => '2026-01-01']);
        $application->fill(['status' => 'approved', 'reviewed_at' => '2026-01-01', 'preference_match_score' => 100]);
        $property->fill(['occupied_slots' => 99, 'reserved_slots' => 99, 'view_count' => 99, 'liveability_score' => 100, 'platform_fee' => 0, 'status' => 'active']);
        $report->fill(['status' => 'resolved', 'moderation_action' => 'dismissed', 'reviewed_at' => '2026-01-01']);

        $this->assertSame(['name' => 'Tenant', 'phone' => '0123456789'], $user->getAttributes());
        $this->assertSame([], $application->getAttributes());
        $this->assertSame([], $property->getAttributes());
        $this->assertSame([], $report->getAttributes());
    }

    /** @return array<string, array{class-string<Model>, array<string, mixed>, array<string, mixed>, array<string, string>}> */
    public static function castExamples(): array
    {
        return [
            'tenant preferences and dates' => [TenantProfile::class,
                ['preferences' => ['pets' => false], 'preferred_budget_min' => '650.5', 'date_of_birth' => '2000-02-03'],
                ['preferences' => ['pets' => false], 'preferred_budget_min' => '650.50'], ['date_of_birth' => '2000-02-03']],
            'otp timestamps and attempts' => [OtpVerification::class,
                ['expires_at' => '2026-11-01 12:30:00', 'verified_at' => null, 'attempts' => '2'],
                ['attempts' => 2, 'verified_at' => null], ['expires_at' => '2026-11-01 12:30:00']],
            'property amounts coordinates amenities and slots' => [Property::class,
                ['monthly_rent' => '800.1', 'latitude' => '3.0738', 'amenities' => ['wifi', 'parking'], 'total_slots' => '3', 'available_from' => '2026-11-01', 'liveability_score' => null],
                ['monthly_rent' => '800.10', 'latitude' => '3.0738000', 'amenities' => ['wifi', 'parking'], 'total_slots' => 3, 'liveability_score' => null], ['available_from' => '2026-11-01']],
            'rule booleans and minimum stay' => [PropertyRule::class,
                ['smoking_allowed' => 0, 'pets_allowed' => 1, 'visitors_allowed' => 0, 'cooking_allowed' => 1, 'minimum_stay_months' => '6'],
                ['smoking_allowed' => false, 'pets_allowed' => true, 'visitors_allowed' => false, 'cooking_allowed' => true, 'minimum_stay_months' => 6], []],
            'image cover and ordering' => [PropertyImage::class,
                ['is_cover' => 1, 'sort_order' => '2'], ['is_cover' => true, 'sort_order' => 2], []],
            'liveability categories and calculation time' => [LiveabilityScore::class,
                ['overall_score' => '75.5', 'category_scores' => ['transport' => 80], 'calculation_details' => ['version' => 1], 'calculated_at' => '2026-11-01 12:30:00'],
                ['overall_score' => '75.50', 'category_scores' => ['transport' => 80], 'calculation_details' => ['version' => 1]], ['calculated_at' => '2026-11-01 12:30:00']],
            'facility distance and coordinates' => [NearbyFacility::class,
                ['distance_meters' => '500.1', 'longitude' => '101.5183', 'travel_time_minutes' => '5'],
                ['distance_meters' => '500.10', 'longitude' => '101.5183000', 'travel_time_minutes' => 5], []],
            'view time' => [PropertyView::class,
                ['viewed_at' => '2026-11-01 12:30:00'], [], ['viewed_at' => '2026-11-01 12:30:00']],
            'application match and preferences' => [RentalApplication::class,
                ['preferences' => ['wifi' => true], 'preference_match_details' => ['matched' => 2], 'preference_match_score' => '87.5', 'duration_months' => '12', 'move_in_date' => '2026-11-01', 'reviewed_at' => null],
                ['preferences' => ['wifi' => true], 'preference_match_details' => ['matched' => 2], 'preference_match_score' => '87.50', 'duration_months' => 12, 'reviewed_at' => null], ['move_in_date' => '2026-11-01']],
            'rental money slots and dates' => [Rental::class,
                ['monthly_rent' => '800.1', 'service_fee' => '24.1', 'occupied_slots' => '2', 'start_date' => '2026-11-01', 'activated_at' => '2026-11-01 12:30:00'],
                ['monthly_rent' => '800.10', 'service_fee' => '24.10', 'occupied_slots' => 2], ['start_date' => '2026-11-01', 'activated_at' => '2026-11-01 12:30:00']],
            'payment money gateway and receipt time' => [Payment::class,
                ['amount' => '800.1', 'service_fee' => '24.1', 'total_amount' => '824.2', 'gateway_response' => ['transaction' => 'TX-1'], 'due_date' => '2026-11-01', 'receipt_issued_at' => '2026-11-01 12:30:00'],
                ['amount' => '800.10', 'service_fee' => '24.10', 'total_amount' => '824.20', 'gateway_response' => ['transaction' => 'TX-1']], ['due_date' => '2026-11-01', 'receipt_issued_at' => '2026-11-01 12:30:00']],
            'thread times' => [ChatThread::class,
                ['opened_at' => '2026-11-01 12:30:00', 'closed_at' => null], ['closed_at' => null], ['opened_at' => '2026-11-01 12:30:00']],
            'message read time' => [ChatMessage::class,
                ['read_at' => '2026-11-01 12:30:00'], [], ['read_at' => '2026-11-01 12:30:00']],
            'report review time' => [ListingReport::class,
                ['reviewed_at' => '2026-11-01 12:30:00'], [], ['reviewed_at' => '2026-11-01 12:30:00']],
        ];
    }

    #[DataProvider('castExamples')]
    public function test_attributes_round_trip_with_the_correct_types(string $modelClass, array $attributes, array $expectedValues, array $expectedDates): void
    {
        $model = $modelClass::factory()->create($attributes);

        $reloaded = $model->fresh();

        foreach ($expectedValues as $attribute => $expected) {
            $this->assertSame($expected, $reloaded->getAttribute($attribute), $attribute);
        }
        foreach ($expectedDates as $attribute => $expected) {
            $value = $reloaded->getAttribute($attribute);
            $this->assertInstanceOf(CarbonInterface::class, $value, $attribute);
            $this->assertSame($expected, $value->format(strlen($expected) === 10 ? 'Y-m-d' : 'Y-m-d H:i:s'), $attribute);
        }
    }

    public function test_listing_score_and_score_record_are_both_preserved_in_serialization(): void
    {
        $score = LiveabilityScore::factory()->for(
            Property::factory()->state(['liveability_score' => '75.50']),
            'property'
        )->create(['overall_score' => '75.50']);

        $data = $score->property->load('liveabilityScoreRecord')->toArray();

        $this->assertSame('75.50', $data['liveability_score']);
        $this->assertSame($score->id, $data['liveability_score_record']['id']);
    }

    public function test_otp_values_are_hashed_on_assignment(): void
    {
        $otp = OtpVerification::factory()->make(['otp_hash' => '123456']);

        $this->assertTrue(Hash::check('123456', $otp->otp_hash));
    }

    public function test_secrets_are_hidden_from_serialization(): void
    {
        $otp = OtpVerification::factory()->make();
        $payment = Payment::factory()->make(['rental_id' => 1, 'user_id' => 1, 'amount' => 800, 'service_fee' => 24, 'gateway_response' => ['token' => 'secret']]);

        $this->assertArrayNotHasKey('otp_hash', $otp->toArray());
        $this->assertArrayNotHasKey('gateway_response', $payment->toArray());
    }
}
