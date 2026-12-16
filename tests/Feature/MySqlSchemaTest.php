<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\LandlordProfile;
use App\Models\ListingReport;
use App\Models\LiveabilityScore;
use App\Models\NearbyFacility;
use App\Models\OtpVerification;
use App\Models\Payment;
use App\Models\Property;
use App\Models\PropertyImage;
use App\Models\PropertyRule;
use App\Models\PropertyView;
use App\Models\Rental;
use App\Models\RentalApplication;
use App\Models\TenantProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MySqlSchemaTest extends TestCase
{
    public function test_models_and_relationship_queries_match_the_live_mysql_schema(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Set DB_CONNECTION=mysql and DB_DATABASE=smart_rental for read-only verification.');
        }
        $this->assertSame('smart_rental', DB::selectOne('SELECT DATABASE() AS name')->name);
        $models = [
            User::class,
            TenantProfile::class,
            LandlordProfile::class,
            OtpVerification::class,
            Property::class,
            PropertyRule::class,
            PropertyImage::class,
            LiveabilityScore::class,
            NearbyFacility::class,
            PropertyView::class,
            RentalApplication::class,
            Rental::class,
            Payment::class,
            ChatThread::class,
            ChatMessage::class,
            ListingReport::class,
        ];
        $foreignKeys = collect(DB::select('SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL'))
            ->map(fn (object $key): string => $key->TABLE_NAME.'.'.$key->COLUMN_NAME.'->'.$key->REFERENCED_TABLE_NAME.'.'.$key->REFERENCED_COLUMN_NAME)->sort()->values()->all();
        $modelForeignKeys = [];
        $relationshipCount = 0;

        foreach ($models as $modelClass) {
            $model = new $modelClass;
            $columns = collect(DB::select('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$model->getTable()]))->pluck('COLUMN_NAME')->all();
            $this->assertSame([], array_values(array_diff($model->getFillable(), $columns)), $modelClass);
            $this->assertSame([], array_values(array_diff(array_keys($model->getCasts()), $columns)), $modelClass);
            foreach ((new \ReflectionClass($modelClass))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                $returnType = $method->getReturnType();
                if ($method->getDeclaringClass()->getName() !== $modelClass || ! $returnType instanceof \ReflectionNamedType || ! is_a($returnType->getName(), Relation::class, true)) {
                    continue;
                }
                $relation = $model->{$method->getName()}();
                $modelClass::whereHas($method->getName())->limit(1)->get();
                $relationshipCount++;
                if ($relation instanceof BelongsTo) {
                    $modelForeignKeys[] = $model->getTable().'.'.$relation->getForeignKeyName().'->'.$relation->getRelated()->getTable().'.'.$relation->getOwnerKeyName();
                }
            }
        }

        sort($modelForeignKeys);
        $this->assertSame($foreignKeys, $modelForeignKeys);
        $this->assertSame(51, $relationshipCount);
        $this->assertSame('notifications', (new User)->notifications()->getRelated()->getTable());
    }

    public function test_development_database_has_complete_application_schema(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Set DB_CONNECTION=mysql and DB_DATABASE=smart_rental for read-only verification.');
        }
        $this->assertSame('smart_rental', DB::selectOne('SELECT DATABASE() AS name')->name);
        $required = [
            'users' => ['id', 'name', 'email', 'email_verified_at', 'password', 'remember_token', 'created_at', 'updated_at', 'role', 'phone', 'account_status'],
            'landlord_profiles' => ['id', 'user_id', 'company_name', 'bio', 'contact_phone', 'created_at', 'updated_at'],
            'otp_verifications' => ['id', 'user_id', 'otp_hash', 'expires_at', 'verified_at', 'attempts', 'created_at', 'updated_at'],
            'properties' => ['id', 'landlord_profile_id', 'title', 'description', 'property_type', 'address', 'city', 'state', 'postcode', 'latitude', 'longitude', 'monthly_rent', 'platform_fee', 'deposit_amount', 'bedrooms', 'bathrooms', 'floor_area_sqft', 'furnishing', 'amenities', 'available_from', 'total_slots', 'occupied_slots', 'reserved_slots', 'liveability_score', 'view_count', 'status', 'created_at', 'updated_at'],
            'notifications' => ['id', 'type', 'notifiable_type', 'notifiable_id', 'data', 'read_at', 'created_at', 'updated_at'],
            'tenant_profiles' => ['id', 'user_id', 'date_of_birth', 'gender', 'occupation', 'institution', 'bio', 'preferred_budget_min', 'preferred_budget_max', 'preferred_city', 'preferred_move_in_date', 'preferences', 'emergency_contact_name', 'emergency_contact_phone', 'created_at', 'updated_at'],
            'property_rules' => ['id', 'property_id', 'preferred_gender', 'preferred_occupation', 'smoking_allowed', 'pets_allowed', 'visitors_allowed', 'cooking_allowed', 'minimum_stay_months', 'additional_rules', 'quiet_environment', 'created_at', 'updated_at'],
            'property_images' => ['id', 'property_id', 'image_path', 'caption', 'is_cover', 'sort_order', 'created_at', 'updated_at'],
            'liveability_scores' => ['id', 'property_id', 'overall_score', 'transport_score', 'healthcare_score', 'education_score', 'shopping_score', 'safety_score', 'recreation_score', 'environment_score', 'category_scores', 'calculation_details', 'calculation_version', 'calculated_at', 'created_at', 'updated_at'],
            'nearby_facilities' => ['id', 'property_id', 'name', 'category', 'external_place_id', 'address', 'latitude', 'longitude', 'distance_meters', 'travel_time_minutes', 'source', 'created_at', 'updated_at'],
            'property_views' => ['id', 'property_id', 'user_id', 'session_id', 'ip_address', 'user_agent', 'viewed_at', 'created_at', 'updated_at'],
            'rental_applications' => ['id', 'property_id', 'tenant_profile_id', 'move_in_date', 'duration_months', 'requested_slots', 'message', 'preferences', 'preference_match_score', 'preference_match_details', 'status', 'submitted_at', 'reviewed_at', 'reviewed_by', 'rejection_reason', 'cancelled_at', 'created_at', 'updated_at'],
            'rentals' => ['id', 'rental_application_id', 'start_date', 'end_date', 'actual_end_date', 'occupied_slots', 'monthly_rent', 'deposit_amount', 'service_fee', 'currency', 'status', 'activated_at', 'terminated_at', 'termination_reason', 'notes', 'created_at', 'updated_at'],
            'payments' => ['id', 'rental_id', 'user_id', 'payment_reference', 'payment_type', 'amount', 'service_fee', 'total_amount', 'currency', 'billing_period_start', 'billing_period_end', 'due_date', 'status', 'payment_method', 'gateway', 'gateway_order_id', 'gateway_transaction_id', 'gateway_response', 'paid_at', 'failed_at', 'failure_reason', 'refunded_amount', 'refunded_at', 'receipt_number', 'receipt_path', 'receipt_issued_at', 'created_at', 'updated_at'],
            'chat_threads' => ['id', 'rental_application_id', 'status', 'opened_at', 'closed_at', 'last_message_at', 'created_at', 'updated_at'],
            'chat_messages' => ['id', 'chat_thread_id', 'sender_id', 'message', 'message_type', 'attachment_path', 'read_at', 'created_at', 'updated_at'],
            'listing_reports' => ['id', 'property_id', 'reporter_id', 'reporter_name', 'reporter_email', 'reason', 'description', 'ip_address', 'status', 'reviewed_by', 'reviewed_at', 'moderation_notes', 'moderation_action', 'created_at', 'updated_at'],
        ];
        $columns = collect(DB::select('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()'));
        $tables = collect(DB::select('SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'));
        foreach ($required as $table => $names) {
            $this->assertSame('InnoDB', $tables->firstWhere('TABLE_NAME', $table)?->ENGINE, $table);
            $this->assertSame([], array_values(array_diff($names, $columns->where('TABLE_NAME', $table)->pluck('COLUMN_NAME')->all())), $table);
        }
        $expected = [
            ['landlord_profiles', 'user_id', 'users', 'id'],
            ['otp_verifications', 'user_id', 'users', 'id'],
            ['properties', 'landlord_profile_id', 'landlord_profiles', 'id'],
            ['tenant_profiles', 'user_id', 'users', 'id'],
            ['property_rules', 'property_id', 'properties', 'id'],
            ['property_images', 'property_id', 'properties', 'id'],
            ['liveability_scores', 'property_id', 'properties', 'id'],
            ['nearby_facilities', 'property_id', 'properties', 'id'],
            ['property_views', 'property_id', 'properties', 'id'],
            ['property_views', 'user_id', 'users', 'id'],
            ['rental_applications', 'property_id', 'properties', 'id'],
            ['rental_applications', 'tenant_profile_id', 'tenant_profiles', 'id'],
            ['rental_applications', 'reviewed_by', 'users', 'id'],
            ['rentals', 'rental_application_id', 'rental_applications', 'id'],
            ['payments', 'rental_id', 'rentals', 'id'],
            ['payments', 'user_id', 'users', 'id'],
            ['chat_threads', 'rental_application_id', 'rental_applications', 'id'],
            ['chat_messages', 'chat_thread_id', 'chat_threads', 'id'],
            ['chat_messages', 'sender_id', 'users', 'id'],
            ['listing_reports', 'property_id', 'properties', 'id'],
            ['listing_reports', 'reporter_id', 'users', 'id'],
            ['listing_reports', 'reviewed_by', 'users', 'id'],
        ];
        $actual = collect(DB::select('SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL'))
            ->map(fn (object $key): array => [$key->TABLE_NAME, $key->COLUMN_NAME, $key->REFERENCED_TABLE_NAME, $key->REFERENCED_COLUMN_NAME])->all();
        $this->assertCount(22, $actual);
        foreach ($expected as $key) {
            $this->assertContains($key, $actual);
        }
        $unique = [
            'users' => [['email']],
            'tenant_profiles' => [['user_id']],
            'landlord_profiles' => [['user_id']],
            'property_rules' => [['property_id']],
            'liveability_scores' => [['property_id']],
            'rentals' => [['rental_application_id']],
            'chat_threads' => [['rental_application_id']],
            'payments' => [['payment_reference'], ['receipt_number'], ['gateway', 'gateway_transaction_id']],
        ];
        $indexes = collect(DB::select('SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME, SEQ_IN_INDEX FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND NON_UNIQUE = 0 ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX'));
        foreach ($unique as $table => $expectedIndexes) {
            $actualIndexes = $indexes->where('TABLE_NAME', $table)->groupBy('INDEX_NAME')->map(fn ($index): array => $index->pluck('COLUMN_NAME')->all())->values()->all();
            foreach ($expectedIndexes as $index) {
                $this->assertContains($index, $actualIndexes, $table);
            }
        }
        foreach (array_keys($required) as $table) {
            $this->assertSame(['id'], $indexes->where('TABLE_NAME', $table)->where('INDEX_NAME', 'PRIMARY')->pluck('COLUMN_NAME')->all(), $table);
        }
        $this->assertSame([], $tables->reject(fn (object $table): bool => $table->ENGINE === 'InnoDB')->pluck('TABLE_NAME')->all());
    }
}
