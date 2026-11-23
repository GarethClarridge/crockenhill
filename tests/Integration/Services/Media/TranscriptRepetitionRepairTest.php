<?php

declare(strict_types=1);

namespace Tests\Integration\Services\Media;

use App\Contracts\ServiceTranscriptionInterface;
use App\Data\ChurchServiceTranscript;
use App\Models\MediaProcessingLog;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Media\Audio\ServiceAudioWindowExtractor;
use App\Services\Media\Audio\TranscriptRepetitionRepair;
use App\Support\ServiceArtifactDisk;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * A3 sample, 2026-11-23: run 1197's transcript holds "And the Lord is born in human form," once a
 * second for 30 s where the operator heard an introduction to the reading, and 1323's "Oh, for grace
 * to trust him" ×18 sits over the start of the closing prayer. The screen had flagged both; nothing
 * in the pipeline repaired them, so detection read the loop as the words spoken there (§14.5c L1).
 */
class TranscriptRepetitionRepairTest extends TestCase
{
    use DatabaseTransactions;

    private const LOOP_START = 100.0;

    private const LOOP_END = 122.0;

    #[Test]
    public function a_looping_stretch_is_decoded_again_from_the_recorded_audio_and_replaces_the_loop(): void
    {
        $log = $this->serviceRun($this->loopingCues());
        $windows = $this->decodes(static fn (float $from): ChurchServiceTranscript => ChurchServiceTranscript::fromCues([
            ['start' => self::LOOP_START + 2.0 - $from, 'end' => self::LOOP_START + 9.0 - $from, 'text' => 'Our reading this morning is from Matthew chapter two.'],
            ['start' => self::LOOP_START + 10.0 - $from, 'end' => self::LOOP_START + 18.0 - $from, 'text' => 'It tells of the wise men who came to worship the child.'],
        ], 82.0, ChurchServiceTranscript::SOURCE_LOCAL_WHISPER));

        $outcome = app(TranscriptRepetitionRepair::class)->repair($log);

        $this->assertSame(['blocks' => 1, 'recovered' => 1, 'unavailable' => 0, 'still_looping' => 0], $outcome);
        $this->assertCount(1, $windows->calls);
        $this->assertLessThanOrEqual(self::LOOP_START, $windows->calls[0][0]);
        $this->assertGreaterThanOrEqual(self::LOOP_END, $windows->calls[0][1]);

        $log->refresh();
        $this->assertStringContainsString(TranscriptRepetitionRepair::ARTIFACT_KIND, (string) $log->serviceTranscriptPath());
        $texts = array_column($this->transcript($log)->cues, 'text');
        $this->assertNotContains('And the Lord is born in human form,', $texts);
        $this->assertContains('Our reading this morning is from Matthew chapter two.', $texts);
        $this->assertContains('Earlier words spoken at an ordinary pace before the loop.', $texts);
        $this->assertSame([], $log->recordedTranscriptSuspectBlocks());
        $this->assertSame(1, $log->processing_metadata->raw[TranscriptRepetitionRepair::METADATA_KEY][0]['recovered']);
    }

    #[Test]
    public function a_transcript_with_no_loop_is_not_decoded_or_rewritten(): void
    {
        $log = $this->serviceRun([
            ['start' => 0.0, 'end' => 9.0, 'text' => 'Earlier words spoken at an ordinary pace before the loop.'],
            ['start' => 10.0, 'end' => 19.0, 'text' => 'And more words that a person plainly said once only.'],
        ]);
        $path = $log->serviceTranscriptPath();
        $this->mock(ServiceTranscriptionInterface::class, fn (MockInterface $mock) => $mock->shouldNotReceive('transcribeService'));

        $this->assertSame(['blocks' => 0, 'recovered' => 0, 'unavailable' => 0, 'still_looping' => 0], app(TranscriptRepetitionRepair::class)->repair($log));
        $this->assertSame($path, $log->fresh()->serviceTranscriptPath());
    }

    /**
     * A retry that hears nothing still proves the loop's text was not spoken there: the loop is
     * removed and its span banked unobservable (D23), so the next detection does not decode it again.
     */
    #[Test]
    public function a_retry_that_hears_nothing_removes_the_loop_and_banks_the_span_unobservable(): void
    {
        $log = $this->serviceRun($this->loopingCues());
        $this->decodes(static fn (): ChurchServiceTranscript => ChurchServiceTranscript::fromCues([], 82.0, ChurchServiceTranscript::SOURCE_LOCAL_WHISPER));

        app(TranscriptRepetitionRepair::class)->repair($log);

        $transcript = $this->transcript($log->refresh());
        $this->assertNotContains('And the Lord is born in human form,', array_column($transcript->cues, 'text'));
        $this->assertSame(['repetition_retry_empty'], array_column($transcript->unobservableWindows, 'reason'));
    }

    /** A decode that could not be made changes nothing: the loop stays known bad, and is recorded. */
    #[Test]
    public function an_unavailable_decode_leaves_the_transcript_and_records_the_attempt(): void
    {
        $log = $this->serviceRun($this->loopingCues());
        $path = $log->serviceTranscriptPath();
        $this->decodes(static fn (): ChurchServiceTranscript => throw new RuntimeException('whisper-server unreachable'));

        $outcome = app(TranscriptRepetitionRepair::class)->repair($log);

        $this->assertSame(['blocks' => 1, 'recovered' => 0, 'unavailable' => 1, 'still_looping' => 0], $outcome);
        $log->refresh();
        $this->assertSame($path, $log->serviceTranscriptPath());
        $this->assertSame(1, $log->processing_metadata->raw[TranscriptRepetitionRepair::METADATA_KEY][0]['unavailable']);
    }

    #[Test]
    public function a_run_with_no_recorded_audio_is_left_alone(): void
    {
        $log = $this->serviceRun($this->loopingCues(), withAudio: false);
        $path = $log->serviceTranscriptPath();
        $this->mock(ServiceTranscriptionInterface::class, fn (MockInterface $mock) => $mock->shouldNotReceive('transcribeService'));

        $this->assertSame(['blocks' => 1, 'recovered' => 0, 'unavailable' => 1, 'still_looping' => 0], app(TranscriptRepetitionRepair::class)->repair($log));
        $this->assertSame($path, $log->fresh()->serviceTranscriptPath());
    }

    /** @return list<array{start: float, end: float, text: string}> */
    private function loopingCues(): array
    {
        return [
            ['start' => 0.0, 'end' => 9.0, 'text' => 'Earlier words spoken at an ordinary pace before the loop.'],
            ...array_map(static fn (int $i): array => ['start' => self::LOOP_START + $i, 'end' => self::LOOP_START + $i + 1.0, 'text' => 'And the Lord is born in human form,'], range(0, (int) (self::LOOP_END - self::LOOP_START) - 1)),
            ['start' => 150.0, 'end' => 158.0, 'text' => 'After Jesus was born in Bethlehem in Judea, during the time of King Herod,'],
        ];
    }

    /** @param list<array{start: float, end: float, text: string}> $cues */
    private function serviceRun(array $cues, bool $withAudio = true): MediaProcessingLog
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $log = MediaProcessingLog::factory()->livestream()->processing()->create(['duration' => 400]);
        $log->putServiceTranscriptPath('service-transcripts/run.normalized.json');
        Storage::disk('local')->put('service-transcripts/run.normalized.json', json_encode(ChurchServiceTranscript::fromCues($cues, 400, ChurchServiceTranscript::SOURCE_LOCAL_WHISPER)->toArray(), JSON_THROW_ON_ERROR));

        if ($withAudio) {
            Storage::disk('local')->put('service-audio/run.mp3', 'audio');
            $log->writeProcessingMetadata(static function (array $metadata): array {
                $metadata[ServiceArtifactStorage::METADATA_KEY][] = ['kind' => 'audio', 'disk' => 'local', 'path' => 'service-audio/run.mp3', 'recorded_at' => now()->toIso8601String()];

                return $metadata;
            });
        }

        return $log->fresh();
    }

    /**
     * Every window extracted is recorded on the returned object; the decode answers from `$retry`,
     * given the window's start in service time.
     *
     * @param  \Closure(float): ChurchServiceTranscript  $retry
     */
    private function decodes(\Closure $retry): object
    {
        $windows = new class
        {
            /** @var list<array{0: float, 1: float}> */
            public array $calls = [];
        };
        $this->mock(ServiceAudioWindowExtractor::class, function (MockInterface $mock) use ($windows): void {
            $mock->shouldReceive('extract')->andReturnUsing(static function (string $audio, float $from, float $to) use ($windows): string {
                $windows->calls[] = [$from, $to];

                return "temp/clip-{$from}.mp3";
            });
            $mock->shouldReceive('delete');
        });
        $this->mock(ServiceTranscriptionInterface::class, function (MockInterface $mock) use ($retry): void {
            $mock->shouldReceive('transcribeService')->andReturnUsing(static function (string $clip) use ($retry): ChurchServiceTranscript {
                return $retry((float) substr($clip, strlen('temp/clip-'), -strlen('.mp3')));
            });
        });

        return $windows;
    }

    private function transcript(MediaProcessingLog $log): ChurchServiceTranscript
    {
        $path = (string) $log->serviceTranscriptPath();

        return ChurchServiceTranscript::fromArray(json_decode((string) Storage::disk(ServiceArtifactDisk::for($path))->get($path), true));
    }
}
