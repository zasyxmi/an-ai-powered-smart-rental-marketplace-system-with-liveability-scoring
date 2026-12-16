<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_action_audits', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 64);
            $table->string('target_type', 32);
            $table->unsignedBigInteger('target_id');
            $table->text('reason');
            $table->text('before_values');
            $table->text('after_values');
            $table->timestamp('occurred_at');
            $table->string('outcome', 24);
            $table->uuid('correlation_id')->unique();
            $table->index(['target_type', 'target_id', 'occurred_at'], 'admin_audit_target_time');
            $table->index(['actor_id', 'occurred_at'], 'admin_audit_actor_time');
        });
    }

    /** The durable ledger is forward-only. */
    public function down(): void
    {
        throw new LogicException('The administrator audit ledger cannot be rolled back automatically.');
    }
};
