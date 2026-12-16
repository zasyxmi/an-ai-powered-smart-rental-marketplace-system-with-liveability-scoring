<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['rental_duration_months' => 'duration_months', 'number_of_occupants' => 'requested_slots', 'introduction' => 'message'] as $old => $new) {
            if (Schema::hasColumn('rental_applications', $old) && ! Schema::hasColumn('rental_applications', $new)) {
                Schema::table('rental_applications', fn (Blueprint $table) => $table->renameColumn($old, $new));
            }
        }
        if (! Schema::hasColumn('rental_applications', 'submitted_at')) {
            Schema::table('rental_applications', fn (Blueprint $table) => $table->timestamp('submitted_at')->nullable());
        }
        if (Schema::hasColumn('rental_applications', 'occupation_type')) {
            Schema::table('rental_applications', fn (Blueprint $table) => $table->string('occupation_type', 50)->nullable()->change());
        }
        if (Schema::hasColumn('rental_applications', 'landlord_profile_id')) {
            Schema::table('rental_applications', fn (Blueprint $table) => $table->unsignedBigInteger('landlord_profile_id')->nullable()->change());
        }
    }

    public function down(): void
    { /* Forward-only: preserve submitted data and schema compatibility. */
    }
};
