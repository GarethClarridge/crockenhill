<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\TalkType;
use App\Models\Sermon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Review finding 15 (2026-11-23): exact silence was the only way a sermon's record was kept without a recording. A
 * confirmed missing or unusable recording now has one operator path, which names the surviving sermon and checks the
 * evidence against the sermon's own file before anything is withdrawn (R2).
 */
class RecordSermonWithoutRecordingCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config(['media-processing.storage.sermon_disk' => 'public']);
    }

    #[Test]
    public function a_sermon_whose_file_is_gone_keeps_its_record(): void
    {
        $sermon = $this->sermon('sermons/audio/2007/05/gone.mp3');

        $this->artisan('sermons:record-without-recording', ['sermon' => $sermon->id, 'reason' => 'missing_file', '--evidence' => 'Not on Spaces or the backup drive'])
            ->assertSuccessful();

        $sermon->refresh();
        $this->assertTrue($sermon->hasNoRecording());
        $this->assertNull($sermon->audio_file_path);
        $this->assertSame('missing_file', $sermon->recording_metadata['no_recording']['reason']);
        $this->assertSame('sermons/audio/2007/05/gone.mp3', $sermon->recording_metadata['no_recording']['previous_audio_file_path']);
        $this->assertSame('Not on Spaces or the backup drive', $sermon->recording_metadata['no_recording']['confirmed']['evidence']);
        $this->assertSame('file_absent', $sermon->recording_metadata['no_recording']['confirmed']['checked']);
    }

    #[Test]
    public function a_file_that_is_there_is_never_called_missing(): void
    {
        $sermon = $this->sermon('sermons/audio/2007/05/here.mp3');
        Storage::disk('public')->put('sermons/audio/2007/05/here.mp3', 'a playable recording');

        foreach (['missing_file', 'never_recorded'] as $reason) {
            $this->artisan('sermons:record-without-recording', ['sermon' => $sermon->id, 'reason' => $reason, '--evidence' => 'checked'])
                ->expectsOutputToContain('playable')
                ->assertFailed();
        }

        $this->assertFalse($sermon->fresh()->hasNoRecording());
        $this->assertSame('sermons/audio/2007/05/here.mp3', $sermon->fresh()->audio_file_path);
    }

    #[Test]
    public function an_unusable_recording_is_withdrawn_only_for_the_bytes_the_operator_judged(): void
    {
        $sermon = $this->sermon('sermons/audio/2007/05/hiss.mp3');
        Storage::disk('public')->put('sermons/audio/2007/05/hiss.mp3', 'forty minutes of hiss');

        $this->artisan('sermons:record-without-recording', ['sermon' => $sermon->id, 'reason' => 'unintelligible_noise', '--evidence' => 'listened',
            '--judged-sha256' => hash('sha256', 'a different file')])->expectsOutputToContain('not the file you judged')->assertFailed();
        $this->artisan('sermons:record-without-recording', ['sermon' => $sermon->id, 'reason' => 'unintelligible_noise', '--evidence' => 'listened'])
            ->assertFailed();
        $this->assertFalse($sermon->fresh()->hasNoRecording());

        $this->artisan('sermons:record-without-recording', ['sermon' => $sermon->id, 'reason' => 'unintelligible_noise', '--evidence' => 'listened',
            '--judged-sha256' => hash('sha256', 'forty minutes of hiss')])->assertSuccessful();

        $sermon->refresh();
        $this->assertTrue($sermon->hasNoRecording());
        $this->assertSame('sha256_match', $sermon->recording_metadata['no_recording']['confirmed']['checked']);
        $this->assertSame(hash('sha256', 'forty minutes of hiss'), $sermon->recording_metadata['no_recording']['confirmed']['judged_sha256']);
    }

    #[Test]
    public function the_command_names_the_survivor_on_a_paired_tape(): void
    {
        $absorbed = $this->sermon(null);
        $survivor = $this->sermon(null);

        $this->artisan('sermons:record-without-recording', ['sermon' => $survivor->id, 'reason' => 'never_recorded', '--evidence' => 'no tape in the archive'])
            ->assertSuccessful();

        $this->assertTrue($survivor->fresh()->hasNoRecording());
        $this->assertFalse($absorbed->fresh()->hasNoRecording());
    }

    #[Test]
    public function exact_silence_and_unknown_reasons_and_missing_evidence_are_refused(): void
    {
        $sermon = $this->sermon(null);

        $this->artisan('sermons:record-without-recording', ['sermon' => $sermon->id, 'reason' => 'exact_silence', '--evidence' => 'x'])->assertFailed();
        $this->artisan('sermons:record-without-recording', ['sermon' => $sermon->id, 'reason' => 'lost', '--evidence' => 'x'])->assertFailed();
        $this->artisan('sermons:record-without-recording', ['sermon' => $sermon->id, 'reason' => 'never_recorded'])->assertFailed();
        $this->artisan('sermons:record-without-recording', ['sermon' => 999999, 'reason' => 'never_recorded', '--evidence' => 'x'])->assertFailed();

        $this->assertFalse($sermon->fresh()->hasNoRecording());
    }

    private function sermon(?string $audio): Sermon
    {
        return Sermon::factory()->create([
            'date' => '2007-05-06', 'service' => SermonService::Morning, 'content_type' => TalkType::Sermon,
            'audio_file_path' => $audio, 'asset_disk' => 'public', 'publication_state' => SermonPublicationState::Published,
        ]);
    }
}
