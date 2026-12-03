<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A rolled-back redirect is kept and marked, not deleted (review finding 11, 2026-11-23): a deleted row left a retry of
 * the completed batch nothing to find, so it absorbed the restored sermon again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sermon_redirects', function (Blueprint $table): void {
            $table->timestamp('rolled_back_at')->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('sermon_redirects', function (Blueprint $table): void {
            $table->dropColumn('rolled_back_at');
        });
    }
};
