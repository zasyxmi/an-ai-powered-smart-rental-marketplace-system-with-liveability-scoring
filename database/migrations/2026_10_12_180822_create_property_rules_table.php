
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_rules', function (Blueprint $table) {
            $table->id();

            $table->foreignId('property_id')
                ->unique()
                ->constrained('properties')
                ->cascadeOnDelete();

            $table->boolean('smoking_allowed')->default(false);
            $table->boolean('pets_allowed')->default(false);

            $table->unsignedInteger('max_occupants')->nullable();

            $table->string('preferred_occupation', 50)->nullable();
            $table->string('preferred_gender', 20)->nullable();

            $table->unsignedInteger('minimum_rental_months')->nullable();

            $table->text('additional_rules')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_rules');
    }
};
