<?php

namespace Tests\Feature;

use App\Models\ListingReport;
use App\Models\LiveabilityScore;
use App\Models\NearbyFacility;
use App\Models\OtpVerification;
use App\Models\Property;
use App\Models\PropertyImage;
use App\Models\PropertyRule;
use App\Models\PropertyView;
use App\Models\User;
use App\Services\PropertyViewTracker;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PublicPropertyTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Public property write tests require SQLite :memory:, never smart_rental.');
        }
        Http::preventStrayRequests();
        Mail::fake();
        Storage::fake('public');
    }

    private function listing(array $attributes = [], ?array $rules = null): Property
    {
        $property = Property::factory()->create($attributes)->refresh();
        if ($rules !== null) {
            PropertyRule::factory()->for($property)->create($rules);
        }

        return $property;
    }

    private function ids(array $filters = []): array
    {
        $response = $this->get(route('properties.index', $filters + ['preference_mode' => 'strict', 'sort' => 'newest']));
        $response->assertOk();

        return $response->viewData('properties')->modelKeys();
    }

    public function test_guest_browsing_has_marketplace_cards_and_does_not_track_list_views(): void
    {
        $property = $this->listing(['title' => 'Room in Shah Alam', 'liveability_score' => '79.40']);
        PropertyImage::factory()->for($property)->create(['is_cover' => true, 'image_path' => 'images/development/room.svg']);

        $this->get('/properties')->assertOk()->assertSee('Room in Shah Alam')->assertSee('RM 800.00')->assertSee('79.40 / 100')
            ->assertSee('1 available slots')->assertSee('View Details')->assertSee('images/development/room.svg');

        $this->assertDatabaseCount('property_views', 0);
        $this->assertSame(0, $property->refresh()->view_count);
        Mail::assertNothingSent();
    }

    public static function hiddenStatuses(): array
    {
        return ['inactive' => ['inactive'], 'archived' => ['archived'], 'suspended' => ['suspended'], 'removed' => ['removed'], 'unknown' => ['admin_review']];
    }

    #[DataProvider('hiddenStatuses')]
    public function test_non_active_listings_are_hidden_and_direct_access_does_not_count(string $status): void
    {
        $hidden = $this->listing(['status' => $status, 'title' => 'Hidden listing']);
        $visible = $this->listing(['title' => 'Visible listing']);

        $this->assertSame([$visible->id], $this->ids());
        $this->get('/properties/'.$hidden->id)->assertNotFound();
        $this->actingAs(User::factory()->tenant()->create())->get('/properties/'.$hidden->id.'/apply')->assertNotFound();
        $this->assertSame(0, $hidden->refresh()->view_count);
        $this->assertDatabaseCount('property_views', 0);
    }

    public function test_suspended_or_unverified_landlord_listings_are_not_public(): void
    {
        $suspended = $this->listing();
        $suspended->landlordProfile->user->forceFill(['account_status' => 'suspended'])->save();
        $unverified = $this->listing();
        $unverified->landlordProfile->user->forceFill(['email_verified_at' => null])->save();

        $this->assertSame([], $this->ids());
        $this->get('/properties/'.$suspended->id)->assertNotFound();
        $this->get('/properties/'.$unverified->id)->assertNotFound();
        $this->assertDatabaseCount('property_views', 0);
    }

    public static function searchableFields(): array
    {
        return ['title' => ['title'], 'city' => ['city'], 'state' => ['state'], 'address' => ['address']];
    }

    #[DataProvider('searchableFields')]
    public function test_keyword_search_matches_each_location_field_case_insensitively(string $field): void
    {
        $match = $this->listing([$field => 'Unique SENTOSA location']);
        $this->listing();
        $this->listing([$field => 'Unique SENTOSA location', 'status' => 'removed']);

        $this->assertSame([$match->id], $this->ids(['q' => 'sentosa']));
    }

    public function test_keyword_search_treats_wildcards_literally_and_binds_injection_strings(): void
    {
        $match = $this->listing(['title' => '100%_special! room']);
        $this->listing(['title' => '100 percent room']);

        $this->assertSame([$match->id], $this->ids(['q' => '%_special!']));
        $this->assertSame([], $this->ids(['q' => "' OR 1=1 --"]));
    }

    public function test_city_and_location_filters_use_existing_location_columns(): void
    {
        $match = $this->listing(['city' => 'Subang Jaya', 'state' => 'Selangor', 'address' => 'Jalan SS15/4']);
        $this->listing(['city' => 'Kuala Lumpur', 'state' => 'Wilayah Persekutuan', 'address' => 'Jalan Ampang']);

        $this->assertSame([$match->id], $this->ids(['city' => 'subang']));
        $this->assertSame([$match->id], $this->ids(['location' => 'SS15/4']));
        $this->assertSame([$match->id], $this->ids(['city' => 'Subang', 'location' => 'Selangor']));
    }

    public function test_minimum_and_maximum_prices_include_exact_boundaries(): void
    {
        $low = $this->listing(['monthly_rent' => '500.00']);
        $middle = $this->listing(['monthly_rent' => '750.50']);
        $high = $this->listing(['monthly_rent' => '1000.00']);

        $this->assertSame([$high->id, $middle->id], $this->ids(['min_rent' => '750.50']));
        $this->assertSame([$middle->id, $low->id], $this->ids(['max_rent' => '750.50']));
        $this->assertSame([$middle->id], $this->ids(['min_rent' => '750.50', 'max_rent' => '750.50']));
    }

    public function test_property_type_filter_matches_only_requested_type(): void
    {
        $apartment = $this->listing(['property_type' => 'apartment']);
        $this->listing(['property_type' => 'room']);

        $this->assertSame([$apartment->id], $this->ids(['property_type' => 'apartment']));
    }

    public static function rulePreferences(): array
    {
        return [
            'preferred gender' => [['preferred_gender' => 'female'], ['preferred_gender' => 'female'], ['preferred_gender' => 'male']],
            'non smoking' => [['non_smoking' => 1], ['smoking_allowed' => false], ['smoking_allowed' => true]],
            'pets allowed' => [['pet_friendly' => 1], ['pets_allowed' => true], ['pets_allowed' => false]],
            'student' => [['student_friendly' => 1], ['preferred_occupation' => 'Student'], ['preferred_occupation' => 'Professional']],
            'working adult' => [['working_adult_friendly' => 1], ['preferred_occupation' => 'Working adult'], ['preferred_occupation' => 'Student']],
            'quiet declared' => [['quiet_environment' => 1], ['quiet_environment' => true], ['quiet_environment' => false]],
        ];
    }

    #[DataProvider('rulePreferences')]
    public function test_house_rule_filters_match_declared_preferences_only(array $filters, array $matchingRules, array $otherRules): void
    {
        $match = $this->listing([], $matchingRules);
        $this->listing([], $otherRules);
        $this->listing();

        $this->assertSame([$match->id], $this->ids($filters));
    }

    public function test_quiet_text_alone_and_unknown_declaration_do_not_imply_quiet_environment(): void
    {
        $unknown = $this->listing([], ['additional_rules' => 'Quiet hours after 10 pm.']);
        $explicit = $this->listing([], ['quiet_environment' => true]);

        $this->assertSame([$explicit->id], $this->ids(['quiet_environment' => 1]));
        $this->assertNull($unknown->rules->quiet_environment);
        $this->get('/properties/'.$unknown->id)->assertOk()->assertSee('Quiet environment')->assertSee('Not specified');
    }

    public function test_shared_occupation_preference_supports_both_groups_without_guessing_free_text(): void
    {
        $both = $this->listing([], ['preferred_occupation' => 'student_or_professional']);
        $any = $this->listing([], ['preferred_occupation' => 'Any']);
        $this->listing([], ['preferred_occupation' => 'No students or working adults']);

        $this->assertSame([$any->id, $both->id], $this->ids(['student_friendly' => 1, 'working_adult_friendly' => 1]));
    }

    public function test_available_only_filter_subtracts_occupied_and_reserved_slots(): void
    {
        $available = $this->listing(['total_slots' => 4, 'occupied_slots' => 1, 'reserved_slots' => 2]);
        $full = $this->listing(['total_slots' => 3, 'occupied_slots' => 1, 'reserved_slots' => 2]);

        $this->assertSame([$available->id], $this->ids(['available_only' => 1]));
        $this->assertSame([$available->id], $this->ids(['available_only' => 0]));
    }

    public function test_combined_filters_apply_together_and_false_flags_do_not_filter(): void
    {
        $match = $this->listing(['title' => 'Student room', 'city' => 'Subang Jaya', 'monthly_rent' => 650, 'property_type' => 'room', 'total_slots' => 2],
            ['preferred_gender' => 'female', 'preferred_occupation' => 'student_or_professional', 'smoking_allowed' => false, 'pets_allowed' => true, 'quiet_environment' => true]);
        $this->listing(['title' => 'Student room', 'city' => 'Subang Jaya', 'monthly_rent' => 650], ['pets_allowed' => false]);

        $this->assertSame([$match->id], $this->ids(['q' => 'student', 'city' => 'Subang', 'min_rent' => 600, 'max_rent' => 700, 'property_type' => 'room',
            'preferred_gender' => 'female', 'non_smoking' => 1, 'pet_friendly' => 1, 'student_friendly' => 1, 'working_adult_friendly' => 1, 'quiet_environment' => 1, 'available_only' => 1]));
        $this->assertCount(2, $this->ids(['pet_friendly' => 0, 'non_smoking' => 0]));
    }

    public function test_sorting_uses_stable_ties_and_places_missing_scores_last(): void
    {
        $old = $this->listing(['monthly_rent' => 700, 'liveability_score' => 50, 'created_at' => '2026-01-01']);
        $new = $this->listing(['monthly_rent' => 500, 'liveability_score' => 90, 'created_at' => '2026-02-01']);
        $tie = $this->listing(['monthly_rent' => 700, 'liveability_score' => 50, 'created_at' => '2026-01-01']);
        $unscored = $this->listing(['monthly_rent' => 1000, 'liveability_score' => null, 'created_at' => '2025-01-01']);

        $this->assertSame([$new->id, $tie->id, $old->id, $unscored->id], $this->ids(['sort' => 'newest']));
        $this->assertSame([$new->id, $tie->id, $old->id, $unscored->id], $this->ids(['sort' => 'rent_asc']));
        $this->assertSame([$unscored->id, $tie->id, $old->id, $new->id], $this->ids(['sort' => 'rent_desc']));
        $this->assertSame([$new->id, $tie->id, $old->id, $unscored->id], $this->ids(['sort' => 'score_desc']));
    }

    public function test_pagination_preserves_validated_filters_and_sort_without_untrusted_keys(): void
    {
        Property::factory()->count(11)->create(['city' => 'Shah Alam']);

        $response = $this->get('/properties?city=Shah+Alam&sort=rent_asc&available_only=1&unexpected=private-value');

        $response->assertOk()->assertSee('city=Shah%20Alam')->assertSee('sort=rent_asc')->assertSee('available_only=1')->assertDontSee('private-value');
        $this->assertCount(9, $response->viewData('properties'));
        $this->assertSame(11, $response->viewData('properties')->total());
        $this->assertCount(2, $this->get('/properties?city=Shah+Alam&sort=rent_asc&available_only=1&page=2')->assertOk()->viewData('properties'));
    }

    public static function invalidFilters(): array
    {
        return [
            'keyword array' => ['q', ['bad']], 'keyword length' => ['q', str_repeat('a', 121)],
            'city length' => ['city', str_repeat('a', 101)], 'location length' => ['location', str_repeat('a', 256)],
            'negative minimum' => ['min_rent', -1], 'negative maximum' => ['max_rent', -1],
            'invalid minimum' => ['min_rent', 'abc'], 'invalid maximum' => ['max_rent', 'abc'],
            'price precision' => ['min_rent', '12.001'], 'price overflow' => ['max_rent', 100000000],
            'invalid type' => ['property_type', 'castle'], 'invalid gender' => ['preferred_gender', 'unknown'],
            'sort injection' => ['sort', 'monthly_rent desc; DROP TABLE users'], 'page zero' => ['page', 0],
            'page fractional' => ['page', 1.5], 'page limit' => ['page', 100001],
            'non smoking boolean' => ['non_smoking', 'yes'], 'pets boolean' => ['pet_friendly', 'yes'],
            'student boolean' => ['student_friendly', 'yes'], 'working boolean' => ['working_adult_friendly', 'yes'],
            'quiet boolean' => ['quiet_environment', 'yes'], 'availability boolean' => ['available_only', 'yes'],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_redirect_to_clean_search_page_with_errors(string $field, mixed $value): void
    {
        $this->get(route('properties.index', [$field => $value]))->assertRedirectToRoute('properties.index')->assertSessionHasErrors($field);
        $response = $this->withCookie(config('session.cookie'), session()->getId())->get('/properties')->assertOk();
        $response->assertSee('Please check your filters');
        $this->assertDatabaseCount('property_views', 0);
    }

    public function test_reversed_price_range_has_clear_validation_message(): void
    {
        $this->get('/properties?min_rent=900&max_rent=500')->assertRedirectToRoute('properties.index')
            ->assertSessionHasErrors(['max_rent' => 'Maximum rent must be greater than or equal to minimum rent.']);
    }

    public function test_malformed_shared_old_input_cannot_break_the_marketplace_form(): void
    {
        $this->withSession(['_old_input' => ['q' => ['unexpected'], 'city' => ['unexpected'],
            'property_filters' => ['q' => ['nested'], 'city' => ['nested'], 'min_rent' => ['nested']]]])
            ->get('/properties')->assertOk()->assertDontSee('unexpected')->assertDontSee('nested');
    }

    public function test_no_results_reset_filters_and_unscored_placeholder_are_visible(): void
    {
        $this->get('/properties')->assertOk()->assertSee('No properties match your search')->assertSee('Reset Filters');
        $this->listing();

        $this->get('/properties')->assertOk()->assertSee('Not scored yet');
    }

    public function test_guest_details_display_gallery_rules_prices_slots_stored_scores_and_mock_facilities(): void
    {
        $property = $this->listing(['title' => 'Furnished Subang room', 'total_slots' => 4, 'occupied_slots' => 1, 'reserved_slots' => 1, 'liveability_score' => '79.40'],
            ['preferred_gender' => 'female', 'preferred_occupation' => 'Student', 'quiet_environment' => true, 'additional_rules' => 'Respect quiet hours.']);
        PropertyImage::factory()->count(2)->for($property)->create();
        LiveabilityScore::factory()->for($property)->create();
        NearbyFacility::factory()->for($property)->create(['name' => '[MOCK] Community hospital', 'distance_meters' => 650]);

        $response = $this->get('/properties/'.$property->id);

        $response->assertOk()->assertSee('Furnished Subang room')->assertSee($property->address)->assertSee('RM 800.00')->assertSee('RM 24.00')
            ->assertSee('Total')->assertSee('Occupied')->assertSee('Reserved')->assertSee('Available')->assertSee('79.40')->assertSee('Healthcare')
            ->assertSee('[MOCK] Community hospital')->assertSee('0.65 km')->assertSee('not been verified through Google Maps')
            ->assertSee($property->landlordProfile->user->name)->assertSee('Respect quiet hours.')->assertSee('Yes — landlord declared')->assertSee('Apply for Rental');
        $this->assertCount(2, $response->viewData('property')->images);
        $this->assertSame(1, $property->refresh()->view_count);
        $this->assertDatabaseCount('rental_applications', 0);
    }

    public function test_details_without_optional_relations_have_local_placeholder_and_clear_empty_states(): void
    {
        $property = $this->listing();

        $this->get('/properties/'.$property->id)->assertOk()->assertSee('images/development/room.svg')->assertSee('No photos uploaded yet')
            ->assertSee('House rules have not been specified')->assertSee('No nearby facilities have been recorded')->assertSee('Not scored yet');
    }

    public function test_public_details_never_expose_private_owner_or_internal_moderation_fields(): void
    {
        $property = $this->listing();
        $owner = $property->landlordProfile->user;
        $owner->forceFill(['email' => 'private-owner@example.test', 'phone' => '+60123456789'])->save();
        $property->landlordProfile->forceFill(['contact_phone' => '+60999888777', 'bio' => 'private landlord biography'])->save();
        ListingReport::factory()->for($property)->create(['moderation_notes' => 'PRIVATE_MODERATION_NOTES']);
        $owner->otpVerifications()->save(OtpVerification::factory()->make());

        $response = $this->get('/properties/'.$property->id)->assertOk();

        foreach ([$owner->email, $owner->phone, '+60999888777', 'private landlord biography', 'PRIVATE_MODERATION_NOTES', $owner->password, $owner->otpVerifications()->sole()->otp_hash] as $private) {
            $response->assertDontSee($private, false);
        }
    }

    public function test_guest_apply_preserves_intended_destination_and_login_returns_verified_tenant(): void
    {
        $property = $this->listing();
        $tenant = User::factory()->tenant()->create();

        $this->get('/properties/'.$property->id.'/apply')->assertRedirectToRoute('login')->assertSessionHas('url.intended', route('properties.apply', $property));
        $this->post('/login', ['email' => $tenant->email, 'password' => 'password'])->assertRedirectToRoute('properties.apply', $property);
        $this->get('/properties/'.$property->id.'/apply')->assertOk()->assertSee('Submit Application')->assertSee('Submitting an application does not reserve slots');
        $this->assertDatabaseCount('rental_applications', 0);
        $this->assertDatabaseCount('property_views', 0);
    }

    public static function maliciousDestinations(): array
    {
        return ['external' => ['https://evil.test/properties/1/apply'], 'protocol relative' => ['//evil.test/properties/1/apply'],
            'admin route' => ['http://localhost/admin/dashboard'], 'suffix query' => ['http://localhost/properties/1/apply?redirect=https://evil.test'], 'path tricks' => ['http://localhost/admin/../properties/1/apply']];
    }

    #[DataProvider('maliciousDestinations')]
    public function test_login_never_uses_untrusted_apply_destination(string $url): void
    {
        $tenant = User::factory()->tenant()->create();

        $this->withSession(['url.intended' => $url])->post('/login', ['email' => $tenant->email, 'password' => 'password'])->assertRedirectToRoute('dashboard');
    }

    public function test_landlord_login_does_not_follow_tenant_apply_destination(): void
    {
        $property = $this->listing();
        $landlord = $property->landlordProfile->user;

        $this->withSession(['url.intended' => route('properties.apply', $property)])->post('/login', ['email' => $landlord->email, 'password' => 'password'])->assertRedirectToRoute('dashboard');
        $this->get('/properties/'.$property->id.'/apply')->assertForbidden();
    }

    public function test_email_verification_returns_tenant_to_the_original_apply_placeholder(): void
    {
        $property = $this->listing();
        $tenant = User::factory()->tenant()->unverified()->create();
        $tenant->otpVerifications()->save(OtpVerification::factory()->make(['verified_at' => null]));

        $this->actingAs($tenant)->get('/properties/'.$property->id.'/apply')->assertRedirectToRoute('verification.notice');
        $this->post('/email/verify', ['otp' => '123456'])->assertRedirectToRoute('properties.apply', $property);
        $this->get('/properties/'.$property->id.'/apply')->assertOk()->assertSee('Submit Application');
        $this->assertDatabaseCount('rental_applications', 0);
        Mail::assertNothingSent();
    }

    public function test_full_property_remains_hidden_and_requires_authorized_customers(): void
    {
        $property = $this->listing(['total_slots' => 1, 'occupied_slots' => 1]);
        $url = '/properties/'.$property->id.'/apply';
        $this->actingAs(User::factory()->tenant()->unverified()->create())->get($url)->assertRedirectToRoute('verification.notice');
        $this->actingAs(User::factory()->tenant()->create(['account_status' => 'suspended']))->get($url)->assertRedirectToRoute('login');
        $this->actingAs(User::factory()->admin()->create())->get($url)->assertForbidden();
        $this->actingAs($property->landlordProfile->user)->get($url)->assertForbidden();
        $this->get('/properties/'.$property->id)->assertNotFound();
        $this->actingAs(User::factory()->tenant()->create())->get($url)->assertNotFound();
        $this->post($url, ['property_id' => $property->id])->assertSessionHasErrors(['move_in_date', 'duration_months', 'requested_slots']);
        $this->assertDatabaseCount('rental_applications', 0);
        $this->assertSame(1, $property->refresh()->occupied_slots);
    }

    public function test_guest_views_deduplicate_for_thirty_minutes_without_raw_ip_user_agent_or_session_identifier(): void
    {
        $this->freezeTime();
        $property = $this->listing();
        $this->withSession(['property_view_token' => 'visitor-one']);

        $this->get('/properties/'.$property->id)->assertOk();
        $this->get('/properties/'.$property->id)->assertOk();
        $this->travel(29)->minutes();
        $this->get('/properties/'.$property->id)->assertOk();
        $this->assertSame(1, $property->refresh()->view_count);
        $view = PropertyView::sole();
        $this->assertNull($view->user_id);
        $this->assertNull($view->ip_address);
        $this->assertNull($view->user_agent);
        $this->assertSame(hash('sha256', 'visitor-one'), $view->session_id);
        $this->assertNotSame(session()->getId(), $view->session_id);
        $this->travel(1)->minutes();
        $this->get('/properties/'.$property->id)->assertOk();
        $this->assertSame(2, $property->refresh()->view_count);
        $this->assertDatabaseCount('property_views', 2);
    }

    public function test_distinct_guest_sessions_are_counted_separately_and_per_property(): void
    {
        $first = $this->listing();
        $second = $this->listing();

        $this->withSession(['property_view_token' => 'visitor-one'])->get('/properties/'.$first->id)->assertOk();
        $this->withSession(['property_view_token' => 'visitor-two'])->get('/properties/'.$first->id)->assertOk();
        $this->get('/properties/'.$second->id)->assertOk();
        $this->assertSame(2, $first->refresh()->view_count);
        $this->assertSame(1, $second->refresh()->view_count);
        $this->assertDatabaseCount('property_views', 3);
    }

    public function test_authenticated_view_identity_deduplicates_across_sessions(): void
    {
        $property = $this->listing();
        $tenant = User::factory()->tenant()->create();

        $this->actingAs($tenant)->withSession(['property_view_token' => 'session-one'])->get('/properties/'.$property->id)->assertOk();
        $this->withSession(['property_view_token' => 'session-two'])->get('/properties/'.$property->id)->assertOk();
        $view = PropertyView::sole();
        $this->assertSame($tenant->id, $view->user_id);
        $this->assertNull($view->session_id);
        $this->assertNull($view->ip_address);
        $this->assertSame(1, $property->refresh()->view_count);
        $this->actingAs(User::factory()->tenant()->create())->get('/properties/'.$property->id)->assertOk();
        $this->assertSame(2, $property->refresh()->view_count);
    }

    public function test_tracking_failure_rolls_back_view_record_and_counter(): void
    {
        $property = $this->listing();
        Exceptions::fake();
        Property::updating(fn () => throw new RuntimeException('Simulated view counter failure.'));
        try {
            $this->get('/properties/'.$property->id)->assertServerError();
            $this->assertDatabaseCount('property_views', 0);
            $this->assertSame(0, $property->refresh()->view_count);
            Exceptions::assertReported(RuntimeException::class);
        } finally {
            Property::flushEventListeners();
        }
    }

    public function test_tracker_rechecks_stale_moderation_before_recording(): void
    {
        $property = $this->listing();
        Property::whereKey($property->id)->update(['status' => 'removed']);
        $request = Request::create('/properties/'.$property->id);
        $request->setLaravelSession(session()->driver());

        try {
            app(PropertyViewTracker::class)->record($request, $property);
            $this->fail('Stale public property must be rechecked under a lock.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Property::class, $exception->getModel());
        }
        $this->assertDatabaseCount('property_views', 0);
        $this->assertSame(0, $property->refresh()->view_count);
    }

    public function test_property_rule_schema_upgrade_preserves_existing_data_and_leaves_quiet_unknown(): void
    {
        $migration = require database_path('migrations/2026_10_13_021407_add_quiet_environment_to_property_rules_table.php');
        $migration->down();
        $property = $this->listing([], ['preferred_occupation' => 'student_or_professional', 'additional_rules' => 'Quiet hours after 10 pm.']);
        $original = $property->rules->getAttributes();

        $migration->up();

        $this->assertTrue(Schema::hasColumn('property_rules', 'quiet_environment'));
        $rule = $property->rules->fresh();
        $this->assertNull($rule->quiet_environment);
        $upgraded = $rule->getAttributes();
        unset($upgraded['quiet_environment']);
        $this->assertSame($original, $upgraded);
        $this->assertSame($property->id, $rule->property_id);
    }

    public function test_landlord_can_declare_clear_and_validate_quiet_preference_in_existing_editor(): void
    {
        $property = $this->listing([], ['quiet_environment' => null]);
        $owner = $property->landlordProfile->user;
        $data = $property->only(['title', 'description', 'property_type', 'address', 'city', 'state', 'postcode', 'latitude', 'longitude', 'monthly_rent', 'platform_fee', 'total_slots']);
        $data['rules'] = $property->rules->only(['preferred_gender', 'preferred_occupation', 'smoking_allowed', 'pets_allowed', 'visitors_allowed', 'cooking_allowed', 'minimum_stay_months', 'additional_rules']);
        $data['rules']['quiet_environment'] = 1;

        $this->actingAs($owner)->put('/landlord/properties/'.$property->id, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($property->rules->fresh()->quiet_environment);
        $this->get('/landlord/properties/'.$property->id.'/edit')->assertOk()->assertSee('Quiet environment');
        $data['rules']['quiet_environment'] = '';
        $this->put('/landlord/properties/'.$property->id, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($property->rules->fresh()->quiet_environment);
        $data['rules']['quiet_environment'] = 'yes';
        $this->put('/landlord/properties/'.$property->id, $data)->assertSessionHasErrors('rules.quiet_environment');
    }

    public function test_property_rule_text_owner_name_and_search_echo_are_html_escaped(): void
    {
        $script = '<script>alert(1)</script>';
        $property = $this->listing(['title' => $script, 'description' => $script, 'address' => $script, 'city' => $script, 'state' => $script], ['additional_rules' => $script, 'preferred_occupation' => $script]);
        $property->landlordProfile->user->forceFill(['name' => $script])->save();
        NearbyFacility::factory()->for($property)->create(['name' => $script, 'address' => $script]);
        PropertyImage::factory()->for($property)->create(['caption' => $script]);

        $this->get('/properties/'.$property->id)->assertOk()->assertSee($script)->assertDontSee($script, false);
        $this->get(route('properties.index', ['q' => $script]))->assertOk()->assertSee($script)->assertDontSee($script, false);
    }
}
