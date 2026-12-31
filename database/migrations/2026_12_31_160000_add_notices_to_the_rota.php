<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Each Sunday's notices (#1586): what the church calendar held for it, and what admins have changed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rota_notice_calendars', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rota_sunday_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('events');
            $table->dateTime('read_at')->nullable();
        });

        Schema::create('rota_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rota_sunday_id')->constrained()->cascadeOnDelete();
            $table->string('text', 1000)->nullable();
            $table->json('events')->nullable();
            $table->boolean('is_removed')->default(false);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        Schema::table('rota_changes', function (Blueprint $table): void {
            $table->boolean('is_notice')->default(false)->after('rota_service_plan_id');
        });

        Schema::table('calendar_syncs', function (Blueprint $table): void {
            $table->json('failed_dates')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('calendar_syncs', function (Blueprint $table): void {
            $table->dropColumn('failed_dates');
        });

        Schema::table('rota_changes', function (Blueprint $table): void {
            $table->dropColumn('is_notice');
        });

        Schema::dropIfExists('rota_notices');
        Schema::dropIfExists('rota_notice_calendars');
    }
};
