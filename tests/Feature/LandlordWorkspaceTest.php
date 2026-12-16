<?php

namespace Tests\Feature;

use App\Models\LandlordProfile;
use App\Models\Property;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LandlordWorkspaceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_workspace_shell_and_forms_are_shared_without_external_requests(): void
    {
        Mail::fake();
        Http::fake([]);
        $owner = LandlordProfile::factory()->create()->user;
        $this->actingAs($owner);
        foreach (['landlord.dashboard', 'landlord.properties.index', 'landlord.properties.create', 'landlord.applications.index', 'landlord.tenancies.index'] as $name) {
            $this->get(route($name))->assertOk()->assertSee('landlord-shell')->assertSee('landlord-sidebar')->assertSee('aria-controls="landlord-sidebar"', false)->assertSee('My Account')->assertSee('aria-current="page"', false);
        }
        $this->get(route('landlord.properties.create'))->assertOk()->assertSee('Basic Information')->assertSee('Location and Address')->assertSee('Rental Pricing')->assertSee('Capacity and Availability')->assertSee('name="title"', false)->assertSee('multipart/form-data');
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_property_details_and_edit_remain_owned_and_keep_existing_forms(): void
    {
        Mail::fake();
        Http::fake([]);
        $owner = LandlordProfile::factory()->create()->user;
        $property = Property::factory()->for($owner->landlordProfile)->create();
        $other = Property::factory()->create();
        $this->actingAs($owner)->get(route('landlord.properties.edit', $property))->assertOk()->assertSee('landlord-shell')->assertSee('Save Changes')->assertSee('name="_method" value="PUT"', false);
        $this->get(route('landlord.properties.show', $property))->assertOk()->assertSee('landlord-shell')->assertSee('Listing visibility');
        $this->get(route('landlord.properties.edit', $other))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_dashboard_emits_offline_visual_fixture_and_distinguishes_collections(): void
    {
        Mail::fake();
        Http::fake([]);
        $owner = LandlordProfile::factory()->create()->user;
        $owner->name = 'Demo Landlord';
        $response = $this->actingAs($owner)->get(route('landlord.dashboard'))->assertOk()->assertSee('Verified rent collected')->assertSee('Expected Monthly Rent')->assertSee('Future bills are not overdue');
        $html = $response->getContent();
        $html = preg_replace('~<script\b[^>]*>.*?</script>~s', '', $html);
        $html = preg_replace('~<link\b[^>]*>~', '', $html);
        $html = str_replace('</head>', '<style>'.file_get_contents(public_path('vendor/bootstrap/bootstrap.min.css')).file_get_contents(public_path('css/smart-rental.css')).'</style></head>', $html);
        $html = str_replace('<head>', '<head><meta http-equiv="Content-Security-Policy" content="default-src &#39;none&#39;; style-src &#39;unsafe-inline&#39;; img-src data:;">', $html);
        if (! is_dir(storage_path('framework/testing'))) {
            mkdir(storage_path('framework/testing'), 0777, true);
        }
        file_put_contents(storage_path('framework/testing/landlord-dashboard.html'), $html);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_reorganized_property_form_keeps_existing_create_and_update_workflow(): void
    {
        if (! Schema::hasColumn('property_rules', 'visitors_allowed')) {
            $this->markTestSkipped('Existing SQLite schema lacks property_rules.visitors_allowed; no schema changes are authorized for this UI task.');
        }
        Mail::fake();
        Http::fake([]);
        Storage::fake('public');
        $owner = LandlordProfile::factory()->create()->user;
        $payload = ['title' => 'Workspace listing', 'description' => 'An independently supplied rental listing.', 'property_type' => 'room', 'address' => '12 Jalan Selesa', 'city' => 'Shah Alam', 'state' => 'Selangor', 'postcode' => '40000', 'monthly_rent' => '480.00', 'platform_fee' => '0.00', 'pricing_type' => 'fixed', 'total_slots' => 4,
            'rules' => ['smoking_allowed' => 0, 'pets_allowed' => 0, 'visitors_allowed' => 1, 'cooking_allowed' => 1, 'minimum_stay_months' => 6]];
        $this->actingAs($owner)->post(route('landlord.properties.store'), $payload)->assertSessionHasNoErrors()->assertRedirect();
        $property = Property::where('title', 'Workspace listing')->sole();
        $this->assertSame($owner->landlordProfile->id, $property->landlord_profile_id);
        $this->put(route('landlord.properties.update', $property), array_replace($payload, ['title' => 'Updated workspace listing']))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('Updated workspace listing', $property->fresh()->title);
        $this->assertSame('480.00', $property->fresh()->monthly_rent);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }

    public function test_form_validation_keeps_submitted_values_and_field_feedback(): void
    {
        Mail::fake();
        Http::fake([]);
        $owner = LandlordProfile::factory()->create()->user;
        $this->actingAs($owner)->from(route('landlord.properties.create'))->post(route('landlord.properties.store'), ['description' => 'Retained property description'])->assertSessionHasErrors('title');
        $this->withSession(['errors' => session('errors')])->get(route('landlord.properties.create'))->assertOk()->assertSee('Retained property description')->assertSee('data-validation-errors', false);
        Http::assertNothingSent();
        Mail::assertNothingOutgoing();
    }
}
