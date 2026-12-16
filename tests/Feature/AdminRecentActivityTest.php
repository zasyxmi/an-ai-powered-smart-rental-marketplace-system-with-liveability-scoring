<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\User;
use App\Services\AdminRecentActivityService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminRecentActivityTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_feed_is_bounded_chronological_and_deterministic(): void
    {
        $this->freezeTime();
        User::factory()->admin()->create();
        $tenants = User::factory()->tenant()->count(10)->create(['created_at' => now()->subDay()]);
        $landlord = User::factory()->landlord()->create();
        $events = app(AdminRecentActivityService::class)->latest(CarbonImmutable::now());

        $this->assertSame('registration:'.$landlord->id, $events->first()['id']);
        $expected = $tenants->reverse()->take(7)->map(fn (User $tenant): string => 'registration:'.$tenant->id)->values()->all();
        $this->assertSame($expected, $events->skip(1)->pluck('id')->values()->all());
        $this->assertCount(8, $events->unique('id'));
        $this->assertSame('New tenant registered', $events->last()['label']);
    }

    public function test_feed_uses_creation_date_across_filters_and_only_admin_sees_it(): void
    {
        Http::fake([]);
        $this->freezeTime();
        $property = Property::factory()->create(['created_at' => now()->subYears(2), 'title' => '<script>private title</script>']);
        $this->get(route('admin.dashboard'))->assertRedirect(route('admin.login'));
        $this->actingAs(User::factory()->tenant()->create())->get(route('admin.dashboard'))->assertForbidden();

        $this->actingAs(User::factory()->admin()->create());
        foreach (['7d', 'all'] as $range) {
            $response = $this->get(route('admin.dashboard', ['range' => $range]))->assertOk()
                ->assertSee('New property created')->assertDontSee('private title');
            $event = $response->viewData('overview')['recent']->firstWhere('id', 'property:'.$property->id);
            $this->assertTrue($event['at']->equalTo($property->created_at));
        }
        Http::assertNothingSent();
    }
}
