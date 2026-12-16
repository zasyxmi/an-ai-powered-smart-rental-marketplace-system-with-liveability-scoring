
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('rental_id')
                ->constrained('rentals')
                ->restrictOnDelete();

            $table->decimal('rental_amount', 10, 2);
            $table->decimal('platform_fee', 10, 2);
            $table->decimal('total_amount', 10, 2);

            $table->string('payment_status', 30)
                ->default('pending');

            $table->string('payment_gateway', 50)->nullable();

            $table->string('gateway_reference')
                ->nullable()
                ->unique();

            $table->string('gateway_transaction_id')
                ->nullable()
                ->unique();

            $table->timestamp('paid_at')->nullable();

            $table->string('receipt_number')
                ->nullable()
                ->unique();

            $table->string('receipt_file')->nullable();

            $table->timestamps();

            $table->index(['rental_id', 'payment_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
