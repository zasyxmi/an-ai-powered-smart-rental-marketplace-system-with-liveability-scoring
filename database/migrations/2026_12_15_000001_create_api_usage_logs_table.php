<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_usage_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 32);
            $table->string('operation', 32);
            $table->string('outcome', 32);
            $table->string('model', 32)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('total_tokens')->nullable();
            $table->string('environment', 16)->nullable();
            $table->dateTime('requested_at');
            $table->dateTime('created_at');

            $table->index(['requested_at', 'id']);
            $table->index(['provider', 'requested_at']);
            $table->index(['operation', 'requested_at']);
            $table->index(['outcome', 'requested_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_usage_logs');
    }
};
