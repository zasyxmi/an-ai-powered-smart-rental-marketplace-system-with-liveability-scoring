<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminUserListingTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_search_is_scoped_and_combines_literal_matching_with_filters(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Private Operator', 'email' => 'operator@example.test']);
        $this->actingAs($admin);
        User::factory()->create(['role' => 'service', 'name' => 'Orchid 50%_!']);
        User::factory()->tenant()->create(['name' => 'Orchid 50%_!', 'email' => 'petal@example.test', 'phone' => '+60123456789']);
        User::factory()->tenant()->unverified()->create(['name' => 'Orchid 50xx!']);
        User::factory()->landlord()->unverified()->create(['name' => 'Orchid Landlord']);

        foreach (['  50%_!  ', 'petal@', '123456'] as $term) {
            $response = $this->get(route('admin.users.index', ['q' => $term, 'role' => 'tenant', 'verification' => 'verified']))->assertOk();
            $this->assertSame(1, $response->viewData('results')->total());
            $this->assertSame('petal@example.test', $response->viewData('results')->items()[0]['email']);
            $counts = $response->viewData('counts');
            $this->assertEquals([3, 2, 1, 1], [$counts->total, $counts->tenants, $counts->landlords, $counts->verified]);
        }

        $response = $this->get(route('admin.users.index', ['q' => 'Orchid', 'role' => 'landlord', 'verification' => 'unverified']))->assertOk();
        $this->assertSame(['Orchid Landlord'], $response->viewData('results')->getCollection()->pluck('name')->all());

        foreach ([$admin->name, $admin->email, 'q%_!'] as $term) {
            $this->get(route('admin.users.index', ['q' => $term]))->assertOk()->assertSee('No users found.');
        }
    }

    public function test_validated_sorting_pagination_and_filter_retention(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $first = User::factory()->tenant()->create(['name' => 'Alpha', 'created_at' => '2026-01-01']);
        $second = User::factory()->tenant()->create(['name' => 'Zulu', 'created_at' => '2026-01-01']);
        $this->freezeTime();
        User::factory()->tenant()->count(25)->create(['name' => 'Middle']);

        $base = route('admin.users.index');
        $default = $this->get($base)->assertOk()->viewData('results');
        $this->assertSame(10, $default->count());
        $this->assertSame(27, $default->total());
        $this->assertSame('Middle', $default->items()[0]['name']);

        foreach (['oldest' => $first, 'name_asc' => $first, 'name_desc' => $second] as $sort => $expected) {
            $response = $this->get(route('admin.users.index', ['sort' => $sort, 'per_page' => 25]))->assertOk();
            $this->assertSame($expected->email, $response->viewData('results')->items()[0]['email']);
            $this->assertSame(25, $response->viewData('results')->count());
        }

        $response = $this->get(route('admin.users.index', ['q' => 'Middle', 'role' => 'tenant', 'verification' => 'verified', 'page' => 2]))->assertOk();
        $results = $response->viewData('results');
        $this->assertSame(25, $results->total());
        $this->assertSame(11, $results->firstItem());
        $this->assertSame(20, $results->lastItem());
        parse_str(parse_url($results->nextPageUrl(), PHP_URL_QUERY), $query);
        $this->assertSame(['q' => 'Middle', 'role' => 'tenant', 'verification' => 'verified', 'sort' => 'newest', 'per_page' => '10', 'page' => '3'], $query);
        $this->assertSame(27, $this->get(route('admin.users.index', ['per_page' => 50]))->assertOk()->viewData('results')->count());
        $this->assertSame(3, $this->get(route('admin.users.index', ['page' => 99]))->assertOk()->viewData('results')->currentPage());

        foreach (['role' => 'admin', 'verification' => 'active', 'sort' => 'password', 'per_page' => 100, 'page' => -1, 'q' => ['array']] as $key => $value) {
            $this->getJson(route('admin.users.index', [$key => $value]))->assertUnprocessable()->assertJsonValidationErrors($key);
        }
    }

    public function test_avatar_uses_private_storage_and_filters_protected_targets(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();
        $tenant = User::factory()->tenant()->create(['name' => '<script>synthetic-name</script>']);
        $path = 'profile-photos/'.$tenant->id.'/4b217a28-bebd-40bb-9c33-01835aa18665.png';
        $tenant->forceFill(['profile_photo_path' => $path])->save();
        Storage::disk('local')->put($path, 'synthetic image bytes');
        $avatar = route('admin.users.avatar', $tenant);

        $this->get($avatar)->assertRedirectToRoute('admin.login');
        $this->actingAs($tenant)->get($avatar)->assertForbidden();
        $this->actingAs($admin)->get(route('admin.users.index'))->assertOk()
            ->assertSee('<script>synthetic-name</script>')->assertDontSee('<script>synthetic-name</script>', false)
            ->assertSee($avatar, false)->assertDontSee($path, false)->assertDontSee($tenant->password);
        $this->get($avatar)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff')->assertStreamedContent('synthetic image bytes');
        $this->get(route('admin.users.avatar', $admin))->assertNotFound();
        Storage::disk('local')->delete($path);
        $this->get($avatar)->assertNotFound();

        $tenant->forceFill(['profile_photo_path' => 'profile-photos/other-user.png'])->save();
        $response = $this->get(route('admin.users.index'))->assertOk()->assertDontSee($avatar, false);
        $this->assertNull($response->viewData('results')->items()[0]['photo_url']);
        $this->get($avatar)->assertNotFound();
    }

    public function test_empty_marketplace_has_distinct_message(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.users.index'))
            ->assertOk()->assertSee('No marketplace accounts yet.');
    }
}
