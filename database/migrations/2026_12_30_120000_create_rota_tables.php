<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Sunday rota (#1583): who is due to lead, preach and read, one row per Sunday and one per service.
 *
 * Kept apart from `church_services`, whose rows record services that have an order, email or
 * recording and carry review states that an empty future service would confuse.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rota_sundays', function (Blueprint $table): void {
            $table->id();
            $table->date('date')->unique();
            $table->string('notes', 500)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        Schema::create('rota_service_plans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rota_sunday_id')->constrained()->cascadeOnDelete();
            $table->string('service', 10);
            $table->string('leader')->nullable();
            $table->foreignId('preacher_id')->nullable()->constrained()->nullOnDelete();
            $table->string('preacher_name')->nullable();
            $table->string('passage')->nullable();
            $table->string('reader')->nullable();
            $table->string('childrens_talk_speaker')->nullable();
            $table->string('childrens_talk_subject')->nullable();
            $table->string('mission_speaker')->nullable();
            $table->string('mission_partner')->nullable();
            $table->string('prayer_topics', 500)->nullable();
            $table->boolean('communion')->default(false);
            $table->string('communion_leader')->nullable();
            $table->string('communion_prayer')->nullable();
            $table->string('communion_distribution')->nullable();
            $table->json('needs_cover');
            $table->boolean('not_held_here')->default(false);
            $table->string('not_held_reason')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['rota_sunday_id', 'service']);
        });

        Schema::create('rota_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rota_sunday_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rota_service_plan_id')->nullable()->constrained()->cascadeOnDelete();
            // `users.id` is a plain unsigned integer.
            $table->unsignedInteger('user_id')->nullable();
            $table->string('user_name');
            $table->json('changes');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rota_changes');
        Schema::dropIfExists('rota_service_plans');
        Schema::dropIfExists('rota_sundays');
    }
};
