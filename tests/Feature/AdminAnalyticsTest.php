<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\AnalyticsController;
use App\Models\AdminActionAudit;
use App\Models\LiveabilityScore;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\AdminAnalyticsService;
use App\Services\LiveabilityScoreService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminAnalyticsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_admin_guard_precedes_report_retrieval_and_allowlists_exports(): void
    {
        $this->get(route('admin.analytics.index'))->assertRedirect(route('admin.login'));
        $this->post(route('admin.reports.export', ['users', 'pdf']))->assertRedirect(route('admin.login'));
        foreach (['tenant', 'landlord'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->get(route('admin.reports.index'))->assertForbidden();
            $this->post(route('admin.reports.export', ['users', 'csv']))->assertForbidden();
        }
        $this->actingAs(User::factory()->admin()->create());
        $this->post('/admin/reports/unknown/pdf')->assertNotFound();
        $this->post('/admin/reports/users/xml')->assertNotFound();
        $this->get(route('admin.reports.export', ['users', 'pdf']))->assertMethodNotAllowed();
        $this->getJson(route('admin.analytics.index', ['period' => 'custom', 'from' => '2026-12-15', 'to' => '2026-12-01']))->assertUnprocessable();
        $this->assertDatabaseCount('admin_action_audits', 0);
    }

    public function test_growth_filters_use_malaysia_day_boundaries_and_current_snapshot(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-16 14:00', 'Asia/Kuala_Lumpur'));
        $admin = User::factory()->admin()->create(['created_at' => '2026-12-15 01:00:00']);
        User::factory()->tenant()->create(['created_at' => '2026-12-14 16:00:00']);
        User::factory()->landlord()->unverified()->create(['created_at' => '2026-12-15 15:59:59', 'account_status' => 'suspended']);
        User::factory()->tenant()->create(['created_at' => '2026-12-15 16:00:00']);
        $this->actingAs($admin)->get(route('admin.analytics.section', ['type' => 'users', 'period' => 'custom', 'from' => '2026-12-15', 'to' => '2026-12-15']))
            ->assertOk()->assertViewHas('sections', function (array $sections): bool {
                $users = $sections['users'];

                return $users['Selected period']['New registrations'] === 2 && $users['Current snapshot']['Marketplace users'] === 3
                    && $users['Current snapshot']['Suspended accounts'] === 1 && $users['Comparison']['Change (%)'] === 'New activity';
            });
    }

    public function test_pricing_visibility_scores_and_cohort_are_based_on_distinct_records(): void
    {
        $property = Property::factory()->create(['monthly_rent' => '1200.00', 'pricing_type' => 'fixed', 'liveability_score' => '79.40']);
        LiveabilityScore::factory()->create(['property_id' => $property->id, 'calculation_version' => LiveabilityScoreService::VERSION]);
        Property::factory()->create(['monthly_rent' => '300.00', 'pricing_type' => 'per_pax', 'liveability_score' => '99.00', 'moderation_hidden_at' => now()]);
        $tenant = User::factory()->tenant()->create();
        $profile = $tenant->tenantProfile()->create([]);
        foreach (['approved', 'pending'] as $status) {
            $application = new RentalApplication;
            $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $profile->id, 'requested_slots' => 1, 'duration_months' => 2,
                'move_in_date' => today(), 'status' => $status, 'submitted_at' => now()->subDay(), 'reviewed_at' => $status === 'approved' ? now() : null])->save();
            if ($status === 'approved') {
                (new Rental)->forceFill(['rental_application_id' => $application->id, 'property_id' => $property->id, 'customer_id' => $tenant->id,
                    'status' => 'active', 'monthly_rent' => '1200.00', 'currency' => 'MYR', 'occupied_slots' => 1, 'agreement_created_at' => now(),
                    'customer_accepted_at' => now(), 'activated_at' => now()])->save();
            }
        }
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.analytics.section', 'properties'))->assertOk()
            ->assertViewHas('sections', fn ($sections) => $sections['properties']['Current Liveability Scores']['Comparable scores'] === 1
                && $sections['properties']['Current snapshot']['Discoverable listings'] === 1
                && $sections['properties']['Current rental price range']['Per person MYR/month average'] === 300.0);
        $this->get(route('admin.analytics.section', 'rentals'))->assertOk()
            ->assertViewHas('sections', fn ($sections) => $sections['applications']['Cohort conversion']['Activated share (%)'] === 50.0
                && $sections['applications']['Selected period']['Average decision time (hours)'] === 24.0
                && $sections['tenancies']['Current snapshot']['Confirmed active'] === 1);
    }

    public function test_csv_and_pdf_reports_use_same_aggregate_and_audit_only_generation(): void
    {
        Http::fake([]);
        $admin = User::factory()->admin()->create();
        User::factory()->tenant()->create(['name' => '+CMD()']);
        Property::factory()->create(['state' => '=1+1', 'title' => 'Private title']);
        $this->actingAs($admin)->get(route('admin.reports.index', ['period' => '7d']))->assertOk()->assertSee('Financial Summary Report');
        $csv = $this->post(route('admin.reports.export', ['users', 'csv']), ['period' => '7d'])->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('"New registrations",2', $csv->streamedContent());
        $this->assertStringNotContainsString('+CMD()', $csv->streamedContent());
        $pdf = $this->post(route('admin.reports.export', ['financial', 'pdf']), ['period' => '7d'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertDatabaseCount('admin_action_audits', 2);
        $this->assertDatabaseHas('admin_action_audits', ['actor_id' => $admin->id, 'action' => 'report.generated', 'outcome' => 'succeeded']);
        $this->assertSame('pdf', AdminActionAudit::query()->latest('id')->firstOrFail()->after_values['format']);
        foreach (['=1+1', '+CMD()', '-1', '@SUM(A1)', "\ttext", '  =SUM(A1)'] as $value) {
            $this->assertSame("'".$value, AnalyticsController::csvCell($value));
        }
        $this->assertSame(-4, AnalyticsController::csvCell(-4));
        Http::assertNothingSent();
    }

    public function test_every_report_uses_loaded_aggregate_sections(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        foreach (AdminAnalyticsService::REPORTS as $type => $name) {
            $response = $this->post(route('admin.reports.export', [$type, 'csv']))->assertOk();
            $this->assertStringContainsString($name, $response->streamedContent());
            // Respect the production export limit while exercising all formats and categories.
            $this->travel(61)->seconds();
        }
    }
}
