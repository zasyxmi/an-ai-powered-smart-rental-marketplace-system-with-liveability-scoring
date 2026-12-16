<?php

namespace Tests\Feature;

use App\Models\LandlordProfile;
use App\Models\Property;
use App\Models\PropertyRule;
use App\Models\User;
use App\Services\PropertyMatchingService;
use App\Services\PropertyMatchPaginator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MarketplaceMatchingTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new RuntimeException('Matching integration tests require SQLite :memory:.');
        }
        Mail::fake();
        Http::preventStrayRequests();
        // The current historical migrations omit columns still used by existing models.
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
    }

    public static function hostileMatchingInputs(): array
    {
        return [
            'sort injection' => ['sort', 'id desc; DROP TABLE properties'],
            'sort array' => ['sort', ['best_match']],
            'negative page' => ['page', -1],
            'fractional page' => ['page', '1.5'],
            'excessive page' => ['page', 100001],
            'nested location' => ['location', ['city' => 'Shah Alam']],
            'long location' => ['location', str_repeat('a', 256)],
            'long keyword' => ['q', str_repeat('a', 121)],
            'budget array' => ['min_rent', ['500']],
            'negative budget' => ['max_rent', -1],
            'malformed flag' => ['quiet_environment', 'yes'],
            'gender array' => ['preferred_gender', ['female']],
        ];
    }

    #[DataProvider('hostileMatchingInputs')]
    public function test_hostile_matching_inputs_fail_safely_before_tracking_views(string $key, mixed $value): void
    {
        $property = $this->listing();

        $this->get(route('properties.index', [$key => $value]))->assertRedirect(route('properties.index'))->assertSessionHasErrors($key);
        $this->get(route('properties.show', [$property, $key => $value]))->assertRedirect(route('properties.index'))->assertSessionHasErrors($key);

        $this->assertDatabaseCount('property_views', 0);
        $this->assertSame(0, $property->refresh()->view_count);
    }

    public function test_search_injection_is_literal_and_property_and_preference_text_are_escaped(): void
    {
        $payload = '<script>alert("matching")</script>';
        $property = $this->listing(['title' => $payload, 'description' => $payload]);

        $this->get(route('properties.index', ['q' => "' OR 1=1 --", 'city' => 'Shah Alam']))
            ->assertOk()->assertViewHas('properties', fn ($properties): bool => $properties->total() === 0);
        $this->get(route('properties.index', ['q' => $payload, 'location' => $payload]))
            ->assertOk()->assertSee($payload)->assertDontSee($payload, false);
        $this->get(route('properties.show', [$property, 'location' => $payload]))
            ->assertOk()->assertSee($payload)->assertDontSee($payload, false);

        $this->assertDatabaseCount('properties', 1);
    }

    public function test_public_browsing_does_not_allow_guest_or_tenant_property_modification(): void
    {
        $property = $this->listing();
        $before = $property->refresh()->getAttributes();

        $this->patch(route('landlord.properties.update', $property), ['title' => 'Tampered'])->assertRedirect(route('login'));
        $this->actingAs(User::factory()->tenant()->create());
        $this->patch(route('landlord.properties.update', $property), ['title' => 'Tampered'])->assertForbidden();
        $this->delete(route('landlord.properties.destroy', $property))->assertForbidden();

        $this->assertSame($before, $property->refresh()->getAttributes());
    }

    public function test_other_landlord_cannot_modify_or_delete_a_publicly_browsable_property(): void
    {
        $property = $this->listing();
        $otherLandlord = LandlordProfile::factory()->create()->user;

        $this->actingAs($otherLandlord)->get(route('properties.show', $property))->assertOk();
        $before = $property->refresh()->getAttributes();
        $this->patch(route('landlord.properties.update', $property), ['title' => 'Tampered'])->assertNotFound();
        $this->delete(route('landlord.properties.destroy', $property))->assertNotFound();

        $this->assertSame($before, $property->refresh()->getAttributes());
    }

    private function listing(array $attributes = [], ?array $rules = []): Property
    {
        $property = Property::factory()->create(array_replace(['title' => 'Student room in Shah Alam', 'city' => 'Shah Alam', 'monthly_rent' => '800.00', 'liveability_score' => '79.40'], $attributes));
        if ($rules !== null) {
            PropertyRule::factory()->for($property)->create(array_replace(['smoking_allowed' => false, 'pets_allowed' => false,
                'preferred_gender' => 'any', 'preferred_occupation' => 'student_or_professional', 'quiet_environment' => true], $rules));
        }

        return $property;
    }

    private function preferences(): array
    {
        return ['city' => 'Shah Alam', 'min_rent' => '700', 'max_rent' => '900', 'non_smoking' => '1', 'pet_friendly' => '1', 'student_friendly' => '1'];
    }

    public function test_guest_sees_eighty_percent_on_cards_without_filtering_partial_matches(): void
    {
        $property = $this->listing();
        $partial = $this->listing(['city' => 'Subang Jaya', 'monthly_rent' => '1200.00']);

        $response = $this->get(route('properties.index', $this->preferences()));

        $response->assertOk()->assertSee('Match Percentage: 80%')->assertSee('4 out of 5 preferences matched.')->assertSee('incomplete/outdated detection')->assertDontSee('79.40 / 100');
        $this->assertSame(2, $response->viewData('properties')->total());
        $this->assertSame(80.0, $response->viewData('matches')[$property->id]['match_percentage']);
        $this->assertSame(40.0, $response->viewData('matches')[$partial->id]['match_percentage']);
        $this->assertSame('79.40', $property->refresh()->liveability_score);
        Mail::assertNothingSent();
    }

    public function test_tenant_sees_same_preferences_and_scores_as_guest(): void
    {
        $property = $this->listing();

        $response = $this->actingAs(User::factory()->tenant()->create())->get(route('properties.index', $this->preferences()));

        $response->assertOk()->assertSee('Match Percentage: 80%');
        $this->assertSame(5, $response->viewData('matches')[$property->id]['selected_count']);
    }

    public static function consistencyPreferences(): array
    {
        return [
            'complete match' => [['non_smoking' => '1', 'student_friendly' => '1'], 100.0],
            'partial match' => [['non_smoking' => '1', 'pet_friendly' => '1'], 50.0],
            'unmatched' => [['pet_friendly' => '1'], 0.0],
            'unselected' => [[], null],
        ];
    }

    #[DataProvider('consistencyPreferences')]
    public function test_card_and_details_return_identical_matching_results_without_changing_liveability(array $preferences, ?float $expected): void
    {
        $property = $this->listing();
        $list = $this->get(route('properties.index', $preferences))->assertOk();

        $details = $this->get(route('properties.show', ['property' => $property->id] + $preferences))->assertOk();

        $cardResult = $list->viewData('matches')[$property->id];
        $this->assertSame($expected, $cardResult['match_percentage']);
        $this->assertSame($cardResult, $details->viewData('matchResult'));
        $this->assertSame('79.40', $property->refresh()->liveability_score);
        $this->assertArrayNotHasKey('match_percentage', $property->getAttributes());
    }

    public function test_details_preserve_preferences_and_show_selected_breakdown_and_formula(): void
    {
        $property = $this->listing();
        $filters = $this->preferences() + ['sort' => 'rent_asc', 'page' => '2'];
        $url = route('properties.show', ['property' => $property->id] + $filters);
        $list = $this->get(route('properties.index', $this->preferences()));
        $list->assertOk()->assertSee(route('properties.show', ['property' => $property->id] + $this->preferences()));

        $response = $this->get($url);

        $response->assertOk()->assertSee('Match Percentage: 80%')->assertSee('4 out of 5 preferences matched.')
            ->assertSee('Location')->assertSee('Budget')->assertSee('Non-smoking')->assertSee('Pet-friendly')->assertSee('Student-friendly')
            ->assertSee('Not Matched')->assertSee('matched preferences ÷ selected preferences × 100')->assertSee('sort=rent_asc')->assertSee('page=2');
        $actualFilters = $response->viewData('filters');
        ksort($filters);
        ksort($actualFilters);
        $this->assertSame($filters, $actualFilters);
        $this->assertFalse($response->viewData('matchResult')['breakdown']['pet_friendly']['matched']);
        $this->assertArrayNotHasKey('quiet_environment', $response->viewData('matchResult')['breakdown']);
        $this->assertArrayNotHasKey('match_percentage', $property->refresh()->getAttributes());
        $response->assertDontSee($property->landlordProfile->user->email);
    }

    public function test_all_eight_inputs_are_passed_once_to_the_existing_service(): void
    {
        $property = $this->listing([], ['pets_allowed' => true]);
        $filters = $this->preferences() + ['location' => 'Selangor', 'preferred_gender' => 'female', 'working_adult_friendly' => '1', 'quiet_environment' => '1'];
        $response = $this->get(route('properties.index', $filters))->assertOk()->assertSee('Match Percentage: 100%')->assertSee('8 out of 8 preferences matched.');

        $this->assertSame(8, $response->viewData('matches')[$property->id]['selected_count']);
        $this->get(route('properties.show', ['property' => $property->id] + $filters))->assertOk()->assertSee('Gender preference')->assertSee('Working adult-friendly')->assertSee('Quiet environment');
    }

    public function test_integration_uses_the_injected_matching_service_result(): void
    {
        $property = $this->listing();
        $result = ['matched_count' => 1, 'selected_count' => 2, 'match_percentage' => 50.0,
            'breakdown' => ['location' => ['matched' => true, 'reason' => 'Matched'], 'budget' => ['matched' => false, 'reason' => 'Unmatched']]];
        $this->mock(PropertyMatchingService::class)->shouldReceive('match')->twice()->withArgs(fn (Property $model, array $preferences): bool => $model->id === $property->id && $model->relationLoaded('rules') && $preferences === ['non_smoking' => true])->andReturn($result);

        $this->get('/properties?non_smoking=1')->assertOk()->assertSee('Match Percentage: 50%')->assertSee('1 out of 2 preferences matched.');
    }

    public function test_no_preferences_or_only_mandatory_filters_show_prompt_without_percentage(): void
    {
        $property = $this->listing();

        $this->get('/properties')->assertOk()->assertSee('Select preferences to see your match')->assertDontSee('Match Percentage:');
        $this->get('/properties?q=Student&property_type=room&available_only=1&non_smoking=0&pet_friendly=0')->assertOk()->assertSee('Select preferences to see your match')->assertDontSee('Match Percentage:');
        $this->get('/properties/'.$property->id)->assertOk()->assertSee('Select preferences to see your match')->assertDontSee('Match Percentage:');
    }

    public function test_zero_match_and_missing_rules_are_visible(): void
    {
        $property = $this->listing([], null);

        $response = $this->get('/properties?quiet_environment=1&pet_friendly=1')->assertOk()->assertSee('Match Percentage: 0%')->assertSee('0 out of 2 preferences matched.');

        $this->assertSame([$property->id], $response->viewData('properties')->modelKeys());
    }

    public function test_keyword_type_and_availability_remain_mandatory_in_compare_mode(): void
    {
        $included = $this->listing(['title' => 'Desired room']);
        $this->listing(['title' => 'Other room']);
        $this->listing(['title' => 'Desired apartment', 'property_type' => 'apartment']);
        $this->listing(['title' => 'Desired full room', 'total_slots' => 1, 'reserved_slots' => 1]);

        $response = $this->get('/properties?q=Desired&property_type=room&available_only=1&pet_friendly=1')->assertOk()->assertSee('Match Percentage: 0%');

        $this->assertSame([$included->id], $response->viewData('properties')->modelKeys());
    }

    public function test_explicit_strict_mode_preserves_existing_preference_filters(): void
    {
        $included = $this->listing([], ['pets_allowed' => true]);
        $this->listing(['city' => 'Subang Jaya']);

        $response = $this->get('/properties?city=Shah+Alam&pet_friendly=1&preference_mode=strict')->assertOk();

        $this->assertSame([$included->id], $response->viewData('properties')->modelKeys());
    }

    public function test_existing_price_sorting_and_nine_item_pagination_are_preserved(): void
    {
        $owner = LandlordProfile::factory()->create();
        Property::factory()->count(11)->for($owner)->sequence(fn ($sequence): array => ['monthly_rent' => 500 + $sequence->index * 10])->create();

        $response = $this->get('/properties?city=NoMatch&sort=rent_asc')->assertOk()->assertSee('city=NoMatch')->assertSee('sort=rent_asc');

        $this->assertCount(9, $response->viewData('properties'));
        $this->assertSame(11, $response->viewData('properties')->total());
        $this->assertSame('500.00', $response->viewData('properties')->first()->monthly_rent);
        $this->assertCount(2, $this->get('/properties?city=NoMatch&sort=rent_asc&page=2')->assertOk()->viewData('properties'));
    }

    public static function hiddenStatuses(): array
    {
        return [['suspended'], ['removed'], ['inactive'], ['archived']];
    }

    #[DataProvider('hiddenStatuses')]
    public function test_matching_does_not_bypass_public_visibility(string $status): void
    {
        $hidden = $this->listing(['status' => $status]);
        $this->get('/properties?non_smoking=1')->assertOk()->assertDontSee($hidden->title);
        $this->get('/properties/'.$hidden->id.'?non_smoking=1')->assertNotFound();
        $this->assertSame(0, $hidden->refresh()->view_count);
    }

    public function test_details_validate_preferences_before_counting_views(): void
    {
        $property = $this->listing();

        $this->get('/properties/'.$property->id.'?pet_friendly[]=bad')->assertRedirectToRoute('properties.index')->assertSessionHasErrors('pet_friendly');
        $this->assertSame(0, $property->refresh()->view_count);
        $this->get('/properties?preference_mode=invalid')->assertSessionHasErrors('preference_mode');
    }

    public function test_preferences_automatically_select_best_match_with_score_descending_and_id_ascending_ties(): void
    {
        $low = $this->listing([], ['pets_allowed' => false]);
        $firstHigh = $this->listing([], ['pets_allowed' => true]);
        $secondHigh = $this->listing([], ['pets_allowed' => true]);

        $response = $this->get('/properties?pet_friendly=1')->assertOk();

        $this->assertSame('best_match', $response->viewData('selectedSort'));
        $this->assertSame([$firstHigh->id, $secondHigh->id, $low->id], $response->viewData('properties')->modelKeys());
        $this->assertSame(100.0, $response->viewData('matches')[$firstHigh->id]['match_percentage']);
        $this->assertSame(0.0, $response->viewData('matches')[$low->id]['match_percentage']);
        $response->assertSee('value="best_match" selected', false);
    }

    public static function explicitSorts(): array
    {
        return [['newest'], ['rent_asc'], ['rent_desc'], ['score_desc']];
    }

    #[DataProvider('explicitSorts')]
    public function test_explicit_alternative_sort_is_respected_with_preferences(string $sort): void
    {
        $matching = $this->listing(['monthly_rent' => 900, 'liveability_score' => 10, 'created_at' => '2026-01-01'], ['pets_allowed' => true]);
        $nonmatching = $this->listing(['monthly_rent' => 500, 'liveability_score' => 90, 'created_at' => '2026-02-01'], ['pets_allowed' => false]);

        $response = $this->get(route('properties.index', ['pet_friendly' => 1, 'sort' => $sort]))->assertOk();

        $expected = $sort === 'rent_desc' ? [$matching->id, $nonmatching->id] : [$nonmatching->id, $matching->id];
        $this->assertSame($expected, $response->viewData('properties')->modelKeys());
        $this->assertSame($sort, $response->viewData('selectedSort'));
    }

    public function test_no_preferences_and_explicit_best_match_fall_back_to_newest_without_scores(): void
    {
        $old = $this->listing(['created_at' => '2026-01-01']);
        $new = $this->listing(['created_at' => '2026-02-01']);
        $this->mock(PropertyMatchPaginator::class)->shouldNotReceive('paginate');

        $default = $this->get('/properties')->assertOk()->assertSee('Select preferences to see your match.');
        $fallback = $this->get('/properties?sort=best_match&non_smoking=0')->assertOk()->assertDontSee('Match Percentage:');

        $this->assertSame([$new->id, $old->id], $default->viewData('properties')->modelKeys());
        $this->assertSame([$new->id, $old->id], $fallback->viewData('properties')->modelKeys());
    }

    public function test_default_sort_field_allows_automatic_matching_after_preferences_are_selected(): void
    {
        $this->listing();
        $this->get('/properties')->assertOk()->assertSee('value="" selected', false);

        $response = $this->get('/properties?sort=&pet_friendly=1')->assertOk();

        $this->assertSame('best_match', $response->viewData('selectedSort'));
    }

    public function test_all_fifty_candidates_are_ranked_before_pagination_without_missing_or_duplicate_ids(): void
    {
        $best = $this->listing(['created_at' => '2020-01-01'], ['pets_allowed' => true]);
        Property::factory()->count(49)->for($best->landlordProfile)->has(PropertyRule::factory()->state(['smoking_allowed' => true, 'pets_allowed' => false, 'preferred_occupation' => 'Professional']), 'rules')
            ->create(['city' => 'Kuala Lumpur', 'monthly_rent' => 1200, 'created_at' => '2026-01-01']);
        $allIds = [];

        for ($page = 1; $page <= 6; $page++) {
            $response = $this->get(route('properties.index', $this->preferences() + ['page' => $page]))->assertOk();
            $paginator = $response->viewData('properties');
            $this->assertSame(50, $paginator->total());
            $this->assertSame(9, $paginator->perPage());
            $allIds = array_merge($allIds, $paginator->modelKeys());
            if ($page === 1) {
                $this->assertSame($best->id, $paginator->first()->id);
                $this->assertSame(100.0, $response->viewData('matches')[$best->id]['match_percentage']);
                $response->assertSee('sort=best_match')->assertSee('pet_friendly=1')->assertSee('city=Shah%20Alam');
            }
            if ($page === 2) {
                $this->assertSame(range($best->id + 9, $best->id + 17), $paginator->modelKeys());
            }
        }

        $this->assertSame(range($best->id, $best->id + 49), $allIds);
        $this->assertCount(50, array_unique($allIds));
    }

    public function test_pages_follow_score_buckets_and_are_repeatable_at_exact_bucket_boundaries(): void
    {
        $owner = LandlordProfile::factory()->create();
        $low = Property::factory()->count(9)->for($owner)->has(PropertyRule::factory()->state(['smoking_allowed' => true, 'pets_allowed' => false]), 'rules')->create();
        $middle = Property::factory()->count(9)->for($owner)->has(PropertyRule::factory()->state(['smoking_allowed' => false, 'pets_allowed' => false]), 'rules')->create();
        $high = Property::factory()->count(9)->for($owner)->has(PropertyRule::factory()->state(['smoking_allowed' => false, 'pets_allowed' => true]), 'rules')->create();
        $expectedPages = [$high->modelKeys(), $middle->modelKeys(), $low->modelKeys()];

        foreach ($expectedPages as $index => $expected) {
            $response = $this->get('/properties?non_smoking=1&pet_friendly=1&page='.($index + 1))->assertOk();
            $this->assertSame($expected, $response->viewData('properties')->modelKeys());
        }
        $repeat = $this->get('/properties?non_smoking=1&pet_friendly=1&page=2')->assertOk();
        $this->assertSame($expectedPages[1], $repeat->viewData('properties')->modelKeys());
        $this->get('/properties?non_smoking=1&pet_friendly=1&page=4')->assertOk()->assertSee('No properties match your search');
    }

    public function test_streaming_crosses_chunks_and_disk_spill_boundary_on_a_deep_page(): void
    {
        $owner = LandlordProfile::factory()->create();
        $properties = Property::factory()->count(401)->for($owner)->create(['city' => 'Shah Alam']);

        $response = $this->get('/properties?city=Shah+Alam&sort=best_match&page=45')->assertOk();

        $this->assertSame(401, $response->viewData('properties')->total());
        $this->assertSame(array_slice($properties->modelKeys(), 396), $response->viewData('properties')->modelKeys());
        $this->assertCount(5, $response->viewData('matches'));
        $response->assertSee('Match Percentage: 100%');
    }

    public function test_ranking_keeps_mandatory_and_strict_filters_and_public_visibility(): void
    {
        $visible = $this->listing(['title' => 'Target room'], ['pets_allowed' => false]);
        $this->listing(['title' => 'Other room'], ['pets_allowed' => true]);
        $this->listing(['title' => 'Target full room', 'reserved_slots' => 1], ['pets_allowed' => true]);
        $this->listing(['title' => 'Target apartment', 'property_type' => 'apartment'], ['pets_allowed' => true]);
        $this->listing(['title' => 'Target suspended', 'status' => 'suspended'], ['pets_allowed' => true]);
        $this->listing(['title' => 'Target removed', 'status' => 'removed'], ['pets_allowed' => true]);

        $response = $this->get('/properties?q=Target&available_only=1&property_type=room&pet_friendly=1')->assertOk();

        $this->assertSame([$visible->id], $response->viewData('properties')->modelKeys());
        $this->assertSame(0.0, $response->viewData('matches')[$visible->id]['match_percentage']);
        $strict = $this->get('/properties?q=Target&available_only=1&property_type=room&pet_friendly=1&preference_mode=strict')->assertOk();
        $this->assertSame(0, $strict->viewData('properties')->total());
    }
}
