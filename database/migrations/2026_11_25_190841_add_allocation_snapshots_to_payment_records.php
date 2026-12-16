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
        Schema::table('payment_transactions', function (Blueprint $table): void {
            $table->json('allocation_snapshot')->nullable();
            $table->timestamp('allocation_recognized_at')->nullable();
        });
        Schema::table('provider_payments', function (Blueprint $table): void {
            $table->json('allocation_evidence')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Forward only: financial snapshots and provider evidence must be retained.
    }
};
