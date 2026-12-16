<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('provider_payments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('payment_transaction_id')->constrained('payment_transactions')->restrictOnDelete();
            $table->string('provider', 32);
            $table->string('environment', 16);
            $table->string('provider_bill_code', 128);
            $table->string('provider_reference', 191);
            $table->string('provider_status', 4);
            $table->unsignedBigInteger('amount_minor')->nullable();
            $table->boolean('reference_matches');
            $table->string('channel', 32)->nullable();
            $table->string('review_reason', 64)->nullable();
            $table->timestamps();
            $table->unique(['provider', 'environment', 'provider_bill_code', 'provider_reference'], 'pp_provider_identity_unique');
        });
        Schema::table('payments', function (Blueprint $table): void {
            $table->foreignId('rental_payment_schedule_id')->nullable()->constrained('rental_payment_schedules')->restrictOnDelete();
            $table->unique('rental_payment_schedule_id', 'payments_bill_credit_unique');
            $table->foreignId('verified_provider_payment_id')->nullable()->constrained('provider_payments')->restrictOnDelete();
            $table->unique('verified_provider_payment_id', 'payments_verified_evidence_unique');
            $table->char('verification_credit_key', 64)->nullable()->unique('payments_verification_credit_unique');
        });
    }

    /** Forward only: preserve financial evidence and settlement links. */
    public function down(): void {}
};
