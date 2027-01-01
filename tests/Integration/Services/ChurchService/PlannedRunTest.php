<?php

declare(strict_types=1);

namespace Tests\Integration\Services\ChurchService;

use App\Actions\HoldSectionForContentReview;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdgeDecodeWindow;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\Media\Audio\RecordingTailAssessment;
use App\Services\Media\Audio\ServiceArtifactStorage;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\DriftedWordTimings;
use Tests\Support\PlannedRun;
use Tests\Support\RuledEndingPlanSnapshots;
use Tests\Support\RuledEndingsTestCase;

/** The archive capture's record of one recording, on a captured service whose every plan is already pinned. */
class PlannedRunTest extends RuledEndingsTestCase
{
    private const string CAPTURE = 'run-985-2026-10-25';

    /** Were the capture to replace a rule, it would part from the snapshots here. */
    #[Test]
    public function it_records_the_plans_the_snapshots_pin_and_names_the_one_that_is_missing_words(): void
    {
        $pinned = RuledEndingPlanSnapshots::read(self::CAPTURE);
        $outputs = $this->recorded($this->service())['outputs'];

        $this->assertEqualsCanonicalizing(array_keys($pinned), array_keys($outputs));

        foreach ($pinned as $key => $plan) {
            if (isset($plan['refused'])) {
                $this->assertSame(['missing_evidence', $plan['refused']], [$outputs[$key]['outcome'], $outputs[$key]['reason']]);
                $this->assertArrayNotHasKey('final', $outputs[$key]);
                $this->assertNotSame([], $outputs[$key]['unread']);

                continue;
            }

            $this->assertSame([], RuledEndingPlanSnapshots::differences($plan, $outputs[$key]['plan']), $key);
            $this->assertNotSame([], $outputs[$key]['final']['segments']);
        }
    }

    #[Test]
    public function the_same_recording_is_recorded_the_same_twice(): void
    {
        $log = $this->service();

        $this->assertSame($this->recorded($log), $this->recorded($log));
    }

    /** A drifted capture moves the word timings the rules read and leaves the saved ones as they were (#1546). */
    #[Test]
    public function moving_the_word_timings_moves_the_cuts_and_changes_nothing_saved(): void
    {
        $log = $this->service();
        $before = $this->recorded($log);
        $this->app->bind(OutputEdgeWordTimings::class, fn (): DriftedWordTimings => new DriftedWordTimings($this->app->make(OutputEdgeDecodeWindow::class), 'late', 0.1));
        $this->app->forgetScopedInstances();
        $late = $this->recorded($log);
        $this->app->bind(OutputEdgeWordTimings::class, OutputEdgeWordTimings::class);
        $this->app->forgetScopedInstances();

        $heard = static fn (array $record): array => array_map(static fn (array $output): array => array_column(array_filter(
            array_column($output['plan']['cue_edge_widening'] ?? $output['plan']['metadata']['cue_edge_widening'] ?? [], 'word_after')), 'start'), $record['outputs']);
        $moves = [];
        foreach ($heard($before) as $key => $times) {
            foreach (array_intersect_key($times, $heard($late)[$key]) as $edge => $time) {
                $moves[] = round($heard($late)[$key][$edge] - $time, 3);
            }
        }
        $this->assertContains(0.1, $moves, json_encode($moves, JSON_THROW_ON_ERROR));
        $this->assertSame($before, $this->recorded($log));
    }

    /** Most historic recordings keep their source's hash in the approved manifest and leave the column empty. */
    #[Test]
    public function the_source_is_named_from_whichever_record_the_run_kept(): void
    {
        $log = $this->service();
        $log->update(['file_hash' => null, 'processing_metadata' => [...$log->processing_metadata->toArray(),
            'historic_import' => ['concatenation' => 'none', 'sources' => [['sha256' => str_repeat('a', 64)]]]]]);

        $this->assertSame(str_repeat('a', 64), $this->recorded($log)['source_sha256']);
    }

    /** #1523 and #1524: a rule that reads less than it wanted leaves a plan that looks whole. */
    #[Test]
    public function words_a_finished_plan_went_without_are_recorded_beside_it(): void
    {
        $log = $this->service();
        $before = $this->recorded($log);

        $this->withoutPauseBoundedWords($log);
        $after = $this->recorded($log);

        $silent = array_filter($after['outputs'], static fn (array $output, string $key): bool => in_array($output['outcome'], ['ready', 'held'], true)
            && count($output['unread']) > count($before['outputs'][$key]['unread']), ARRAY_FILTER_USE_BOTH);
        $this->assertNotSame([], $silent);
        $this->assertGreaterThan(count($before['would_gather']), count($after['would_gather']));
    }

    #[Test]
    public function a_section_waiting_for_review_is_kept_apart_from_what_the_planner_decided(): void
    {
        $log = $this->service();
        $talk = $log->serviceSections()->where('section_type', ServiceSectionType::ShortTalk)->firstOrFail();
        $before = $this->recorded($log)['outputs']['section:'.$talk->id];
        $talk->update(['needs_manual_review' => ! $talk->needs_manual_review]);

        $after = $this->recorded($log)['outputs']['section:'.$talk->id];

        $this->assertNotSame($before['waiting'], $after['waiting']);
        $this->assertSame([$before['outcome'], $before['final']], [$after['outcome'], $after['final']]);
    }

    #[Test]
    public function a_held_sermon_and_a_service_with_none_say_so(): void
    {
        $log = $this->service();
        $sermon = $log->serviceSections()->where('section_type', ServiceSectionType::Sermon)->firstOrFail();
        $sermon->update(['metadata' => [...$sermon->metadata->toArray(), 'review_flags' => [HoldSectionForContentReview::FLAG]]]);

        $held = $this->recorded($log)['outputs']['sermon'];
        $this->assertSame('held', $held['outcome']);
        $this->assertStringContainsString('content_held', $held['reason']);
        $this->assertNotSame([], $held['final']['segments']);

        $sermon->update(['section_type' => ServiceSectionType::Other]);
        $none = $this->recorded($log)['outputs']['sermon'];
        $this->assertSame(['empty', 'no_sermon_section'], [$none['outcome'], $none['reason']]);
    }

    /** An ending can come to need review with every cut where it was. */
    #[Test]
    public function how_the_recordings_end_is_judged_is_recorded_beside_an_unmoved_sermon(): void
    {
        $log = $this->service();
        $judged = [];

        foreach (['complete_padded', 'ambiguous_ending'] as $decision) {
            $this->mock(RecordingTailAssessment::class, static fn (MockInterface $mock) => $mock->shouldReceive('assess')
                ->andReturn(['decision' => $decision, 'partial_recording' => null, 'trim_to_seconds' => null]));
            $judged[] = $this->recorded($log)['outputs']['sermon'];
        }

        $this->assertSame(['complete_padded', 'ambiguous_ending'], array_map(static fn (array $sermon): string => $sermon['ending']['decision'], $judged));
        $this->assertSame($judged[0]['final'], $judged[1]['final']);
    }

    /**
     * The trims before extraction save what they measured; capture-archive.php refuses those saves.
     *
     * @return array<string, mixed>
     */
    private function recorded(MediaProcessingLog $log): array
    {
        $log->getConnection()->beginTransaction();

        try {
            return PlannedRun::record($log->fresh());
        } finally {
            $log->getConnection()->rollBack();
        }
    }

    private function service(): MediaProcessingLog
    {
        return $this->prepareCapture(json_decode((string) gzdecode((string) file_get_contents(dirname(__DIR__, 3).'/Fixtures/RuledEndings/'.self::CAPTURE.'.json.gz')), true, flags: JSON_THROW_ON_ERROR));
    }

    /** Lose the decodes bounded by pauses. An edge then falls back on its wide decode, without which it is refused. */
    private function withoutPauseBoundedWords(MediaProcessingLog $log): void
    {
        foreach (ServiceArtifactStorage::recordedFor($log) as $entry) {
            $identity = json_decode((string) Storage::disk($entry['disk'])->get($entry['path']), true)['identity'] ?? null;

            if (isset($identity['start'], $identity['end'], $identity['window_rule'])) {
                Storage::disk($entry['disk'])->delete($entry['path']);
            }
        }
    }
}
