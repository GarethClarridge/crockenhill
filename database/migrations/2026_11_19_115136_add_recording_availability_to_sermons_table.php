<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Whether a sermon has a usable recording (audio-only plan R2, §4.8). A sermon's record is kept
     * when its recording is lost or unusable, so a series shows the gap. Null is every existing row
     * and reads as "available" wherever a recording is present.
     */
    public function up(): void
    {
        Schema::table('sermons', function (Blueprint $table): void {
            $table->string('recording_availability', 16)->nullable()->after('recording_metadata');
        });
    }

    public function down(): void
    {
        Schema::table('sermons', function (Blueprint $table): void {
            $table->dropColumn('recording_availability');
        });
    }
};
