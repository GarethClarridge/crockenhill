<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A section or song clip cut from a service recorded as sound only is an MP3 with no video.
     *
     * `service_sections.output_media_kind` says what the section is cut as; null is every existing
     * row and means video, as before. The publication media check is replaced so an approved audio
     * section needs its MP3 and no video, while a video section is held to exactly the old rule.
     *
     * `song_videos` keeps one file per clip in `video_file_path` (the custody, promotion and release
     * paths move that file whatever it holds); `media_kind` and `mime_type` say what it is, with
     * every existing row a video.
     *
     * Both branches coalesce the kind: in a CHECK, a comparison with NULL is unknown rather than
     * false, and an unknown result passes, so a bare `output_media_kind = 'audio'` would let a
     * legacy row with no video through.
     */
    public function up(): void
    {
        Schema::table('service_sections', function (Blueprint $table): void {
            $table->string('output_media_kind', 16)->nullable()->after('extracted_audio_path');
        });

        Schema::table('song_videos', function (Blueprint $table): void {
            $table->string('media_kind', 16)->default('video')->after('video_file_path');
            $table->string('mime_type', 64)->default('video/mp4')->after('media_kind');
        });

        if (DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE `service_sections` DROP CHECK `service_sections_publication_media_check`');
        DB::statement(<<<'SQL'
            ALTER TABLE `service_sections` ADD CONSTRAINT `service_sections_publication_media_check` CHECK (
                (`publication_status` in ('not_applicable','pending_approval','rejected'))
                or (
                    `publication_status` in ('approved','published') and `extracted_at` is not null
                    and (
                        (coalesce(`output_media_kind`, 'video') = 'video' and `extracted_video_path` is not null
                            and (`section_type` = 'song' or `extracted_audio_path` is not null))
                        or (coalesce(`output_media_kind`, 'video') = 'audio' and `extracted_audio_path` is not null and `extracted_video_path` is null)
                    )
                )
            )
            SQL);
        DB::statement(<<<'SQL'
            ALTER TABLE `song_videos` ADD CONSTRAINT `song_videos_media_kind_check` CHECK (
                (`media_kind` = 'video' and `mime_type` = 'video/mp4')
                or (`media_kind` = 'audio' and `mime_type` = 'audio/mpeg')
            )
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `song_videos` DROP CHECK `song_videos_media_kind_check`');
            DB::statement('ALTER TABLE `service_sections` DROP CHECK `service_sections_publication_media_check`');
            DB::statement(<<<'SQL'
                ALTER TABLE `service_sections` ADD CONSTRAINT `service_sections_publication_media_check` CHECK (
                    ((`publication_status` in ('approved','published')) and (`extracted_video_path` is not null) and (`extracted_at` is not null)
                        and ((`section_type` = 'song') or (`extracted_audio_path` is not null)))
                    or (`publication_status` in ('not_applicable','pending_approval','rejected'))
                )
                SQL);
        }

        Schema::table('song_videos', function (Blueprint $table): void {
            $table->dropColumn(['media_kind', 'mime_type']);
        });

        Schema::table('service_sections', function (Blueprint $table): void {
            $table->dropColumn('output_media_kind');
        });
    }
};
