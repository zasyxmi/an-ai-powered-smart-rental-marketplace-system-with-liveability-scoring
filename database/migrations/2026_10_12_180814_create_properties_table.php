
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('properties', function (Blueprint $table) {
            $table->id();

            $table->foreignId('landlord_profile_id')
                ->constrained('landlord_profiles')
                ->restrictOnDelete();

            $table->string('title');
            $table->text('description');

            $table->string('property_type', 50);
            $table->string('address');
            $table->string('city', 100);
            $table->string('state', 100);
            $table->string('postcode', 10)->nullable();

            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();

            $table->decimal('monthly_rent', 10, 2);
            $table->decimal('platform_fee', 10, 2)->default(0);
            $table->decimal('deposit_amount', 10, 2)->default(0);
            $table->unsignedSmallInteger('bedrooms')->nullable();
            $table->unsignedSmallInteger('bathrooms')->nullable();
            $table->decimal('floor_area_sqft', 10, 2)->nullable();
            $table->string('furnishing', 30)->nullable();
            $table->json('amenities')->nullable();
            $table->date('available_from')->nullable();

            $table->unsignedInteger('total_slots')->default(1);
            $table->unsignedInteger('occupied_slots')->default(0);
            $table->unsignedInteger('reserved_slots')->default(0);

            $table->decimal('liveability_score', 5, 2)->nullable();
            $table->unsignedBigInteger('view_count')->default(0);

            $table->string('status', 30)->default('active');

            $table->timestamps();

            $table->index(['city', 'state']);
            $table->index(['status', 'monthly_rent']);
            $table->index('liveability_score');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('properties');
    }
};
