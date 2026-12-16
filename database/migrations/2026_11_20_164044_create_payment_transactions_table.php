<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_transactions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->foreignId('rental_bill_id')->constrained('rental_payment_schedules')->restrictOnDelete();
            $table->foreignId('payer_id')->constrained('users')->restrictOnDelete();
            $table->string('transaction_reference', 26)->unique('pt_reference_unique');
            $table->string('provider', 32)->default('toyyibpay');
            $table->string('environment', 16)->default('sandbox');
            $table->char('currency', 3)->default('MYR');
            $table->unsignedBigInteger('amount_minor');
            $table->enum('status', ['initiated', 'pending', 'verification_required', 'successful', 'failed', 'cancelled'])->default('initiated');
            $table->enum('payment_source', ['manual', 'automatic'])->default('manual');
            $table->string('provider_bill_code', 128)->nullable();
            $table->string('provider_transaction_id', 191)->nullable();
            $table->string('provider_status', 32)->nullable();
            $table->string('failure_code', 64)->nullable();
            $table->timestamp('initiated_at');
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unsignedBigInteger('unresolved_bill_id')->nullable()->storedAs("CASE WHEN status IN ('initiated', 'pending', 'verification_required') THEN rental_bill_id ELSE NULL END");
            $table->unique('unresolved_bill_id', 'pt_unresolved_bill_unique');
            $table->index(['rental_bill_id', 'created_at'], 'pt_bill_created_index');
            $table->index(['payer_id', 'created_at'], 'pt_payer_created_index');
            $table->index(['status', 'created_at'], 'pt_status_created_index');
            $table->unique(['provider', 'environment', 'provider_bill_code'], 'pt_provider_bill_unique');
            $table->index(['provider', 'environment', 'provider_transaction_id'], 'pt_provider_transaction_index');
            $table->index('paid_at', 'pt_paid_at_index');
        });
    }

    /** Forward-only financial audit migration: rollback must not delete payment attempts. */
    public function down(): void {}
};
