<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rentals', function (Blueprint $t): void {
            $t->uuid('agreement_reference')->nullable()->unique();
            $t->string('agreement_version', 40)->nullable();
            $t->json('agreement_snapshot')->nullable();
            $t->string('agreement_hash', 64)->nullable();
            $t->timestamp('agreement_created_at')->nullable();
            $t->string('accepted_agreement_hash', 64)->nullable();
            $t->string('accepted_agreement_version', 40)->nullable();
            $t->timestamp('declined_at')->nullable();
            $t->text('decline_reason')->nullable();
        });
    }

    public function down(): void
    { /* Forward-only: preserve recorded acknowledgement and agreement history. */
    }
};
