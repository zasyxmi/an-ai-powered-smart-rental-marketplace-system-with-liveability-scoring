<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('rental_applications', 'reviewed_by')) {
            Schema::table('rental_applications', fn (Blueprint $table) => $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete());
        }
    }

    public function down(): void
    { /* Forward-only: retain review history. */
    }
};
