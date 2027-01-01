<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Enums\ServiceSectionType;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Jobs\TranscribeOutputEdges;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\OutputEdges\EvidenceNeeds;
use App\Services\ChurchService\OutputEdges\EvidenceStage;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SpokenEnds\ClosingSongAnnouncement;
use App\Services\Media\Audio\SustainedNotes;
use App\Services\Processing\StorageAdapterHelper;
use App\Services\Sermon\SermonExtractionPlanResolver;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The evidence an output's edges are cut from, banked on the run. The rules say what they need: every output is planned,
 * what its rules asked for and did not find is gathered, and it is planned again, until nothing new is asked
 * ({@see EvidenceNeeds}). The sentence check is then asked of the cuts those words place, and the composition is
 * re-composed from it.
 *
 * It neither changes the run's status nor cuts, so {@see TranscribeOutputEdges} calls it
 * inside a pipeline step and `historic-import:prepare-output-edges` calls it on a completed run.
 *
 * A window is banked under its exact bounds, so a bound that moves by any rounding is a new window. That is left as it is:
 * changing it would orphan every banked decode, so it can only be mended when `media_processing_version` changes and the
 * evidence is gathered again anyway.
 */
class PrepareOutputEdgeEvidence
{
    /** Eight kinds of evidence are gathered in turn; more passes than this and the rules are chasing their own evidence. */
    private const int MAX_PASSES = 30;

    public function __construct(
        private readonly PrepareOutputEdgeWordTimings $prepare,
        private readonly SermonExtractionPlanResolver $resolver,
        private readonly CueSafeExtractionPlan $cutPlans,
        private readonly SpokenEdgeSentenceCheck $sentenceCheck,
        private readonly SermonSongIntroductionCheck $introductionCheck,
        private readonly DeadFeedExcision $deadFeedExcision,
        private readonly StorageAdapterHelper $storage,
    ) {}

    /** @return array<string, mixed> */
    public function prepare(MediaProcessingLog $run): array
    {
        $this->deadFeedExcision->prepare($run, $this->storage);
        $composition = $this->resolver->persistComposition($run);
        $gathered = [];
        $summary = $this->gather($run, $composition, $gathered);
        // Which cuts are an output's own is known only from all the outputs together, so the check names its own questions,
        // of the cuts the gathered words place. An answer moves a cut, and the moved cut is planned once more.
        $summary['sentence_check'] = $this->sentenceCheck->prepare($run, $composition['selected_section_ids'], $composition['introduction'] ?? null);
        $run->refresh();
        if ($summary['sentence_check']['agreed_moves'] > 0) {
            $summary['after_sentence_check'] = $this->gather($run, $composition, $gathered);
        }
        $this->resolver->persistComposition($run);
        $summary['join_check'] = $this->recordJoinCheck($run);

        return $summary;
    }

    /** What a first pass would ask for now, from what is banked. It gathers and records nothing. */
    public function outstanding(MediaProcessingLog $run): EvidenceNeeds
    {
        $needs = new EvidenceNeeds;
        $this->plan($run, $this->resolver->compose($run), $needs);

        return $needs;
    }

    /**
     * Plans, gathers what the rules asked for at the first stage with anything outstanding, and plans again.
     *
     * @param  array<string, mixed>  $composition
     * @param  array<string, true>  $gathered  What has been gathered already, by key; added to
     * @return array<string, mixed>
     */
    private function gather(MediaProcessingLog $run, array $composition, array &$gathered): array
    {
        $summary = ['passes' => 0];

        while (true) {
            $needs = new EvidenceNeeds($gathered);
            $this->plan($run, $composition, $needs);
            $summary['passes']++;
            $stage = $needs->stage();

            if ($stage === null) {
                return $summary;
            }

            $wanted = $needs->of($stage);

            if ($summary['passes'] > self::MAX_PASSES) {
                throw new RuntimeException(sprintf('Output edges still ask for evidence after %d passes: %s', self::MAX_PASSES, implode(', ', array_keys($wanted))));
            }

            foreach ($this->bank($run, $stage, $needs) as $counted => $value) {
                $summary[$stage->value][$counted] = is_array($value) ? [...$summary[$stage->value][$counted] ?? [], ...$value] : ($summary[$stage->value][$counted] ?? 0) + $value;
            }

            $gathered += array_fill_keys(array_keys($wanted), true);
            $run->refresh();
        }
    }

    /**
     * Every song, reading, talk and the sermon, planned from what is banked. A reading or talk is asked for the words at its
     * edges, a talk's end being before a song announcement it closes on, and then for whatever its own plan reads beyond
     * those: a cut a dead feed moves is checked where the sound returns (#1523).
     *
     * @param  array<string, mixed>  $composition
     */
    private function plan(MediaProcessingLog $run, array $composition, EvidenceNeeds $needs): void
    {
        $evidence = new OutputEdgeEvidence($run, needs: $needs);
        $selectedIds = $composition['selected_section_ids'];
        $selected = array_values($evidence->sections()->filter(static fn (ServiceSection $section): bool => in_array($section->id, $selectedIds, true))->all());
        $unplanned = null;

        foreach ($evidence->sections() as $section) {
            $span = ['start_time' => (float) $section->start_time, 'end_time' => (float) $section->end_time];

            if ($section->section_type === ServiceSectionType::Song) {
                try {
                    $this->cutPlans->forSpans($evidence, [$span], songEnds: true, songLyrics: $evidence->lyricsOf($section));
                } catch (OutputEdgeTimingsMissing $missing) {
                    $unplanned ??= $missing;
                }
            } elseif (in_array($section->section_type, [ServiceSectionType::BibleReading, ServiceSectionType::ShortTalk], true)) {
                $end = $this->plannedEnd($section, $run, $selectedIds);
                $before = $section->section_type === ServiceSectionType::ShortTalk ? app(ClosingSongAnnouncement::class)->lineBefore($evidence, $span['start_time'], $end) : null;
                $this->cutPlans->askAtEdges($evidence, [['start_time' => $span['start_time'], 'end_time' => $before['end'] ?? $end]]);
                try {
                    $this->cutPlans->forSection($section, evidence: $evidence);
                } catch (OutputEdgeTimingsMissing) {
                    // What it asked for is noted; one whose words cannot be had is left to extraction, which refuses it by name.
                }
            }
        }

        if ($selected !== []) {
            try {
                $this->cutPlans->forSpans($evidence, $this->resolver->plannedParts($run, $selected, $composition['introduction'] ?? null), sermonEnd: true);
            } catch (OutputEdgeTimingsMissing) {
                // What it asked for is noted; a sermon whose words cannot be had is left to extraction, which refuses it by name.
            }
        }

        if ($unplanned !== null && $needs->stage() === null) {
            throw $unplanned;
        }
    }

    /**
     * @return array<string, mixed> Counts, and any window the provider could not decode as asked
     */
    private function bank(MediaProcessingLog $run, EvidenceStage $stage, EvidenceNeeds $needs): array
    {
        return match ($stage) {
            EvidenceStage::SermonEnd => $this->askWhereTheSermonEnds($run, $needs->of($stage)),
            EvidenceStage::HeldNotes => app(SustainedNotes::class)->prepare($run),
            EvidenceStage::SongStems => $this->separate($run, $needs->of($stage)),
            default => $this->prepare->prepareWindows($run, $needs->windowsAt($stage)),
        };
    }

    /**
     * @param  array<string, array<string, mixed>>  $questions
     * @return array{questions: int, asked: int}
     */
    private function askWhereTheSermonEnds(MediaProcessingLog $run, array $questions): array
    {
        $asked = 0;

        foreach ($questions as $question) {
            $asked += (int) $this->introductionCheck->prepare($run, $question['spans'], $question['part'])['asked'];
            $run->refresh();
        }

        return ['questions' => count($questions), 'asked' => $asked];
    }

    /**
     * @param  array<string, array<string, mixed>>  $cuts
     * @return array{cuts: int, separated: int, compute_seconds: float}
     */
    private function separate(MediaProcessingLog $run, array $cuts): array
    {
        $summary = ['cuts' => 0, 'separated' => 0, 'compute_seconds' => 0.0];

        foreach ($cuts as $cut) {
            foreach (app(SongEndStems::class)->prepare($run, [$cut['cut']], $cut['tail_end']) as $counted => $value) {
                $summary[$counted] += $value;
            }
            $run->refresh();
        }

        return $summary;
    }

    /**
     * Measures the sermon plan's touching joins again where no recorded check still counts, for extraction to call
     * before it plans. A retry restarts at extraction, after the edge step, and a check measured on older code or
     * evidence splits nothing, so the join would stay whole with nothing asked (canary 241, 11-28: 26 s of dead air).
     * As in the edge step (D2), a failure is recorded and never holds the run.
     */
    public function renewJoinCheck(MediaProcessingLog $run): void
    {
        $joins = app(JoinSpeechEvidence::class);

        try {
            $plan = $this->resolver->resolve($run);
            $segments = JoinSpeechEvidence::withSplitsRestored($plan['segments'], $plan['metadata']['cue_edge_widening'] ?? []);
            $unmeasured = array_any(JoinSpeechEvidence::joins($segments), static fn (array $join): bool => $join['touching']
                && $joins->recordedJoinAt($run, $join['end']) === null);

            if ($unmeasured) {
                $joins->record($run, $segments);
            }
        } catch (\Throwable $exception) {
            Log::warning('The join check could not be renewed before extraction', [
                'processing_id' => $run->processing_id,
                'error' => $exception->getMessage(),
            ]);
            $joins->expire($run->fresh() ?? $run, $exception->getMessage(), evenIfNeverRecorded: true);
        }
    }

    /**
     * The join check of the plan as it now stands (J5), recorded only: a failure is reported in the summary
     * and never holds the run (D2), and the plan it measures is never changed by it.
     *
     * @return array<string, mixed>
     */
    private function recordJoinCheck(MediaProcessingLog $run): array
    {
        try {
            $plan = $this->resolver->resolve($run);

            return app(JoinSpeechEvidence::class)->record($run, JoinSpeechEvidence::withSplitsRestored($plan['segments'], $plan['metadata']['cue_edge_widening'] ?? []));
        } catch (\Throwable $exception) {
            try {
                app(JoinSpeechEvidence::class)->expire($run->fresh() ?? $run, $exception->getMessage());
            } catch (\Throwable) {
                // The check stays recorded-only; J4 still refuses a summary whose evidence is not current.
            }

            return ['error' => $exception->getMessage()];
        }
    }

    /**
     * A selected section's end as the sermon plan cuts it ({@see SermonExtractionPlanResolver::endWithinRecording()}).
     *
     * @param  list<int>  $selectedIds
     */
    private function plannedEnd(ServiceSection $section, MediaProcessingLog $run, array $selectedIds): float
    {
        $end = (float) $section->end_time;

        return in_array($section->id, $selectedIds, true) ? SermonExtractionPlanResolver::endWithinRecording($end, $run->duration) : $end;
    }
}
