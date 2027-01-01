<?php

declare(strict_types=1);

namespace Tests\Integration\Services\ChurchService;

use App\Actions\HoldSectionForContentReview;
use App\Data\ChurchServiceTranscript;
use App\Data\ServiceSectionMetadata;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\OutputPasses\UnresolvedIntervals;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\ChurchService\PublicationPlanValidator;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\ChurchService\Structure\UntranscribedSpeechBeforeSection;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Media\Audio\UntranscribedSpeechRecovery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\BanksNoWordOutputEdges;
use Tests\TestCase;

/**
 * Operator, 2026-10-06: "Re-decode the F11 stretches; where they still have no words, include
 * them in both neighbours." Speech recovery could not decode is in neither section's words, so
 * no edge rule can place it; missing content is the defect and overlap between clips is not
 * (canary 10 ruling). The interval goes into both outputs whose sections border it, once.
 *
 * Operator, 2026-12-04 (1277 §3475): a song is exempt. Speech after or before a song belongs to the
 * item beside it (E24), and spoken words in a song are unacceptable; the neighbour still takes the
 * interval, so it is not lost where that item is published.
 */
class UnresolvedIntervalInBothOutputsTest extends TestCase
{
    use BanksNoWordOutputEdges;
    use DatabaseTransactions;

    #[Test]
    public function an_interval_recovery_left_without_words_is_in_the_neighbouring_output_but_not_the_song(): void
    {
        [$log, $song, $prayer] = $this->service();
        $plans = app(CueSafeExtractionPlan::class);

        $songPlan = $plans->forSection($song);
        $prayerPlan = $plans->forSection($prayer);

        $this->assertLessThanOrEqual(615.0, $songPlan['segments'][0]['end_time']);
        $this->assertNull(collect($songPlan['cue_edge_widening'])->firstWhere('reason', EdgeReason::UnresolvedInterval->value));
        $this->assertLessThanOrEqual(615.0, $prayerPlan['segments'][0]['start_time']);
        $audit = collect($prayerPlan['cue_edge_widening'])->firstWhere('reason', EdgeReason::UnresolvedInterval->value);
        $this->assertSame([615.0, 630.8], $audit['interval']);
        $this->assertSame($prayer->id, $audit['section_id']);
        $this->assertSame([['start' => 615.0, 'end' => 630.8, 'words' => 0]], $audit['recovery']);
        $this->assertSame([], app(PublicationPlanValidator::class)->validate($log, [$prayer], $prayerPlan['segments'], $prayerPlan['cue_edge_widening']));
    }

    /** Inside one composed output the interval is cut once: the spans either side of it merge. */
    #[Test]
    public function the_interval_occurs_once_in_a_composed_output(): void
    {
        [$log] = $this->service();

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, [['start_time' => 400.0, 'end_time' => 610.0], ['start_time' => 630.8, 'end_time' => 700.0]]);

        $this->assertCount(1, $plan['segments']);
        $this->assertSame(400.0, $plan['segments'][0]['start_time']);
        $this->assertSame(700.0, $plan['segments'][0]['end_time']);
    }

    /** An output not bordering the interval is unchanged. */
    #[Test]
    public function an_output_away_from_the_interval_is_not_widened(): void
    {
        [$log] = $this->service();

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, [['start_time' => 700.0, 'end_time' => 800.0]]);

        $this->assertSame([['start_time' => 700.0, 'end_time' => 800.0]], $plan['segments']);
    }

    /** The widened cut is validated after it widens: content held elsewhere still blocks it. */
    #[Test]
    public function the_widened_cut_does_not_bypass_an_unrelated_hold(): void
    {
        [$log, , $prayer] = $this->service();
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Other,
            'start_time' => 612.0, 'end_time' => 618.0,
            'metadata' => ServiceSectionMetadata::fromArray(['review_flags' => [HoldSectionForContentReview::FLAG]]),
        ]);
        $plan = app(CueSafeExtractionPlan::class)->forSection($prayer->fresh());

        $violations = app(PublicationPlanValidator::class)->validate($log->fresh(), [$prayer], $plan['segments'], $plan['cue_edge_widening']);

        $this->assertSame('crosses_held_section', $violations[0]['kind'] ?? null);
    }

    /** Once recovery decodes the stretch, the marker goes and nothing is widened. */
    #[Test]
    public function an_interval_without_the_marker_is_not_included(): void
    {
        [$log, , $prayer] = $this->service(flagged: false);

        $plan = app(CueSafeExtractionPlan::class)->forSection($prayer);

        $this->assertSame(630.8, $plan['segments'][0]['start_time']);
    }

    /**
     * Codex review: the fallback is for speech recovery could not decode. A marker with no failed
     * attempt behind it (never tried, or decoded since) is stale, and must not override a repair
     * (1025 §1373 had widened back over its corrected end).
     */
    #[Test]
    public function an_interval_recovery_did_not_fail_on_is_not_included(): void
    {
        foreach ([[], [['start' => 615.0, 'end' => 630.8, 'words' => 12, 'cues' => 2]], [['start' => 100.0, 'end' => 120.0, 'words' => 0, 'cues' => 0]]] as $attempts) {
            [, , $prayer] = $this->service(attempts: $attempts);

            $plan = app(CueSafeExtractionPlan::class)->forSection($prayer);

            $this->assertSame(630.8, $plan['segments'][0]['start_time'], json_encode($attempts, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * #1564 part 3: an interval the cut already covers was not recorded anywhere, so the rule that leaves out a request to
     * sit moved the start on to the first transcribed words, past speech nobody could transcribe.
     */
    #[Test]
    public function an_opening_correction_does_not_leave_out_an_interval_the_cut_already_covers(): void
    {
        [$log, $prayer] = $this->coveringService(ServiceSectionType::Prayer, [['start' => 600.0, 'end' => 601.5, 'text' => 'Please sit down.']], voiceFrom: 627.0);
        $this->assertGreaterThan(620.0, $this->withoutTheMarker($prayer)['segments'][0]['start_time'], 'the correction moves the start when nothing is there');

        $plan = app(CueSafeExtractionPlan::class)->forSection($prayer);

        $this->assertSame(610.0, $plan['segments'][0]['start_time']);
        $this->assertSame([['interval' => [610.0, 626.0], 'section_id' => $prayer->id]], $plan['unresolved_intervals']);
        $this->assertSame([], app(PublicationPlanValidator::class)->validate($log, [$prayer], $plan['segments'], $plan['cue_edge_widening'], $plan['unresolved_intervals']));
    }

    /** Talking too quiet to transcribe reads as quiet to a rule that hears only the level. */
    #[Test]
    public function a_talks_quiet_opening_is_not_trimmed_over_the_interval(): void
    {
        [, $talk] = $this->coveringService(ServiceSectionType::ShortTalk, [], voiceFrom: 640.0);
        $this->assertSame(639.0, $this->withoutTheMarker($talk)['segments'][0]['start_time'], 'the quiet is trimmed when nothing is there');

        $plan = app(CueSafeExtractionPlan::class)->forSection($talk);

        $this->assertSame(600.0, $plan['segments'][0]['start_time']);
        $this->assertNull(collect($plan['cue_edge_widening'])->firstWhere('reason', EdgeReason::TalkLeadingQuiet->value));
    }

    /** What the operator set by ear stands, inside the interval or past it: only what is left of it is required. */
    #[Test]
    #[TestWith([615.0, [[615.0, 626.0]]])]
    #[TestWith([630.0, []])]
    public function a_start_the_operator_set_wins_over_the_interval(float $start, array $required): void
    {
        [$log, $talk] = $this->coveringService(ServiceSectionType::ShortTalk, [], voiceFrom: 640.0);
        $talk->forceFill(['metadata' => ServiceSectionMetadata::fromArray([...$talk->metadata->toArray(), OutputEdgeAnswers::METADATA_KEY => [
            'start' => ['time' => $start, 'answered_by' => 1, 'answered_at' => '2026-12-28T10:00:00Z']]])])->save();

        $plan = app(CueSafeExtractionPlan::class)->forSection($talk->fresh());

        $this->assertSame($start, $plan['segments'][0]['start_time']);
        $this->assertSame($required, array_column($plan['unresolved_intervals'] ?? [], 'interval'));
        $this->assertSame([], app(PublicationPlanValidator::class)->validate($log, [$talk], $plan['segments'], $plan['cue_edge_widening'], $plan['unresolved_intervals'] ?? []));
    }

    /**
     * An answer to a refused edge says which words the cut falls between. It was never about speech with no words, so the
     * interval still goes in whole, as before; only an edge set by ear takes it out.
     */
    #[Test]
    #[TestWith([EdgeReason::OperatorAnsweredEdge, [[610.0, 626.0]]])]
    #[TestWith([EdgeReason::OperatorSetEdge, [[620.0, 626.0]]])]
    public function an_answered_refusal_is_not_an_edge_set_by_ear(EdgeReason $reason, array $required): void
    {
        [$log] = $this->coveringService(ServiceSectionType::Prayer, [], voiceFrom: 627.0);
        $audit = [['span_index' => 0, 'edge' => 'start', 'time' => 620.0, 'reason' => $reason->value]];

        $this->assertSame($required, array_column(app(UnresolvedIntervals::class)->required(new OutputEdgeEvidence($log), [['start_time' => 600.0, 'end_time' => 700.0]], $audit), 'interval'));
    }

    /** Nothing can be kept past the recording's own end. */
    #[Test]
    public function an_interval_running_past_the_recording_is_required_only_to_its_end(): void
    {
        [$log] = $this->coveringService(ServiceSectionType::Prayer, [], voiceFrom: 627.0);
        $log->forceFill(['duration' => 620])->save();

        $required = app(UnresolvedIntervals::class)->required(new OutputEdgeEvidence($log->fresh()), [['start_time' => 600.0, 'end_time' => 700.0]], []);

        $this->assertSame([[610.0, 620.0]], array_column($required, 'interval'));
    }

    /**
     * The check is on the spans together, however they came to be: parts that meet hold it between them, a gap does not.
     *
     * @param  list<array{0: float, 1: float}>  $video
     * @param  list<array{0: float, 1: float}>|null  $audio
     */
    #[Test]
    #[TestWith([[[600.0, 700.0]], null, false], 'one span')]
    #[TestWith([[[600.0, 615.0], [615.0, 700.0]], null, false], 'two parts that meet inside it')]
    #[TestWith([[[600.0, 615.0], [617.0, 700.0]], null, true], 'a gap inside it')]
    #[TestWith([[[600.0, 608.0], [630.0, 700.0]], null, true], 'a gap around it')]
    #[TestWith([[[612.0, 700.0]], null, true], 'a start inside it')]
    #[TestWith([[[600.0, 615.0], [615.0, 700.0]], [[600.0, 612.0], [618.0, 700.0]], true], 'a gap only the MP3 has')]
    #[TestWith([[[600.0, 608.0], [608.0, 700.0]], [[600.0, 604.0], [609.0, 700.0]], false], 'an MP3 gap beside it')]
    public function the_final_spans_together_must_hold_the_interval(array $video, ?array $audio, bool $leftOut): void
    {
        [$log, $prayer] = $this->coveringService(ServiceSectionType::Prayer, [], voiceFrom: 627.0);
        $spans = static fn (?array $list): ?array => $list === null ? null : array_map(static fn (array $span): array => ['start_time' => $span[0], 'end_time' => $span[1]], $list);

        $violations = app(PublicationPlanValidator::class)->validate($log, [$prayer], $spans($video), [], [['interval' => [610.0, 626.0], 'section_id' => $prayer->id]], $spans($audio));

        $this->assertSame($leftOut ? [['kind' => 'unresolved_interval_left_out', 'section_ids' => [$prayer->id]]] : [], $violations);
    }

    /**
     * A section from 600 s to 700 s that already covers an interval recovery failed on, 610–626 s, over room noise until
     * the voice.
     *
     * @param  list<array{start: float, end: float, text: string}>  $opening
     * @return array{0: MediaProcessingLog, 1: ServiceSection}
     */
    private function coveringService(ServiceSectionType $type, array $opening, float $voiceFrom): array
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $lines = [];
        for ($tenth = 5900; $tenth < 7100; $tenth++) {
            $lines[] = sprintf('frame:%d pts:%d pts_time:%.1f', $tenth, $tenth, $tenth / 10);
            $lines[] = 'lavfi.astats.Overall.RMS_level='.($tenth / 10 < 601.5 && $opening !== [] || $tenth / 10 >= $voiceFrom ? '-25' : '-60');
        }
        Storage::disk('local')->put('temp/covering.rms', implode("\n", $lines));
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000, 'rms_log_path' => 'temp/covering.rms']);
        $log->putServiceTranscriptPath('temp/covering.json');
        Storage::disk('local')->put('temp/covering.json', json_encode(ChurchServiceTranscript::fromCues([
            ...$opening, ['start' => $voiceFrom, 'end' => $voiceFrom + 5.0, 'text' => 'The Lord be with you all.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        $log->writeProcessingMetadata(static function (array $metadata): array {
            $metadata[UntranscribedSpeechRecovery::METADATA_KEY] = [['start' => 610.0, 'end' => 626.0, 'words' => 0, 'cues' => 0]];

            return $metadata;
        });
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id, 'section_type' => $type, 'song_match_type' => null, 'start_time' => 600.0, 'end_time' => 700.0,
            'metadata' => ServiceSectionMetadata::fromArray([
                'review_flags' => [ServiceStructureValidator::FLAG_UNTRANSCRIBED_SPEECH_BEFORE_SECTION],
                'ai_notes' => [UntranscribedSpeechBeforeSection::note(610.0, 626.0)],
            ]),
        ]);
        $this->bankNoWordOutputEdges($log);

        return [$log->fresh(), $section->fresh()];
    }

    /** @return array<string, mixed> The section's plan as it would be with no interval recorded */
    private function withoutTheMarker(ServiceSection $section): array
    {
        $unmarked = ServiceSection::query()->findOrFail($section->id);
        $marked = $unmarked->metadata;
        $unmarked->forceFill(['metadata' => ServiceSectionMetadata::fromArray([])])->save();
        $plan = app(CueSafeExtractionPlan::class)->forSection($unmarked->fresh());
        $unmarked->forceFill(['metadata' => $marked])->save();

        return $plan;
    }

    /**
     * @param  list<array<string, mixed>>  $attempts
     * @return array{0: MediaProcessingLog, 1: ServiceSection, 2: ServiceSection}
     */
    private function service(bool $flagged = true, array $attempts = [['start' => 615.0, 'end' => 630.8, 'words' => 0, 'cues' => 0]]): array
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $cues = [
            ['start' => 580.0, 'end' => 590.0, 'text' => 'Praise him, praise him, praise the everlasting King.'],
            ['start' => 640.0, 'end' => 645.0, 'text' => 'the Lord be with you all.'],
        ];
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000]);
        $log->putServiceTranscriptPath('temp/both.json');
        Storage::disk('local')->put('temp/both.json', json_encode(ChurchServiceTranscript::fromCues($cues, 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        $log->writeProcessingMetadata(static function (array $metadata) use ($attempts): array {
            $metadata[UntranscribedSpeechRecovery::METADATA_KEY] = $attempts;

            return $metadata;
        });
        $song = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Song, 'start_time' => 400.0, 'end_time' => 610.0,
        ]);
        $prayer = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Prayer, 'start_time' => 630.8, 'end_time' => 700.0,
            'metadata' => ServiceSectionMetadata::fromArray($flagged ? [
                'review_flags' => [ServiceStructureValidator::FLAG_UNTRANSCRIBED_SPEECH_BEFORE_SECTION],
                'ai_notes' => ['Opening prayer.', UntranscribedSpeechBeforeSection::note(615.0, 630.8)],
            ] : []),
        ]);
        $evidence = app(OutputEdgeWordTimings::class);
        $window = $evidence->window($evidence->cues($log->fresh()), 640.0, 5000.0, $log);
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($evidence->identity($log, $window)), [
            'identity' => $evidence->identity($log, $window), 'words' => [], 'compute_seconds' => 1.0,
        ]);

        return [$log->fresh(), $song->fresh(), $prayer->fresh()];
    }
}
