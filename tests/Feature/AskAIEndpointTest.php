<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertyRule;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AskAIEndpointTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            throw new \RuntimeException('Isolated database required.');
        }
        Mail::fake();
        Http::preventStrayRequests();
        config(['llm.api_key' => 'fake-key', 'google-maps-grounding.api_key' => 'fake-google', 'ask-ai.application_per_minute' => 100, 'ask-ai.guest_per_minute' => 10]);
    }

    private function property(): Property
    {
        return Property::factory()->create(['monthly_rent' => '180.00', 'pricing_type' => 'per_pax', 'total_slots' => 1]);
    }

    private function fake(string $text): void
    {
        Http::fake(['https://api.deepseek.com/chat/completions' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']]])]);
    }

    public function test_guest_and_tenant_generate_from_marketplace_only_and_preserve_data(): void
    {
        $p = $this->property();
        $before = $p->fresh()->getAttributes();
        $this->fake('MYR 360.00 for two occupants, but only one slot is available.');
        foreach ([null, User::factory()->create()] as $actor) {
            if ($actor) {
                $this->actingAs($actor);
            }
            $this->postJson(route('properties.ask-ai', $p), ['question' => 'rent two pax'])->assertOk()->assertJsonPath('success', true)->assertJsonPath('marketplace_answer', 'MYR 360.00 for two occupants, but only one slot is available.');
        }
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r['messages'][0]['role'] === 'system' && ! str_contains(json_encode($r->data()), 'latitude'));
        $this->assertSame($before, $p->fresh()->getAttributes());
        $this->assertDatabaseCount('rental_applications', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_google_only_preserves_summary_and_does_not_call_deepseek(): void
    {
        $p = $this->property();
        Http::fake(['https://mapstools.googleapis.com/v1:searchText' => Http::response(['summary' => 'Synthetic clinic [0]', 'places' => [['id' => 'fake', 'googleMapsLinks' => ['placeUrl' => 'https://maps.google.com/?cid=fake'], 'attribution' => ['title' => 'Google Maps', 'url' => 'https://maps.google.com/']]]])]);
        $this->postJson(route('properties.ask-ai', $p), ['question' => 'clinics nearby'])->assertOk()->assertJsonPath('google_grounding.0.summary', 'Synthetic clinic [0]')->assertJsonPath('marketplace_answer', null);
        Http::assertSentCount(1);
    }

    public function test_validation_authorization_and_unsupported_questions_have_no_requests(): void
    {
        $p = $this->property();
        $url = route('properties.ask-ai', $p);
        $this->postJson($url, ['question' => ''])->assertUnprocessable();
        $this->postJson($url, ['question' => str_repeat('x', 1001)])->assertUnprocessable();
        $this->postJson($url, ['question' => 'weather today'])->assertOk()->assertJsonPath('strategy', 'out_of_scope');
        $p->forceFill(['status' => 'full'])->save();
        $this->postJson($url, ['question' => 'rent'])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_critical_contradiction_is_not_shown_and_provider_failure_is_safe(): void
    {
        $p = $this->property();
        $this->fake('MYR 999.00. Two occupants can apply.');
        $this->postJson(route('properties.ask-ai', $p), ['question' => 'rent two pax'])->assertOk()->assertJsonPath('marketplace_answer', null)->assertDontSee('999.00');
    }

    public function test_rate_limit_is_enforced_before_external_calls(): void
    {
        $p = $this->property();
        config(['ask-ai.guest_per_minute' => 1]);
        $this->postJson(route('properties.ask-ai', $p), ['question' => 'weather'])->assertOk();
        $this->postJson(route('properties.ask-ai', $p), ['question' => 'rent'])->assertTooManyRequests();
        Http::assertNothingSent();
    }

    public function test_interface_is_shared_safe_and_has_no_automatic_requests(): void
    {
        $p = $this->property();
        $html = view('properties._ask-ai', ['property' => $p])->render();
        $this->assertStringContainsString('data-ask-ai', $html);
        $this->assertStringContainsString('New Chat', $html);
        $this->assertStringNotContainsString('fake-key', $html);
        Http::assertNothingSent();
    }

    public function test_mixed_response_keeps_google_out_of_deepseek_and_preserves_either_successful_portion(): void
    {
        $p = $this->property();
        $google = ['summary' => 'Synthetic MRT [0]', 'places' => [['googleMapsLinks' => ['placeUrl' => 'https://maps.google.com/?cid=synthetic'], 'attribution' => ['title' => 'Google Maps', 'url' => 'https://maps.google.com/']]]];
        Http::fake(['https://mapstools.googleapis.com/v1:searchText' => Http::response($google), 'https://api.deepseek.com/chat/completions' => Http::response([], 402)]);
        $this->postJson(route('properties.ask-ai', $p), ['question' => 'rent two pax and MRT nearby'])->assertOk()->assertJsonPath('google_grounding.0.summary', 'Synthetic MRT [0]')->assertJsonPath('marketplace_answer', null)->assertDontSee('insufficient_balance');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'deepseek') && ! str_contains(json_encode($r->data()), 'Synthetic MRT'));
        Http::assertSentCount(2);
    }

    public function test_failed_google_preserves_successful_marketplace_answer(): void
    {
        $p = $this->property();
        Http::fake(['https://mapstools.googleapis.com/v1:searchText' => Http::response([], 403), 'https://api.deepseek.com/chat/completions' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'MYR 360.00, but only one slot is available.']]]])]);
        $this->postJson(route('properties.ask-ai', $p), ['question' => 'rent two pax and clinics nearby'])->assertOk()->assertJsonPath('marketplace_answer', 'MYR 360.00, but only one slot is available.')->assertJsonCount(0, 'google_grounding');
        Http::assertSentCount(2);
    }

    public function test_incomplete_google_sources_are_not_displayed(): void
    {
        $p = $this->property();
        Http::fake(['https://mapstools.googleapis.com/v1:searchText' => Http::response(['summary' => 'DO NOT DISPLAY UNSOURCED'])]);
        $this->postJson(route('properties.ask-ai', $p), ['question' => 'clinics nearby'])->assertOk()->assertJsonCount(0, 'google_grounding')->assertDontSee('DO NOT DISPLAY UNSOURCED');
        Http::assertSentCount(1);
    }

    public function test_other_roles_and_disabled_configuration_are_rejected(): void
    {
        $p = $this->property();
        $this->actingAs($p->landlordProfile->user)->postJson(route('properties.ask-ai', $p), ['question' => 'rent'])->assertForbidden();
        config(['ask-ai.enabled' => false]);
        $this->postJson(route('properties.ask-ai', $p), ['question' => 'rent'])->assertServiceUnavailable();
        Http::assertNothingSent();
    }

    public function test_backend_lock_blocks_concurrent_questions_without_an_external_request(): void
    {
        $p = $this->property();
        $lock = Cache::lock('ask-ai:guest:'.hash('sha256', '127.0.0.1'), 200);
        $this->assertTrue($lock->get());
        try {
            $this->postJson(route('properties.ask-ai', $p), ['question' => 'rent'])->assertStatus(409);
            Http::assertNothingSent();
        } finally {
            $lock->release();
        }
    }

    public function test_fixed_pricing_and_minimum_stay_use_authoritative_values(): void
    {
        $p = $this->property();
        $p->update(['pricing_type' => 'fixed', 'total_slots' => 4]);
        $rules = new PropertyRule;
        $rules->forceFill(['property_id' => $p->id, 'minimum_rental_months' => 6])->save();
        $this->fake('MYR 180.00 monthly and MYR 720.00 for four months, but the minimum stay is six months.');
        $this->postJson(route('properties.ask-ai', $p), ['question' => 'rent two pax for four months'])->assertOk()->assertJsonPath('success', true);
        Http::assertSent(function ($request): bool {
            $data = json_decode($request['messages'][1]['content'], true)['context']['data'];

            return $data['rental_estimate']['monthly_rent'] === '180.00'
                && $data['rental_estimate']['total_contractual_rent'] === '720.00'
                && $data['rental_estimate']['duration_eligible'] === false;
        });
    }

    public function test_unknown_rules_cannot_be_reported_as_permission_and_known_rules_can_be_answered(): void
    {
        $p = $this->property();
        Http::fake(['https://api.deepseek.com/chat/completions' => Http::sequence()
            ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Pets are allowed.'], 'finish_reason' => 'stop']]])
            ->push(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Pets are not allowed.'], 'finish_reason' => 'stop']]])]);
        $this->postJson(route('properties.ask-ai', $p), ['question' => 'Pets allowed?'])->assertOk()->assertJsonPath('marketplace_answer', null);
        $rules = new PropertyRule;
        $rules->forceFill(['property_id' => $p->id, 'pets_allowed' => false])->save();
        $this->postJson(route('properties.ask-ai', $p), ['question' => 'Pets allowed?'])->assertOk()->assertJsonPath('marketplace_answer', 'Pets are not allowed.');
    }

    public function test_truncated_provider_output_is_not_displayed(): void
    {
        $p = $this->property();
        Http::fake(['https://api.deepseek.com/chat/completions' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'UNFINISHED ANSWER'], 'finish_reason' => 'length']]])]);
        $this->postJson(route('properties.ask-ai', $p), ['question' => 'rent'])->assertOk()->assertJsonPath('marketplace_answer', null)->assertDontSee('UNFINISHED ANSWER')->assertDontSee('fake-key');
        Http::assertSentCount(1);
    }
}
