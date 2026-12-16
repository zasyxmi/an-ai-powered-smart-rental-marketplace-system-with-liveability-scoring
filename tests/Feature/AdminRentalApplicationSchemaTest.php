<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminRentalApplicationSchemaTest extends TestCase
{
    public function test_application_monitoring_keeps_landlord_history_on_schemas_with_and_without_application_owner(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $property = Property::factory()->create();
        $current = $property->landlordProfile->user;
        $original = User::factory()->landlord()->create(['name' => 'Contract Landlord']);
        $profile = $original->landlordProfile()->create([]);
        $tenant = User::factory()->tenant()->create();
        $tenantProfile = $tenant->tenantProfile()->create([]);
        $application = new RentalApplication;
        $application->forceFill(['property_id' => $property->id, 'tenant_profile_id' => $tenantProfile->id,
            'landlord_profile_id' => $profile->id, 'status' => 'approved', 'move_in_date' => '2026-12-01',
            'duration_months' => 3, 'requested_slots' => 1, 'submitted_at' => now()])->save();
        $this->actingAs(User::factory()->admin()->create());
        Http::fake([]);

        $index = route('admin.applications.index');
        $details = route('admin.applications.show', $application);
        $this->get($index.'?landlord_id='.$original->id)->assertOk()
            ->assertViewHas('records', fn ($records): bool => $records->total() === 1);
        $this->get($details)->assertOk()->assertSee('Contract Landlord');

        $rental = new Rental;
        $rental->forceFill(['rental_application_id' => $application->id, 'property_id' => $property->id,
            'landlord_id' => $original->id, 'customer_id' => $tenant->id, 'status' => 'awaiting_acceptance'])->save();
        Schema::table('rental_applications', function (Blueprint $table): void {
            $table->dropForeign(['landlord_profile_id']);
            $table->dropIndex(['landlord_profile_id', 'status']);
        });
        Schema::table('rental_applications', fn (Blueprint $table) => $table->dropColumn('landlord_profile_id'));

        $this->get($index)->assertOk()->assertSee('Contract Landlord');
        $this->get(route('admin.applications.index', ['landlord_id' => $original->id, 'q' => 'Contract Landlord']))
            ->assertOk()->assertViewHas('records', fn ($records): bool => $records->total() === 1);
        $this->get($index.'?landlord_id='.$current->id)->assertOk()
            ->assertViewHas('records', fn ($records): bool => $records->total() === 0);
        $this->get($details)->assertOk()->assertSee('Contract Landlord');
        $rental->forceFill(['landlord_id' => null])->save();
        $this->get($index.'?landlord_id='.$current->id)->assertOk()
            ->assertViewHas('records', fn ($records): bool => $records->total() === 1);
        Http::assertNothingSent();
    }
}
