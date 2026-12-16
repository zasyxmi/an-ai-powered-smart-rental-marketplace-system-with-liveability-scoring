<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseSchemaTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_tenant_profile_is_unique_per_user(): void
    {
        $user = User::factory()->create();
        DB::table('tenant_profiles')->insert(['user_id' => $user->id]);

        $this->expectException(QueryException::class);
        DB::table('tenant_profiles')->insert(['user_id' => $user->id]);
    }

    public function test_guest_report_can_be_saved_without_an_account(): void
    {
        $property = $this->createProperty();

        DB::table('listing_reports')->insert([
            'property_id' => $property,
            'reporter_email' => 'guest@example.test',
            'reason' => 'Misleading listing',
        ]);

        $this->assertDatabaseHas('listing_reports', [
            'property_id' => $property, 'reporter_id' => null, 'status' => 'pending',
        ]);
    }

    public function test_property_deletion_removes_dependent_listing_details(): void
    {
        $property = $this->createProperty();
        DB::table('property_rules')->insert(['property_id' => $property]);
        DB::table('property_images')->insert(['property_id' => $property, 'image_path' => 'properties/photo.jpg']);
        DB::table('liveability_scores')->insert(['property_id' => $property, 'overall_score' => 75]);
        DB::table('nearby_facilities')->insert(['property_id' => $property, 'name' => 'Station', 'category' => 'transport', 'distance_meters' => 500]);
        DB::table('property_views')->insert(['property_id' => $property]);
        DB::table('listing_reports')->insert(['property_id' => $property, 'reason' => 'Duplicate']);

        DB::table('properties')->where('id', $property)->delete();

        foreach (['property_rules', 'property_images', 'liveability_scores', 'nearby_facilities', 'property_views', 'listing_reports'] as $table) {
            $this->assertDatabaseMissing($table, ['property_id' => $property]);
        }
    }

    public function test_payment_and_receipt_fields_preserve_rental_history(): void
    {
        $rental = $this->createRental();
        $user = User::factory()->create();

        DB::table('payments')->insert([
            'rental_id' => $rental, 'user_id' => $user->id,
            'payment_reference' => 'PAY-001', 'amount' => 800,
            'service_fee' => 24, 'total_amount' => 824,
            'gateway' => 'test', 'gateway_transaction_id' => 'TX-001',
            'receipt_number' => 'RCP-001', 'receipt_path' => 'receipts/RCP-001.pdf',
            'status' => 'paid',
        ]);

        $this->assertDatabaseHas('payments', [
            'payment_reference' => 'PAY-001', 'total_amount' => 824,
            'receipt_path' => 'receipts/RCP-001.pdf', 'status' => 'paid',
        ]);
        $this->expectException(QueryException::class);
        DB::table('rentals')->where('id', $rental)->delete();
    }

    public function test_rental_application_cannot_have_two_rentals(): void
    {
        $rental = $this->createRental();
        $application = DB::table('rentals')->where('id', $rental)->value('rental_application_id');

        $this->expectException(QueryException::class);
        DB::table('rentals')->insert(['rental_application_id' => $application, 'start_date' => '2026-11-01', 'monthly_rent' => 800]);
    }

    public function test_application_cannot_have_two_chat_threads(): void
    {
        $rental = $this->createRental();
        $application = DB::table('rentals')->where('id', $rental)->value('rental_application_id');
        DB::table('chat_threads')->insert(['rental_application_id' => $application]);

        $this->expectException(QueryException::class);
        DB::table('chat_threads')->insert(['rental_application_id' => $application]);
    }

    public function test_orphan_chat_message_is_rejected(): void
    {
        $user = User::factory()->create();

        $this->expectException(QueryException::class);
        DB::table('chat_messages')->insert(['chat_thread_id' => 999999, 'sender_id' => $user->id, 'message' => 'Hello']);
    }

    private function createProperty(): int
    {
        $landlord = User::factory()->create(['role' => 'landlord']);
        $profile = DB::table('landlord_profiles')->insertGetId(['user_id' => $landlord->id]);

        return DB::table('properties')->insertGetId([
            'landlord_profile_id' => $profile, 'title' => 'Student room',
            'description' => 'Room near campus', 'property_type' => 'room',
            'address' => '1 Test Street', 'city' => 'Shah Alam', 'state' => 'Selangor',
            'monthly_rent' => 800,
        ]);
    }

    private function createRental(): int
    {
        $property = $this->createProperty();
        $tenant = User::factory()->create();
        $profile = DB::table('tenant_profiles')->insertGetId(['user_id' => $tenant->id]);
        $application = DB::table('rental_applications')->insertGetId([
            'property_id' => $property, 'tenant_profile_id' => $profile,
            'move_in_date' => '2026-11-01', 'duration_months' => 12, 'status' => 'approved',
        ]);

        return DB::table('rentals')->insertGetId([
            'rental_application_id' => $application, 'start_date' => '2026-11-01', 'monthly_rent' => 800,
        ]);
    }
}
