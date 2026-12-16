<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->timestamp('moderation_hidden_at')->nullable();
            $table->uuid('moderation_revision')->nullable();
            $table->index(['status', 'moderation_hidden_at']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Removing moderation fields could expose hidden listings.');
    }
};
