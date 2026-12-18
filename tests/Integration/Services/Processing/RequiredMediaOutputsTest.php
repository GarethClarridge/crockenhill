<?php

declare(strict_types=1);

namespace Tests\Integration\Services\Processing;

use App\Data\SourceMediaCapabilities;
use App\Enums\MediaOutputKind;
use App\Enums\ProcessingIntent;
use App\Models\MediaProcessingLog;
use App\Services\Processing\RequiredMediaOutputs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RequiredMediaOutputsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function runs_recorded_before_intents_resolve_from_their_medium(): void
    {
        $this->assertSame(ProcessingIntent::WholeService, MediaProcessingLog::factory()->livestream()->create()->resolvedProcessingIntent());
        $this->assertSame(ProcessingIntent::Sermon, MediaProcessingLog::factory()->audio()->create()->resolvedProcessingIntent());
        $this->assertSame(ProcessingIntent::Sermon, MediaProcessingLog::factory()->video()->create()->resolvedProcessingIntent());
    }

    #[Test]
    public function an_audio_upload_submitted_as_a_whole_service_is_a_whole_service_run(): void
    {
        $run = MediaProcessingLog::factory()->audio()->create(['processing_intent' => ProcessingIntent::WholeService]);

        $this->assertTrue($run->fresh()->isWholeServiceRun());
        $this->assertSame(MediaOutputKind::Audio, app(RequiredMediaOutputs::class)->mainOutputKind($run));
    }

    #[Test]
    public function a_video_run_without_probed_capabilities_keeps_its_video(): void
    {
        $outputs = app(RequiredMediaOutputs::class);

        $this->assertSame(MediaOutputKind::Video, $outputs->mainOutputKind(MediaProcessingLog::factory()->livestream()->create()));
        $this->assertTrue($outputs->requiresVideoThumbnail(MediaProcessingLog::factory()->video()->create()));
    }

    #[Test]
    public function a_source_whose_only_picture_is_cover_art_is_cut_as_audio(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();
        $run->putSourceCapabilities($this->capabilities(SourceMediaCapabilities::PICTURE_ATTACHED_ONLY));

        $outputs = app(RequiredMediaOutputs::class);

        $this->assertSame(MediaOutputKind::Audio, $outputs->mainOutputKind($run->fresh()));
        $this->assertFalse($outputs->requiresMainVideo($run->fresh()));
        $this->assertFalse($outputs->requiresVideoThumbnail($run->fresh()));
    }

    #[Test]
    public function a_probed_moving_picture_is_cut_as_video(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();
        $run->putSourceCapabilities($this->capabilities(SourceMediaCapabilities::PICTURE_MOVING));

        $this->assertSame(MediaOutputKind::Video, app(RequiredMediaOutputs::class)->mainOutputKind($run->fresh()));
    }

    #[Test]
    public function a_probed_source_with_no_audio_has_nothing_to_cut(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();
        $run->putSourceCapabilities($this->capabilities(SourceMediaCapabilities::PICTURE_MOVING, hasAudio: false));

        $this->expectException(LogicException::class);

        app(RequiredMediaOutputs::class)->mainOutputKind($run->fresh());
    }

    #[Test]
    public function recording_capabilities_keeps_the_rest_of_the_metadata(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create(['processing_metadata' => ['trim_requested' => true]]);
        $run->putSourceCapabilities($this->capabilities(SourceMediaCapabilities::PICTURE_ABSENT));

        $fresh = $run->fresh();

        $this->assertTrue($fresh->processing_metadata->trimRequested);
        $this->assertSame(SourceMediaCapabilities::PICTURE_ABSENT, $fresh->sourceCapabilities()?->picture);
    }

    private function capabilities(string $picture, bool $hasAudio = true): SourceMediaCapabilities
    {
        return new SourceMediaCapabilities(
            hasAudio: $hasAudio,
            audioStreamIndex: $hasAudio ? 0 : null,
            audioCodec: $hasAudio ? 'mp3' : null,
            audioSampleRate: $hasAudio ? 44100 : null,
            audioChannels: $hasAudio ? 2 : null,
            picture: $picture,
            pictureStreamIndex: $picture === SourceMediaCapabilities::PICTURE_ABSENT ? null : 1,
            pictureCodec: $picture === SourceMediaCapabilities::PICTURE_ABSENT ? null : 'png',
            durationSeconds: 2700.0,
        );
    }
}
