<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('nearby_facilities', function (Blueprint $table): void {
            $table->string('google_place_id')->nullable();
            $table->unique(['property_id', 'category', 'google_place_id'], 'nearby_google_place_unique');
        });

        // Both names exist in project history; identifier-only associations have no stored display name.
        foreach (['name', 'facility_name'] as $column) {
            if (Schema::hasColumn('nearby_facilities', $column)) {
                Schema::table('nearby_facilities', function (Blueprint $table) use ($column): void {
                    $table->string($column)->nullable()->change();
                });
            }
        }
        Schema::table('nearby_facilities', function (Blueprint $table): void {
            if (Schema::hasColumn('nearby_facilities', 'source')) {
                $table->string('source')->nullable()->change();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('nearby_facilities')->whereNotNull('google_place_id')->delete();
        // Nullability stays relaxed: rollback cannot restore names that were never stored.
        Schema::table('nearby_facilities', function (Blueprint $table): void {
            $table->dropUnique('nearby_google_place_unique');
            $table->dropColumn('google_place_id');
        });
    }
};
