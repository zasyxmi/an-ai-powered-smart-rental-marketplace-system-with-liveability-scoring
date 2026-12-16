<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ChatMigrationPreviewTest extends TestCase
{
    public function test_preview_reads_real_metadata_without_applying_schema_changes(): void
    {
        Http::fake();
        Schema::create('chat_threads', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('rental_application_id')->unique();
            $table->string('status')->default('active');
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('last_message_at')->nullable();
        });
        $before = Schema::getColumnListing('chat_threads');
        $migration = require database_path('migrations/2026_11_28_151307_add_frozen_participants_to_chat_threads_table.php');
        $queries = Schema::getConnection()->pretend(fn () => $migration->up());
        $sql = implode("\n", array_column($queries, 'query'));
        $this->assertStringContainsString('tenant_id', $sql);
        $this->assertStringNotContainsString('add column "status"', $sql);
        $this->assertSame($before, Schema::getColumnListing('chat_threads'));
        Http::assertNothingSent();
    }

    public function test_preview_still_rejects_a_genuinely_missing_unique_application_index(): void
    {
        Schema::create('chat_threads', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('rental_application_id');
        });
        $migration = require database_path('migrations/2026_11_28_151307_add_frozen_participants_to_chat_threads_table.php');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Confirm a unique rental_application_id index');
        Schema::getConnection()->pretend(fn () => $migration->up());
    }
}
