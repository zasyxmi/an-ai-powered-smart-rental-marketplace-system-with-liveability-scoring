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
        if (Schema::hasColumn('liveability_scores', 'hospital_score') && ! Schema::hasColumn('liveability_scores', 'healthcare_score')) {
            Schema::table('liveability_scores', function (Blueprint $table): void {
                $table->renameColumn('hospital_score', 'healthcare_score');
            });
        }
        Schema::table('liveability_scores', function (Blueprint $table): void {
            if (! Schema::hasColumn('liveability_scores', 'overall_score')) {
                $table->decimal('overall_score', 5, 2)->nullable();
            }
            foreach (['category_scores', 'calculation_details'] as $column) {
                if (! Schema::hasColumn('liveability_scores', $column)) {
                    $table->json($column)->nullable();
                }
            }
            if (! Schema::hasColumn('liveability_scores', 'calculation_version')) {
                $table->string('calculation_version', 50)->nullable();
            }
        });
        foreach (Schema::getColumns('liveability_scores') as $column) {
            if (in_array($column['name'], ['overall_score', 'transport_score', 'healthcare_score', 'education_score', 'shopping_score', 'safety_score'], true) && ! $column['nullable']) {
                Schema::table('liveability_scores', function (Blueprint $table) use ($column): void {
                    $table->rawColumn($column['name'], $column['type'])->nullable()->default($column['default'])->comment($column['comment'])->change();
                });
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Forward-only: retain score data and nullable values instead of inventing missing scores.
    }
};
