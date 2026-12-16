<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('properties', 'pricing_type')) {
            Schema::table('properties', fn (Blueprint $t) => $t->string('pricing_type', 20)->default('fixed'));
        }
        foreach (['rental_applications', 'rentals'] as $name) {
            if (! Schema::hasColumn($name, 'pricing_snapshot')) {
                Schema::table($name, fn (Blueprint $t) => $t->json('pricing_snapshot')->nullable());
            }
        }
    }

    public function down(): void
    { /* Forward-only: preserve application and accepted pricing history. */
    }
};
