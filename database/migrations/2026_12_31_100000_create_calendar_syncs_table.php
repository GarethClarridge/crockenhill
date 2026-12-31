<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_syncs', function (Blueprint $table): void {
            $table->id();
            $table->dateTime('synced_at');
            $table->json('skipped_dates');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_syncs');
    }
};
