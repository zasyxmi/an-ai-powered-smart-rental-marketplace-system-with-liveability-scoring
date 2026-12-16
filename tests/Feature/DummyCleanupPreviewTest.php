<?php

namespace Tests\Feature;

use App\Console\Commands\CleanupDummyData;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\RentalPaymentSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DummyCleanupPreviewTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const MARKER = '[DEV SAMPLE1] Furnished rental room with shared kitchen, Wi-Fi and laundry access. All listing details, coordinates, nearby facilities and liveability scores are illustrative mock development data, not verified through Google Maps.';

    public function test_preview_never_writes_and_preserves_ambiguous_properties_and_all_users(): void
    {
        Mail::fake();
        Http::fake([]);
        $dummy = Property::factory()->create(['description' => self::MARKER]);
        $real = Property::factory()->create(['description' => 'An independently supplied listing.']);
        $ambiguous = Property::factory()->create(['description' => '[DEV maybe] edited real data']);
        $usersBefore = DB::table('users')->count();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $report = app(CleanupDummyData::class)->preview();
        $this->assertSame([$dummy->id], $report['confirmed_marked_ids']['properties']);
        $this->assertContains($real->id, $report['manual_review_preserve_ids']['properties']);
        $this->assertContains($ambiguous->id, $report['manual_review_preserve_ids']['properties']);
        $this->assertSame($usersBefore, $report['protected_counts']['users']);
        foreach ($queries as $sql) {
            $this->assertDoesNotMatchRegularExpression('/\A\s*(insert|update|delete|truncate|alter|drop|create|replace)\b/i', $sql);
        }
        $this->assertDatabaseCount('properties', 3);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_command_refuses_non_local_and_has_no_execution_option(): void
    {
        $this->artisan('smart-rental:cleanup-dummy-data', ['--dry-run' => true])->expectsOutputToContain('restricted to local')->assertFailed();
        $command = app(CleanupDummyData::class);
        $this->assertFalse($command->getDefinition()->hasOption('execute'));
        Http::assertNothingSent();
    }

    public function test_default_local_invocation_is_preview_only(): void
    {
        Property::factory()->create(['description' => self::MARKER]);
        app()->detectEnvironment(fn () => 'local');
        $this->artisan('smart-rental:cleanup-dummy-data')->expectsOutputToContain('PREVIEW ONLY')->assertSuccessful();
        $this->assertDatabaseCount('properties', 1);
        Http::assertNothingSent();
    }

    public function test_shared_and_placeholder_images_are_not_deletion_candidates(): void
    {
        $dummy = Property::factory()->create(['description' => self::MARKER]);
        $retained = Property::factory()->create();
        $path = 'properties/'.$dummy->id.'/'.str_repeat('a', 40).'.jpg';
        DB::table('property_images')->insert([
            ['property_id' => $dummy->id, 'image_path' => $path],
            ['property_id' => $retained->id, 'image_path' => $path],
            ['property_id' => $dummy->id, 'image_path' => 'images/development/room.svg'],
        ]);
        $report = app(CleanupDummyData::class)->preview();
        $this->assertCount(1, $report['files_preview_only']);
        $this->assertTrue($report['files_preview_only'][0]['shared_with_retained_property']);
        $this->assertFalse($report['files_preview_only'][0]['delete']);
        $order = $report['conditional_child_to_parent_order'];
        $this->assertLessThan(array_search('properties', $order), array_search('property_images', $order));
        Http::assertNothingSent();
    }

    #[DataProvider('protectedStatuses')]
    public function test_financial_attempts_and_related_notifications_are_review_only(string $status): void
    {
        $dummy = Property::factory()->create(['description' => self::MARKER]);
        $tenant = User::factory()->create();
        $profile = $tenant->tenantProfile()->create([]);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $dummy->id, 'tenant_profile_id' => $profile->id, 'status' => 'approved', 'move_in_date' => today(), 'duration_months' => 12, 'requested_slots' => 1])->save();
        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'property_id' => $dummy->id, 'customer_id' => $tenant->id, 'status' => 'active', 'monthly_rent' => '230.00', 'currency' => 'MYR'])->save();
        $bill = RentalPaymentSchedule::factory()->create(['rental_id' => $rental->id]);
        $attempt = PaymentTransaction::factory()->create(['rental_bill_id' => $bill->id, 'status' => $status]);
        $tenant->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'synthetic', 'data' => ['property_id' => $dummy->id]]);
        $tenant->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'synthetic', 'data' => ['message' => 'Unrelated user notification']]);
        $report = app(CleanupDummyData::class)->preview();
        $this->assertContains($attempt->id, $report['financial_review_ids']['payment_transactions']);
        $this->assertCount(1, $report['manual_review_preserve_ids']['notifications']);
        $this->assertSame([], $report['confirmed_marked_ids']['payment_transactions']);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('payment_transactions', 1);
        Http::assertNothingSent();
    }

    public static function protectedStatuses(): array
    {
        return [['pending'], ['verification_required'], ['successful']];
    }

    public function test_empty_landlord_and_tenant_dashboards_remain_usable(): void
    {
        $landlord = User::factory()->landlord()->create();
        $tenant = User::factory()->create();
        $this->actingAs($landlord)->get(route('landlord.dashboard'))->assertOk()->assertViewHas('propertyCount', 0)->assertViewHas('activeTenancies', 0)->assertSee('Add Property');
        $this->actingAs($tenant)->get(route('tenant.dashboard'))->assertOk()->assertSee('No Outstanding Bill')->assertSee('Browse Properties');
        Http::assertNothingSent();
    }

    public function test_mock_facilities_are_not_presented_as_real_public_results(): void
    {
        $property = Property::factory()->create();
        $property->setRelation('nearbyFacilities', collect([(object) ['source' => 'development_mock', 'external_place_id' => 'mock:example', 'name' => 'FABRICATED PLACE']]));
        $template = file_get_contents(resource_path('views/properties/show.blade.php'));
        $start = strpos($template, '<section class="property-panel mb-4"><h2 class="h5 mb-3">Nearby facilities');
        $end = strpos($template, "@include('properties._nearby-explorer')", $start);
        $html = Blade::render(substr($template, $start, $end - $start), ['property' => $property]);
        $this->assertStringNotContainsString('FABRICATED PLACE', $html);
        $this->assertStringContainsString('Nearby facilities information is not available yet.', $html);
        Http::assertNothingSent();
    }
}
