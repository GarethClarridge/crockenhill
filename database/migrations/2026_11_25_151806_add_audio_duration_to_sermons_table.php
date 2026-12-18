<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The MP3's own measured length (audio-only plan §15.2, review finding 5). `duration` is the video's,
     * and a video run's MP3 can be shorter where J4b took a gap out of the MP3 only, so the podcast feed
     * and the audio object need a figure of their own. Null is every existing row and reads as `duration`.
     */
    public function up(): void
    {
        Schema::table('sermons', function (Blueprint $table): void {
            $table->double('audio_duration')->nullable()->after('duration');
        });
    }

    public function down(): void
    {
        Schema::table('sermons', function (Blueprint $table): void {
            $table->dropColumn('audio_duration');
        });
    }
};
