<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_reminder_deliveries', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('rental_payment_schedule_id')->constrained('rental_payment_schedules')->restrictOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $table->string('stage', 32);
            $table->string('channel', 16);
            $table->string('status', 24)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->uuid('notification_id')->unique();
            $table->uuid('processing_token')->nullable();
            $table->timestamp('processing_started_at')->nullable();
            $table->timestamp('send_started_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->string('provider_message_id', 128)->nullable();
            $table->string('reason_code', 64)->nullable();
            $table->timestamps();
            $table->unique(['rental_payment_schedule_id', 'stage', 'channel'], 'reminder_bill_stage_channel_unique');
            $table->index(['status', 'created_at']);
        });
    }

    /** Forward only: preserve delivery history and existing notifications. */
    public function down(): void {}
};
