<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::getFacadeRoot();
        $metadata = $schema->getConnection()->withoutPretending(fn (): array => [
            'rentals' => $schema->getColumnListing('rentals'),
            'recognition_key' => $schema->hasColumn('provider_payments', 'recognition_key'),
            'recognition_unique' => $schema->hasIndex('provider_payments', ['recognition_key'], 'unique'),
            'termination_tables_exist' => $schema->hasTable('tenancy_terminations') || $schema->hasTable('tenancy_termination_events'),
        ]);

        if ($metadata['termination_tables_exist']) {
            throw new RuntimeException('Existing termination tables require a schema review before applying this migration.');
        }

        Schema::table('rentals', function (Blueprint $table) use ($metadata): void {
            if (! in_array('actual_end_date', $metadata['rentals'], true)) {
                $table->date('actual_end_date')->nullable();
            }
            if (! in_array('terminated_at', $metadata['rentals'], true)) {
                $table->timestamp('terminated_at')->nullable();
            }
            if (! in_array('termination_billing_cutoff', $metadata['rentals'], true)) {
                $table->date('termination_billing_cutoff')->nullable();
            }
        });

        Schema::table('provider_payments', function (Blueprint $table) use ($metadata): void {
            if (! $metadata['recognition_key']) {
                $table->char('recognition_key', 64)->nullable();
            }
            if (! $metadata['recognition_unique']) {
                $table->unique('recognition_key');
            }
        });

        Schema::create('tenancy_terminations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rental_id')->constrained()->restrictOnDelete();
            $table->foreignId('initiator_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('active_rental_id')->nullable()->unique()->constrained('rentals')->restrictOnDelete();
            $table->string('type', 24);
            $table->string('status', 24);
            $table->text('reason');
            $table->date('requested_date');
            $table->date('effective_date');
            $table->unsignedInteger('revision')->default(1);
            $table->json('terms');
            $table->timestamp('tenant_accepted_at')->nullable();
            $table->timestamp('landlord_accepted_at')->nullable();
            $table->date('handover_date')->nullable();
            $table->timestamp('tenant_handover_at')->nullable();
            $table->timestamp('landlord_handover_at')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->unsignedInteger('released_slots')->nullable();
            $table->json('settlement')->nullable();
            $table->timestamps();
            $table->index(['status', 'effective_date', 'id']);
            $table->index(['rental_id', 'id']);
        });

        Schema::create('tenancy_termination_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('termination_id')->constrained('tenancy_terminations')->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('event', 28);
            $table->unsignedInteger('revision');
            $table->json('detail')->nullable();
            $table->timestamp('created_at');
            $table->index(['termination_id', 'id']);
        });
    }

    public function down(): void
    {
        throw new LogicException('Termination records contain durable contractual and financial history.');
    }
};
