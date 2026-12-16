<?php

namespace Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

trait BuildsChatTestSchema
{
    /** Synthetic deployed-schema fixture only: no migration command or application database. */
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake([]);
        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            foreach (['name', 'email', 'password', 'role', 'account_status'] as $column) {
                $table->string($column);
            }
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });
        Schema::create('landlord_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            foreach (['company_name', 'bio', 'contact_phone'] as $column) {
                $table->text($column)->nullable();
            }
            $table->timestamps();
        });
        Schema::create('tenant_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->timestamps();
        });
        Schema::create('properties', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('landlord_profile_id')->constrained()->restrictOnDelete();
            foreach (['title', 'description', 'property_type', 'address', 'city', 'state', 'postcode', 'furnishing', 'amenities'] as $column) {
                $table->text($column)->nullable();
            }
            $table->string('status')->default('active');
            $table->timestamp('moderation_hidden_at')->nullable();
            $table->string('pricing_type')->default('fixed');
            foreach (['monthly_rent', 'platform_fee', 'deposit_amount', 'latitude', 'longitude'] as $column) {
                $table->decimal($column, 14, 7)->nullable();
            }
            $table->date('available_from')->nullable();
            $table->integer('total_slots')->default(1);
            $table->integer('occupied_slots')->default(0);
            $table->integer('reserved_slots')->default(0);
            $table->timestamps();
        });
        Schema::create('property_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('property_id')->constrained();
            $table->integer('minimum_stay_months')->nullable();
        });
        Schema::create('property_images', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('property_id')->constrained();
            $table->string('image_path');
            $table->integer('sort_order')->default(0);
        });
        Schema::create('rental_applications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('property_id')->constrained()->restrictOnDelete();
            $table->foreignId('tenant_profile_id')->constrained()->restrictOnDelete();
            $table->string('status')->default('pending');
            $table->date('move_in_date');
            $table->integer('duration_months');
            $table->integer('requested_slots');
            $table->text('message')->nullable();
            $table->json('pricing_snapshot')->nullable();
            foreach (['submitted_at', 'reviewed_at', 'reservation_released_at'] as $column) {
                $table->timestamp($column)->nullable();
            }
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('rentals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rental_application_id')->unique()->constrained()->restrictOnDelete();
            foreach (['property_id', 'customer_id', 'landlord_id'] as $column) {
                $table->unsignedBigInteger($column);
            }
            $table->integer('occupied_slots')->default(1);
            $table->string('status');
            $table->timestamp('customer_accepted_at')->nullable();
            $table->timestamps();
        });
        Schema::create('chat_threads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rental_application_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('tenant_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('landlord_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('property_id')->nullable()->constrained('properties')->restrictOnDelete();
            $table->string('status')->default('active');
            foreach (['opened_at', 'closed_at', 'last_message_at'] as $column) {
                $table->timestamp($column)->nullable();
            }
            $table->timestamps();
        });
        Schema::create('chat_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('chat_thread_id')->constrained()->restrictOnDelete();
            $table->foreignId('sender_id')->constrained('users')->restrictOnDelete();
            $table->text('message');
            $table->string('message_type')->default('text');
            $table->string('attachment_path')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }
}
