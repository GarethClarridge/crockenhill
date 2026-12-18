<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A sermon cut from a whole service recorded as sound only. Additive: every
     * existing value, the character set, collation, default and NOT NULL are kept.
     */
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement("ALTER TABLE `sermons` MODIFY `source_type` ENUM('manual','audio_upload','livestream','video_upload','audio_service') CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL DEFAULT 'manual'");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement("ALTER TABLE `sermons` MODIFY `source_type` ENUM('manual','audio_upload','livestream','video_upload') CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci NOT NULL DEFAULT 'manual'");
    }
};
