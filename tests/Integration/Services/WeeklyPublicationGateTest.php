<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Actions\ApplySpeakerNaming;
use App\Data\SpeakerNamingVerdict;
use App\Enums\PreacherSource;
use App\Enums\SermonPublicationState;
use App\Jobs\PublishWeeklySermon;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\User;
use App\Services\Sermon\SermonExposurePolicy;
use App\Services\Sermon\SuspectRecordingHold;
use App\Services\Sermon\WeeklyPublicationGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Register G18: a weekly sermon is created unpublished and published at the end of its chain only
 * when no check holds it.
 */
class WeeklyPublicationGateTest extends TestCase
{
    use RefreshDatabase;

    private WeeklyPublicationGate $gate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gate = $this->app->make(WeeklyPublicationGate::class);
    }

    #[Test]
    public function the_last_step_publishes_a_sermon_nothing_holds(): void
    {
        [$run, $sermon] = $this->awaitingRun();

        $this->handleJob(new PublishWeeklySermon($run), $this->gate);

        $sermon->refresh();
        $this->assertSame(SermonPublicationState::Published, $sermon->publication_state);
        $this->assertSame(WeeklyPublicationGate::PUBLISHED, $sermon->recording_metadata[WeeklyPublicationGate::KEY]['state']);
        $this->assertSame('pipeline', $sermon->recording_metadata[WeeklyPublicationGate::KEY]['published_by']);
    }

    #[Test]
    public function a_wrong_recording_hold_leaves_the_sermon_for_the_operator(): void
    {
        [$run, $sermon] = $this->awaitingRun();
        app(SuspectRecordingHold::class)->raise($sermon, 'shared_audio', ['key' => 'pair-1-2']);

        $this->handleJob(new PublishWeeklySermon($run), $this->gate);

        $sermon->refresh();
        $this->assertSame(SermonPublicationState::Quarantined, $sermon->publication_state);
        $gate = $sermon->recording_metadata[WeeklyPublicationGate::KEY];
        $this->assertSame(WeeklyPublicationGate::HELD, $gate['state']);
        $this->assertStringContainsString('shared_audio', $gate['holds'][0]);
        $this->assertTrue($this->gate->awaits($sermon));
    }

    /** #1505: a retry can bring a run whose service held no sermon to this step. */
    #[Test]
    public function a_sermon_left_by_an_earlier_pass_is_not_published_for_a_service_that_held_none(): void
    {
        [$run, $sermon] = $this->awaitingRun();
        $run->update(['processing_metadata' => ['service_structure' => [
            'sections' => [],
            'sermon_absence' => ['occasion' => 'carol_service', 'explanation' => 'Carols by candlelight.'],
        ]]]);

        $this->handleJob(new PublishWeeklySermon($run), $this->gate);

        $this->assertSame(SermonPublicationState::Quarantined, $sermon->refresh()->publication_state);
        $this->assertTrue($this->gate->awaits($sermon));
    }

    #[Test]
    public function a_review_flag_alone_does_not_hold_publication(): void
    {
        [$run, $sermon] = $this->awaitingRun();
        $sermon->forceFill(['needs_preacher_review' => true])->save();

        $this->handleJob(new PublishWeeklySermon($run), $this->gate);

        $this->assertSame(SermonPublicationState::Published, $sermon->refresh()->publication_state);
    }

    #[Test]
    public function the_operator_publishes_a_held_sermon_once_its_hold_is_reviewed(): void
    {
        [$run, $sermon] = $this->awaitingRun();
        app(SuspectRecordingHold::class)->raise($sermon, 'shared_audio', ['key' => 'pair-1-2']);
        $this->handleJob(new PublishWeeklySermon($run), $this->gate);
        $operator = User::factory()->create();

        $refused = $this->gate->publishAfterReview($sermon->refresh(), $operator->id);

        $this->assertNotSame([], $refused);
        $this->assertSame(SermonPublicationState::Quarantined, $sermon->refresh()->publication_state);

        $hold = app(SuspectRecordingHold::class);
        $hold->acknowledge($sermon, $operator->id, $hold->evidence($sermon));

        $this->assertSame([], $this->gate->publishAfterReview($sermon->refresh(), $operator->id));
        $sermon->refresh();
        $this->assertSame(SermonPublicationState::Published, $sermon->publication_state);
        $this->assertSame('operator', $sermon->recording_metadata[WeeklyPublicationGate::KEY]['published_by']);
        $this->assertSame($operator->id, $sermon->recording_metadata[WeeklyPublicationGate::KEY]['published_by_user_id']);
    }

    #[Test]
    public function an_operator_cannot_acknowledge_new_recording_evidence_from_a_stale_page(): void
    {
        [, $sermon] = $this->awaitingRun();
        $hold = app(SuspectRecordingHold::class);
        $hold->raise($sermon, 'shared_audio', ['key' => 'original-match']);
        $reviewed = $hold->evidence($sermon);
        $hold->raise($sermon, 'shared_audio', ['key' => 'replacement-match']);

        $this->assertFalse($hold->acknowledge($sermon, User::factory()->create()->id, $reviewed));
        $this->assertSame(['shared_audio'], $hold->unreviewedChecks($sermon->fresh()));
    }

    #[Test]
    public function automatic_naming_cannot_acknowledge_a_recording_hold(): void
    {
        [$run, $sermon] = $this->awaitingRun(['preacher_source' => PreacherSource::Default]);
        $preacher = Preacher::factory()->create();
        app(SuspectRecordingHold::class)->raise($sermon, 'shared_audio', ['key' => 'pair-1-2']);

        app(ApplySpeakerNaming::class)->name($sermon, new SpeakerNamingVerdict(
            'named', $preacher->id, 'voice', 'Voice matched',
        ));
        $this->handleJob(new PublishWeeklySermon($run), $this->gate);

        $this->assertSame($preacher->id, $sermon->fresh()->preacher_id);
        $this->assertSame(SermonPublicationState::Quarantined, $sermon->fresh()->publication_state);
    }

    #[Test]
    public function it_never_publishes_a_sermon_it_did_not_hold(): void
    {
        $historic = Sermon::factory()->create(['publication_state' => SermonPublicationState::Quarantined]);
        $run = MediaProcessingLog::factory()->audio()->processing()->create(['sermon_id' => $historic->id]);

        $this->handleJob(new PublishWeeklySermon($run), $this->gate);

        $this->assertSame(SermonPublicationState::Quarantined, $historic->refresh()->publication_state);
        $this->assertFalse($this->gate->awaits($historic));
        $this->assertNotSame([], $this->gate->publishAfterReview($historic, User::factory()->create()->id));
        $this->assertSame(SermonPublicationState::Quarantined, $historic->refresh()->publication_state);
    }

    #[Test]
    public function a_sermon_awaiting_the_gate_still_gets_its_frame_thumbnail(): void
    {
        [, $sermon] = $this->awaitingRun(['video_file_path' => 'sermons/1/video.mp4']);
        $historic = Sermon::factory()->create([
            'publication_state' => SermonPublicationState::Quarantined,
            'video_file_path' => 'sermons/2/video.mp4',
        ]);
        $policy = app(SermonExposurePolicy::class);

        $this->assertTrue($policy->shouldGenerateVideoThumbnail($sermon));
        $this->assertFalse($policy->shouldExposeVideo($sermon));
        // P2: historic thumbnails stay deferred until release.
        $this->assertFalse($policy->shouldGenerateVideoThumbnail($historic));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{MediaProcessingLog, Sermon}
     */
    private function awaitingRun(array $attributes = []): array
    {
        $run = MediaProcessingLog::factory()->audio()->processing()->create();
        $sermon = Sermon::factory()->create([
            ...$attributes,
            ...$this->gate->withholdingAttributes($run),
        ]);
        $run->update(['sermon_id' => $sermon->id]);

        return [$run->refresh(), $sermon->refresh()];
    }
}
