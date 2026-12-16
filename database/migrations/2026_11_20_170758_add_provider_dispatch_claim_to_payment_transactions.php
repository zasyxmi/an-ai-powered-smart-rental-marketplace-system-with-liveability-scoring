<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_transactions', function (Blueprint $table): void {
            $table->timestamp('provider_dispatched_at')->nullable();
        });
    }

    /** Preserve dispatch evidence and existing financial history. */
    public function down(): void {}
};
