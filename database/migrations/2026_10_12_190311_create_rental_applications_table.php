
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rental_applications', function (Blueprint $table) {
            $table->id();

            $table->foreignId('property_id')
                ->constrained('properties')
                ->restrictOnDelete();

            $table->foreignId('tenant_profile_id')
                ->constrained('tenant_profiles')
                ->restrictOnDelete();

            $table->foreignId('landlord_profile_id')
                ->constrained('landlord_profiles')
                ->restrictOnDelete();

            $table->string('occupation_type', 50);
            $table->date('move_in_date');
            $table->unsignedInteger('rental_duration_months');
            $table->unsignedInteger('number_of_occupants')->default(1);

            $table->boolean('is_smoker')->default(false);
            $table->boolean('has_pets')->default(false);

            $table->string('income_range', 100)->nullable();
            $table->string('financial_support', 100)->nullable();
            $table->text('introduction')->nullable();

            $table->decimal('match_score', 5, 2)->nullable();

            $table->string('status', 30)->default('pending');
            $table->timestamp('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();

            $table->timestamps();

            $table->index(['property_id', 'status']);
            $table->index(['tenant_profile_id', 'status']);
            $table->index(['landlord_profile_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rental_applications');
    }
};
