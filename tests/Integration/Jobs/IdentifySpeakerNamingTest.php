<?php

declare(strict_types=1);

namespace Tests\Integration\Jobs;

use App\Data\SpeakerEmbeddingResult;
use App\Enums\PreacherSource;
use App\Jobs\CleanupTemporaryFiles;
use App\Jobs\IdentifySpeaker;
use App\Jobs\TranscribeAudio;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\SpeakerEmbedding;
use App\Models\SpeakerNameExtraction;
use App\Models\SpeakerNameMention;
use App\Services\Preacher\EcapaSpeakerIdentificationService;
use App\Services\Processing\ProcessingRunFailureHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The weekly `IdentifySpeaker` job names a new recording with the same rule as `speakers:name`
 * (video plan §4.1f W12 step 5; register P9): it embeds the sermon's own audio, asks the rule,
 * and writes an automatic name only when the rule names the speaker.
 */
class IdentifySpeakerNamingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('staging');
        config([
            'media-processing.storage.sermon_disk' => 'staging',
            'media-processing.speaker_identification.enabled' => true,
            'media-processing.speaker_identification.min_duration' => 30,
        ]);
    }

    #[Test]
    public function it_names_a_common_speaker_by_voice_alone_as_an_automatic_name(): void
    {
        $brian = $this->commonSpeaker('Brian Hassler');
        [$sermon, $log] = $this->newRecording([0.99, 0.141]);

        $this->identify($log);

        $fresh = $sermon->fresh();
        $this->assertSame($brian->id, $fresh->preacher_id);
        $this->assertSame('Brian Hassler', $fresh->preacher);
        $this->assertSame(PreacherSource::SpeakerModel, $fresh->preacher_source);
        $this->assertFalse($fresh->needs_preacher_review);
        $this->assertSame('matched', $this->decision($log)['outcome']);
        $this->assertSame('voice', $this->decision($log)['naming']['basis']);
        $this->assertDatabaseHas('speaker_embeddings', ['sermon_id' => $sermon->id, 'status' => SpeakerEmbedding::STATUS_EMBEDDED]);
    }

    #[Test]
    public function a_written_name_for_this_service_that_the_voice_confirms_names_a_visitor(): void
    {
        $visitor = Preacher::factory()->create(['name' => 'Guy Visitor']);
        $this->confirmed($visitor, [1.0, 0.0], '2015-03-01');
        [$sermon, $log] = $this->newRecording([0.99, 0.141]);
        $this->mention($sermon, $visitor);

        $this->identify($log);

        $this->assertSame($visitor->id, $sermon->fresh()->preacher_id);
        $this->assertSame('text_and_voice', $this->decision($log)['naming']['basis']);
    }

    #[Test]
    public function a_recording_the_rule_cannot_name_keeps_its_name_and_goes_to_a_person(): void
    {
        $this->commonSpeaker('Brian Hassler');
        [$sermon, $log] = $this->newRecording([0.0, 1.0]);
        $sermon->update(['needs_preacher_review' => false]);

        $this->identify($log);

        $fresh = $sermon->fresh();
        $this->assertNull($fresh->preacher_id);
        $this->assertSame(PreacherSource::Default, $fresh->preacher_source);
        $this->assertTrue($fresh->needs_preacher_review);
        $this->assertSame('no_match', $this->decision($log)['outcome']);
    }

    #[Test]
    public function a_name_a_tag_or_a_person_gave_is_never_replaced_or_embedded(): void
    {
        $this->commonSpeaker('Brian Hassler');
        $mark = Preacher::factory()->create(['name' => 'Mark Drury']);
        [$sermon, $log] = $this->newRecording([0.99, 0.141]);
        $sermon->update(['preacher_id' => $mark->id, 'preacher' => 'Mark Drury', 'preacher_source' => PreacherSource::Manual->value]);

        $this->identify($log);

        $this->assertSame($mark->id, $sermon->fresh()->preacher_id);
        $this->assertSame('skipped_confirmed', $this->decision($log)['outcome']);
        $this->assertDatabaseMissing('speaker_embeddings', ['sermon_id' => $sermon->id]);
    }

    #[Test]
    public function a_sermon_with_no_audio_is_skipped_without_failing_the_chain(): void
    {
        [$sermon, $log] = $this->newRecording([0.99, 0.141]);
        Storage::disk('staging')->delete('sermons/audio/new.mp3');

        $this->identify($log);

        $this->assertNull($sermon->fresh()->preacher_id);
        $this->assertSame('skipped_no_audio', $this->decision($log)['outcome']);
    }

    /** An empty library can name nobody, so nothing is embedded and no sermon is flagged. */
    #[Test]
    public function an_empty_voice_library_skips_without_flagging_the_sermon(): void
    {
        [$sermon, $log] = $this->newRecording([0.99, 0.141]);
        $sermon->update(['needs_preacher_review' => false]);

        $this->identify($log);

        $this->assertFalse($sermon->fresh()->needs_preacher_review);
        $this->assertSame('skipped_no_library', $this->decision($log)['outcome']);
        $this->assertDatabaseMissing('speaker_embeddings', ['sermon_id' => $sermon->id]);
    }

    #[Test]
    public function the_feature_flag_turns_the_whole_job_off(): void
    {
        config(['media-processing.speaker_identification.enabled' => false]);
        $this->commonSpeaker('Brian Hassler');
        [$sermon, $log] = $this->newRecording([0.99, 0.141]);

        $this->identify($log);

        $this->assertNull($sermon->fresh()->preacher_id);
        $this->assertSame('skipped', $this->decision($log)['outcome']);
        $this->assertDatabaseMissing('speaker_embeddings', ['sermon_id' => $sermon->id]);
    }

    #[Test]
    public function a_confirmed_id3_name_is_skipped(): void
    {
        [$sermon, $log] = $this->newRecording([0.99, 0.141]);
        $sermon->update(['preacher_source' => PreacherSource::Id3->value]);

        $this->identify($log);

        $this->assertSame('skipped_id3', $this->decision($log)['outcome']);
        $this->assertDatabaseMissing('speaker_embeddings', ['sermon_id' => $sermon->id]);
    }

    #[Test]
    public function a_run_with_no_sermon_record_yet_is_skipped(): void
    {
        $log = MediaProcessingLog::factory()->audio()->pending()->create(['sermon_id' => null]);

        $this->identify($log);

        $this->assertSame('skipped', $this->decision($log)['outcome']);
    }

    #[Test]
    public function audio_too_short_to_identify_is_skipped(): void
    {
        [$sermon, $log] = $this->newRecording([0.99, 0.141]);
        $sermon->update(['duration' => 20.0]);

        $this->identify($log);

        $this->assertSame('skipped_short', $this->decision($log)['outcome']);
        $this->assertDatabaseMissing('speaker_embeddings', ['sermon_id' => $sermon->id]);
    }

    #[Test]
    public function a_name_confirmed_while_the_job_ran_is_not_overwritten(): void
    {
        $this->commonSpeaker('Brian Hassler');
        $mark = Preacher::factory()->create(['name' => 'Mark Drury']);
        [$sermon, $log] = $this->newRecording([0.99, 0.141]);

        $encoder = $this->createStub(EcapaSpeakerIdentificationService::class);
        $encoder->method('extractEmbedding')->willReturnCallback(function () use ($sermon, $mark): SpeakerEmbeddingResult {
            Sermon::query()->whereKey($sermon->id)->update(['preacher_id' => $mark->id, 'preacher' => 'Mark Drury', 'preacher_source' => PreacherSource::Manual->value]);

            return SpeakerEmbeddingResult::success([0.99, 0.141], 300.0, 5, 1.0);
        });
        $this->instance(EcapaSpeakerIdentificationService::class, $encoder);

        $this->identify($log);

        $this->assertSame($mark->id, $sermon->fresh()->preacher_id);
        $this->assertSame('stale', $this->decision($log)['outcome']);
    }

    #[Test]
    public function a_promoted_sermon_is_read_from_its_own_asset_disk(): void
    {
        Storage::fake('promoted');
        $this->commonSpeaker('Brian Hassler');
        [$sermon, $log] = $this->newRecording([0.99, 0.141]);
        Storage::disk('staging')->delete('sermons/audio/new.mp3');
        Storage::disk('promoted')->put('sermons/audio/new.mp3', 'audio');
        $sermon->update(['asset_disk' => 'promoted']);

        $this->identify($log);

        $this->assertSame('matched', $this->decision($log)['outcome']);
    }

    #[Test]
    public function a_deterministic_failure_is_recorded_and_never_blocks_the_chain(): void
    {
        $this->commonSpeaker('Brian Hassler');
        [$sermon, $log] = $this->newRecording([0.99, 0.141]);
        $this->encoderThrows(new \RuntimeException('Encoder unavailable'));

        $this->identify($log);

        $this->assertSame('error', $this->decision($log)['outcome']);
        $this->assertNotSame('failed', $log->fresh()->status->value ?? $log->fresh()->status);
    }

    #[Test]
    public function a_transient_network_failure_is_rethrown_so_the_queue_retries(): void
    {
        $this->commonSpeaker('Brian Hassler');
        $this->newRecording([0.99, 0.141]);
        $log = MediaProcessingLog::query()->latest('id')->firstOrFail();
        $this->encoderThrows(new ConnectionException('Connection timed out'));

        $this->expectException(ConnectionException::class);
        $this->identify($log);
    }

    #[Test]
    public function exhausted_retries_are_recorded_without_failing_the_run(): void
    {
        $log = MediaProcessingLog::factory()->audio()->pending()->create();

        (new IdentifySpeaker($log))->failed(new ConnectionException('All retries exhausted'));

        $this->assertSame('failed', $this->decision($log)['outcome']);
        $this->assertStringContainsString('All retries exhausted', $this->decision($log)['reason']);
        $this->assertNotSame('failed', $log->fresh()->status->value ?? $log->fresh()->status);
    }

    /** A server that stayed down for all three attempts used to stop the run with its sermon unfinished (#1506). */
    #[Test]
    public function a_naming_job_that_fails_for_good_lets_the_rest_of_the_run_carry_on(): void
    {
        Queue::fake();
        $log = MediaProcessingLog::factory()->audio()->processing()->create();
        $processingId = $log->processing_id;
        Bus::chain([new IdentifySpeaker($log), new TranscribeAudio($log), new CleanupTemporaryFiles($log)])
            ->onQueue('audio-processing')
            ->catch(static fn (\Throwable $exception) => app(ProcessingRunFailureHandler::class)->handle($processingId, $exception, 'audio'))
            ->dispatch();

        app(CallQueuedHandler::class)->failed(
            ['commandName' => IdentifySpeaker::class, 'command' => serialize(Queue::pushed(IdentifySpeaker::class)->sole())],
            new ConnectionException('All retries exhausted'),
            'naming-job',
        );

        $this->assertFalse($log->refresh()->isFailed());
        $this->assertSame('failed', $this->decision($log)['outcome']);
        $next = Queue::pushed(TranscribeAudio::class)->sole();
        $this->assertCount(1, $next->chained);
        $this->assertCount(1, $next->chainCatchCallbacks);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function encoderThrows(\Throwable $exception): void
    {
        $encoder = $this->createStub(EcapaSpeakerIdentificationService::class);
        $encoder->method('extractEmbedding')->willThrowException($exception);
        $this->instance(EcapaSpeakerIdentificationService::class, $encoder);
    }

    private function identify(MediaProcessingLog $log): void
    {
        dispatch_sync(new IdentifySpeaker($log));
    }

    /**
     * @return array<string, mixed>
     */
    private function decision(MediaProcessingLog $log): array
    {
        return $log->fresh()->processing_metadata['speaker_identification'];
    }

    /**
     * A speaker heard on ten confirmed recordings, so the voice alone may name them.
     */
    private function commonSpeaker(string $name): Preacher
    {
        $preacher = Preacher::factory()->create(['name' => $name]);

        foreach (range(1, 10) as $week) {
            $this->confirmed($preacher, [1.0, 0.0], sprintf('2015-03-%02d', $week));
        }

        return $preacher;
    }

    /**
     * @param  list<float>  $vector
     */
    private function confirmed(Preacher $preacher, array $vector, string $date): void
    {
        $sermon = Sermon::factory()->create([
            'date' => $date,
            'service' => 'morning',
            'preacher_id' => $preacher->id,
            'preacher' => $preacher->name,
            'preacher_source' => PreacherSource::Id3->value,
        ]);
        SpeakerEmbedding::factory()->create(['sermon_id' => $sermon->id, 'embedding' => $vector]);
    }

    /**
     * A new, unnamed recording whose audio the stubbed encoder embeds as `$vector`.
     *
     * @param  list<float>  $vector
     * @return array{0: Sermon, 1: MediaProcessingLog}
     */
    private function newRecording(array $vector): array
    {
        $encoder = $this->createStub(EcapaSpeakerIdentificationService::class);
        $encoder->method('extractEmbedding')->willReturn(SpeakerEmbeddingResult::success($vector, 300.0, 5, 1.0));
        $this->instance(EcapaSpeakerIdentificationService::class, $encoder);

        Storage::disk('staging')->put('sermons/audio/new.mp3', 'audio');
        $sermon = Sermon::factory()->create([
            'date' => '2026-11-22',
            'service' => 'morning',
            'preacher_id' => null,
            'preacher_source' => PreacherSource::Default->value,
            'duration' => 300.0,
            'audio_file_path' => 'sermons/audio/new.mp3',
            'asset_disk' => null,
        ]);
        $log = MediaProcessingLog::factory()->audio()->pending()->create(['sermon_id' => $sermon->id]);

        return [$sermon, $log];
    }

    private function mention(Sermon $sermon, Preacher $preacher): void
    {
        SpeakerNameMention::factory()->create([
            'speaker_name_extraction_id' => SpeakerNameExtraction::factory()->create(['superseded_at' => null])->id,
            'target_date' => $sermon->date->toDateString(),
            'target_service' => 'morning',
            'role' => 'preaching',
            'spoken_name' => $preacher->name,
            'resolution' => 'full_name',
            'preacher_id' => $preacher->id,
            'candidate_preacher_ids' => [$preacher->id],
        ]);
    }
}
