<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('session_epoch', 40)->nullable();
        });
    }

    public function down(): void
    {
        throw new LogicException('Removing account session revocation markers can revive obsolete credentials.');
    }
};
