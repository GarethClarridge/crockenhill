<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What moving a series on the rota needs (#1604): an item can be taken out of its run without losing
 * its history, keeps the series name its service had while it waits, and an operation can be undone once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rota_series_items', function (Blueprint $table): void {
            // Only while it has no service, like the title and passage.
            $table->string('series_name')->nullable()->after('position');
            // Kept rather than deleted, so that the operation that took it out can be read and undone.
            $table->timestamp('removed_at')->nullable()->after('passage');
        });

        DB::statement(<<<'SQL'
            ALTER TABLE `rota_series_items` ADD CONSTRAINT `rota_series_items_nothing_kept_with_a_service_check`
            CHECK (`rota_service_plan_id` IS NULL OR (`series_name` IS NULL AND `removed_at` IS NULL))
            SQL);

        Schema::table('rota_operations', function (Blueprint $table): void {
            $table->string('kind', 10)->default('plan')->after('token');
            // Unique, so that nothing is undone twice.
            $table->foreignId('undoes_id')->nullable()->unique()->after('rota_series_id')->constrained('rota_operations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('rota_operations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('undoes_id');
            $table->dropColumn('kind');
        });

        DB::statement('ALTER TABLE `rota_series_items` DROP CHECK `rota_series_items_nothing_kept_with_a_service_check`');

        Schema::table('rota_series_items', function (Blueprint $table): void {
            $table->dropColumn(['series_name', 'removed_at']);
        });
    }
};
