<?php

namespace Tests\Feature;

use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminLayoutTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_dashboard_prioritizes_four_primary_metrics_and_keeps_existing_filter_and_sections(): void
    {
        Http::fake([]);
        $response = $this->actingAs(User::factory()->admin()->create())->get(route('admin.dashboard', ['range' => 'year']))->assertOk();
        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new DOMXPath($document);
        $labels = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " dashboard-kpi ")]//h2');
        $this->assertSame(['Total Users', 'Total Properties', 'Active Tenancies', 'Pending Applications'], array_map(fn ($node) => $node->textContent, iterator_to_array($labels)));
        $this->assertCount(1, $xpath->query('//h1'));
        $this->assertCount(1, $xpath->query('//select[@name="range"]/option[@value="year" and @selected]'));
        $html = $response->getContent();
        $previous = 0;
        foreach (['marketplace-activity', 'financial-overview', 'property-occupancy', 'recent-activities'] as $id) {
            $position = strpos($html, 'id="'.$id.'"');
            $this->assertNotFalse($position);
            $this->assertGreaterThan($previous, $position);
            $previous = $position;
        }
        $response->assertSee('Demo transactions')->assertSee('Reservations shown separately')->assertSee('No recent activities.');
        Http::assertNothingSent();
    }

    public function test_admin_shell_is_shared_accessible_and_links_only_to_working_routes(): void
    {
        Http::fake([]);
        $admin = User::factory()->admin()->create(['name' => '<script>untrusted</script>']);
        $response = $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
            ->assertSee('data-admin-collapse', false)->assertSee('admin-workspace.js')->assertSee('Admin Portal')
            ->assertDontSee('<script>untrusted</script>', false)->assertSee('&lt;script&gt;untrusted&lt;/script&gt;', false)
            ->assertSee('User Management')->assertDontSee('Coming soon')->assertDontSee(route('tenant.profile.edit'), false);
        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new DOMXPath($document);
        $this->assertCount(1, $xpath->query('//*[@id="admin-sidebar"]'));
        $this->assertCount(1, $xpath->query('//*[@id="admin-main"]'));
        $this->assertCount(1, $xpath->query('//h1'));
        $this->assertCount(1, $xpath->query('//nav[@aria-label="Admin navigation"]//a[@aria-current="page"]'));
        foreach ($xpath->query('//form[contains(@action,"/logout")]') as $form) {
            $this->assertSame('POST', $form->getAttribute('method'));
            $this->assertCount(1, $xpath->query('.//input[@name="_token"]', $form));
        }
        Http::assertNothingSent();
    }

    public function test_marketplace_layouts_do_not_load_admin_controls(): void
    {
        $this->get(route('home'))->assertOk()->assertDontSee('admin-workspace.js')->assertDontSee('data-admin-collapse', false);
        foreach (['tenant', 'landlord'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->get(route($role.'.profile.edit'))->assertOk()->assertDontSee('admin-workspace.css')->assertDontSee('data-admin-collapse', false);
        }
    }
}
