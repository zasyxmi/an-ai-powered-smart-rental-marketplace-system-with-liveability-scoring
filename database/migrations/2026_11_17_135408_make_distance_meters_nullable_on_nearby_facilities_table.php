<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $column = collect(Schema::getColumns('nearby_facilities'))->firstWhere('name', 'distance_meters');
        if ($column['nullable']) {
            return;
        }

        Schema::table('nearby_facilities', function (Blueprint $table) use ($column): void {
            $table->rawColumn('distance_meters', $column['type'])
                ->nullable()->default($column['default'])->comment($column['comment'])->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Forward-only: unknown distances cannot safely become NOT NULL on rollback.
    }
};
