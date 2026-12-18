<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\MediaOutputKind;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Models\SongVideo;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The database's own media rules for a service recorded as sound only: an approved audio section
 * stands on its MP3 alone, a video section is held to exactly the old rule, and a song clip says
 * truthfully what its one file is.
 */
class AudioOnlyMediaConstraintTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_approved_audio_section_needs_its_mp3_and_no_video(): void
    {
        $song = $this->approved(ServiceSectionType::Song, MediaOutputKind::Audio, video: null, audio: 'sections/song.mp3');
        $talk = $this->approved(ServiceSectionType::ShortTalk, MediaOutputKind::Audio, video: null, audio: 'sections/talk.mp3');

        $this->assertSame(MediaOutputKind::Audio, $song->fresh()->output_media_kind);
        $this->assertSame(MediaOutputKind::Audio, $talk->fresh()->outputMediaKind());
    }

    #[Test]
    public function an_approved_audio_section_without_its_mp3_is_refused(): void
    {
        $this->expectException(QueryException::class);

        $this->approved(ServiceSectionType::Song, MediaOutputKind::Audio, video: null, audio: null);
    }

    #[Test]
    public function an_audio_section_carrying_a_video_is_refused(): void
    {
        $this->expectException(QueryException::class);

        $this->approved(ServiceSectionType::ShortTalk, MediaOutputKind::Audio, video: 'sections/talk.mp4', audio: 'sections/talk.mp3');
    }

    #[Test]
    public function a_section_with_no_recorded_kind_is_still_held_to_the_video_rule(): void
    {
        $this->approved(ServiceSectionType::Song, null, video: 'sections/song.mp4', audio: null);

        $this->expectException(QueryException::class);

        $this->approved(ServiceSectionType::ShortTalk, null, video: null, audio: 'sections/talk.mp3');
    }

    #[Test]
    public function a_song_clip_says_what_its_file_is(): void
    {
        $audio = SongVideo::factory()->create(['media_kind' => MediaOutputKind::Audio, 'mime_type' => 'audio/mpeg', 'video_file_path' => 'sermons/songs/1/2.mp3']);
        $legacy = SongVideo::factory()->create();

        $this->assertSame(MediaOutputKind::Audio, $audio->fresh()->media_kind);
        $this->assertSame(MediaOutputKind::Video, $legacy->fresh()->media_kind);
        $this->assertSame('video/mp4', $legacy->fresh()->mime_type);

        $this->expectException(QueryException::class);

        SongVideo::factory()->create(['media_kind' => MediaOutputKind::Audio, 'mime_type' => 'video/mp4']);
    }

    /**
     * Written straight to the table: the factory fills in candidate media for an approved section,
     * and these rows must reach the database exactly as given.
     */
    private function approved(ServiceSectionType $type, ?MediaOutputKind $kind, ?string $video, ?string $audio): ServiceSection
    {
        $section = ServiceSection::factory()->create(['section_type' => $type]);

        DB::table('service_sections')->where('id', $section->id)->update([
            'output_media_kind' => $kind?->value,
            'extracted_video_path' => $video,
            'extracted_audio_path' => $audio,
            'extracted_at' => now(),
            'publication_status' => ServiceSectionPublicationStatus::Approved->value,
        ]);

        return $section;
    }
}
