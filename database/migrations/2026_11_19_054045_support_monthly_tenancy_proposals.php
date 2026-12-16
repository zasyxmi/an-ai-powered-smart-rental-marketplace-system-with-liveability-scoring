<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['property_id' => 'properties', 'landlord_id' => 'users', 'customer_id' => 'users'] as $column => $target) {
            if (! Schema::hasColumn('rentals', $column)) {
                Schema::table('rentals', fn (Blueprint $table) => $table->foreignId($column)->nullable()->constrained($target)->restrictOnDelete());
            }
        }
        foreach (['duration_months', 'payment_due_day', 'first_payment_due_date', 'total_contractual_rent', 'payment_frequency', 'customer_accepted_at', 'monthly_rent', 'currency'] as $column) {
            if (Schema::hasColumn('rentals', $column)) {
                continue;
            }Schema::table('rentals', function (Blueprint $table) use ($column): void {
                match ($column) {
                    'duration_months' => $table->unsignedSmallInteger($column)->nullable(),'payment_due_day' => $table->unsignedTinyInteger($column)->nullable(),'first_payment_due_date' => $table->date($column)->nullable(),'total_contractual_rent' => $table->decimal($column, 14, 2)->nullable(),'payment_frequency' => $table->string($column, 20)->default('monthly'),'customer_accepted_at' => $table->timestamp($column)->nullable(),'monthly_rent' => $table->decimal($column, 10, 2)->nullable(),'currency' => $table->string($column, 3)->default('MYR')
                };
            });
        }
        Schema::create('rental_payment_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rental_id')->constrained('rentals')->restrictOnDelete();
            $table->unsignedSmallInteger('billing_sequence');
            $table->date('period_start');
            $table->date('period_end');
            $table->date('due_date');
            $table->decimal('amount_due', 10, 2);
            $table->string('currency', 3)->default('MYR');
            $table->string('status', 20)->default('scheduled');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['rental_id', 'billing_sequence']);
            $table->index(['status', 'due_date']);
        });
    }

    public function down(): void
    { /* Forward-only: preserve existing tenancy and billing records. */
    }
};
