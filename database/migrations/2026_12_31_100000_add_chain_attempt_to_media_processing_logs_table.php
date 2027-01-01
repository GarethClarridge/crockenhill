<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How many times a run's jobs have been started, so an old job can tell that it has been replaced. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media_processing_logs', function (Blueprint $table): void {
            $table->unsignedInteger('chain_attempt')->default(0)->after('attempt_count');
        });
    }

    public function down(): void
    {
        Schema::table('media_processing_logs', function (Blueprint $table): void {
            $table->dropColumn('chain_attempt');
        });
    }
};
