<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $schema = Schema::getFacadeRoot();
        /** Only read metadata outside pretend mode; never schema writes. */
        $metadata = $schema->getConnection()->withoutPretending(fn (): array => [
            'columns' => $schema->getColumnListing('chat_threads'),
            'unique_application' => $schema->hasIndex('chat_threads', ['rental_application_id'], 'unique'),
        ]);
        $columns = $metadata['columns'];

        if (array_intersect(['tenant_id', 'landlord_id', 'property_id'], $columns) !== []) {
            throw new RuntimeException('Review existing conversation participant columns before applying this migration.');
        }

        if (! $metadata['unique_application']) {
            throw new RuntimeException('Confirm a unique rental_application_id index before applying this migration.');
        }

        Schema::table('chat_threads', function (Blueprint $table) {
            $table->foreignId('tenant_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('landlord_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('property_id')->nullable()->constrained('properties')->restrictOnDelete();
        });

        /** Align source-only installations with the owner-confirmed deployed activity columns. */
        Schema::table('chat_threads', function (Blueprint $table) use ($columns) {
            if (! in_array('status', $columns, true)) {
                $table->string('status', 30)->default('active');
            }
            foreach (['opened_at', 'closed_at', 'last_message_at'] as $column) {
                if (! in_array($column, $columns, true)) {
                    $table->timestamp($column)->nullable();
                }
            }
        });

        Schema::table('chat_threads', function (Blueprint $table) {
            $table->index(['tenant_id', 'last_message_at', 'id'], 'chat_threads_tenant_activity_index');
            $table->index(['landlord_id', 'last_message_at', 'id'], 'chat_threads_landlord_activity_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        throw new RuntimeException('Participant snapshots must be retained. Use a reviewed forward migration.');
    }
};
