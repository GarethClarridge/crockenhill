<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Enums\ServiceSectionType;
use App\Jobs\TranscribeOutputEdges;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\SongEnds\SongEnding;
use App\Services\Media\Audio\SustainedNotes;
use App\Services\Processing\StorageAdapterHelper;
use App\Services\Sermon\SermonExtractionPlanResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * The evidence an output's edges are cut from, banked on the run: the dead-feed excision, where a
 * sermon beside a song ends (K16), the word timings at every edge the cut can reach (section edges,
 * the speech that ends each song, spoken ends beside songs, and edges the composition exposes), and
 * the sentence check asked of the cuts those words place; then the composition is re-composed from it.
 *
 * It neither changes the run's status nor cuts, so {@see TranscribeOutputEdges} calls it
 * inside a pipeline step and `historic-import:prepare-output-edges` calls it on a completed run.
 */
class PrepareOutputEdgeEvidence
{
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
        $spans = [];
        foreach ($run->serviceSections()->orderBy('start_time')->get() as $section) {
            if (in_array($section->id, $composition['selected_section_ids'], true)
                || in_array($section->section_type->value, ['song', 'bible_reading', 'short_talk'], true)) {
                $spans[] = ['start_time' => (float) $section->start_time, 'end_time' => $this->plannedEnd($section, $run, $composition['selected_section_ids'])];
            }
            if ($section->section_type === ServiceSectionType::Song) {
                foreach ($this->cutPlans->songEndSpeechEdges($run, [['start_time' => (float) $section->start_time, 'end_time' => (float) $section->end_time]]) as $edge) {
                    $spans[] = ['start_time' => $edge, 'end_time' => $edge];
                }
            }
        }
        $sermonSections = array_values($run->serviceSections()->whereIn('id', $composition['selected_section_ids'])->orderBy('start_time')->get()->all());
        $sermonSpans = array_map(fn (ServiceSection $section): array => ['start_time' => (float) $section->start_time, 'end_time' => $this->plannedEnd($section, $run, $composition['selected_section_ids'])], $sermonSections);
        $spans = [...$spans, ...$this->resolver->withIntroduction($sermonSpans, $sermonSections, $composition['introduction'] ?? null)];
        // Where the sermon ends beside a song (K16) is answered first, so its words are decoded.
        $introduction = $this->introductionCheck->prepare($run, $sermonSpans);
        $run->refresh();
        $innerParts = [];
        foreach ($this->introductionCheck->innerParts($run, $sermonSpans) as $part) {
            $innerParts[$part] = $this->introductionCheck->prepare($run, $sermonSpans, $part);
            $run->refresh();
        }
        foreach ($this->cutPlans->spokenEndsBesideSongs($run, $sermonSpans) as $edge) {
            $spans[] = ['start_time' => $edge, 'end_time' => $edge];
        }
        // Where each spoken output starts, and the sentence it opens in, decoded before its start is placed (J2).
        $edgeEvidence = app(OutputEdgeWordTimings::class);
        $leadIns = [];
        $cues = $edgeEvidence->cues($run);
        foreach ([...$sermonSpans, ...$this->resolver->withIntroduction($sermonSpans, $sermonSections, $composition['introduction'] ?? null)] as $span) {
            $window = $edgeEvidence->leadInWindow($cues, (float) $span['start_time'], $run->duration);
            $leadIns[$edgeEvidence->kind($edgeEvidence->identity($run, $window))] = $window;
        }
        foreach ($run->serviceSections()->whereIn('section_type', [ServiceSectionType::BibleReading, ServiceSectionType::ShortTalk])->orderBy('start_time')->get() as $section) {
            $window = $edgeEvidence->leadInWindow($cues, (float) $section->start_time, $run->duration);
            $leadIns[$edgeEvidence->kind($edgeEvidence->identity($run, $window))] = $window;
        }
        $summary = ['song_introduction' => $introduction, ...($innerParts === [] ? [] : ['part_song_introductions' => $innerParts])] + $this->prepare->prepare($run->fresh() ?? throw new \RuntimeException('Processing run disappeared'), $spans, extraWindows: $leadIns);
        $run->refresh();
        $knownEdges = array_merge(...array_map(array_values(...), $spans));
        $exposed = $this->sentenceCheck->outputEdges($run, array_values($run->serviceSections()->orderBy('start_time')->get()->all()), $composition['selected_section_ids'], $composition['introduction'] ?? null);
        // A kept line its own decode did not hear is looked for at its later copies (1219).
        $copies = array_map(static fn (float $time): array => [null, $time], $this->cutPlans->spokenEndsBesideSongs($run, $sermonSpans));
        $followup = [];
        foreach ([...$exposed, ...$copies] as [, $time]) {
            if (! array_any($knownEdges, static fn (float $known): bool => abs($known - $time) < 0.001)) {
                $followup[] = ['start_time' => $time, 'end_time' => $time];
                $knownEdges[] = $time;
            }
        }
        if ($followup !== []) {
            $summary['exposed_edges'] = $this->prepare->prepare($run, $followup);
            $run->refresh();
        }
        $evidence = app(OutputEdgeWordTimings::class);
        // Each song's tail in overlapping windows (RA3 fix b), banked before its cut is planned below.
        $tailWindows = [];
        foreach ($run->serviceSections()->where('section_type', ServiceSectionType::Song)->orderBy('start_time')->get() as $section) {
            foreach (app(SongTailSpeechOnset::class)->windows((float) $section->end_time, $run->duration) as $window) {
                $tailWindows[$evidence->kind($evidence->identity($run, $window))] = $window;
            }
        }
        if ($tailWindows !== []) {
            $summary['song_tails'] = $this->prepare->prepareWindows($run, $tailWindows);
            $run->refresh();
        }
        $dependent = app(DependentSongOpening::class);
        $windows = [];
        $fadeCutWindows = [];
        $fadeCuts = [];
        $songs = $run->serviceSections()->where('section_type', ServiceSectionType::Song)->orderBy('start_time')->get();
        if ($songs->isNotEmpty()) {
            // When the music plays, to a tenth of a second, before the songs are planned ({@see SongMusicEdges}).
            $summary['sustained_notes'] = app(SustainedNotes::class)->prepare($run);
            $run->refresh();
        }
        foreach ($songs as $section) {
            $plan = $this->songPlan($run, $section);
            foreach ($dependent->plannedWindows($plan['cue_edge_widening']) as $window) {
                $windows[$evidence->kind($evidence->identity($run, $window))] = $window;
            }
            // An end moved to its last note is decoded there, so talking over that note can end it sooner (E33).
            foreach ($plan['cue_edge_widening'] as $entry) {
                if ($entry['edge'] === 'end' && isset($entry['song_music_edge'])) {
                    foreach (app(SongEndSpeechOnset::class)->windows($entry['song_music_edge']['music_time'], $run->duration) as $window) {
                        $fadeCutWindows[$evidence->kind($evidence->identity($run, $window))] = $window;
                    }
                }
            }
            // A song faded into speech is decoded again on its cut (RA3, heard 11-07), so the speech's
            // agreed first words can move the cut past the outro's last note.
            foreach (self::songEndCuts($plan['cue_edge_widening']) as $entry) {
                $fadeCuts[] = $entry;
                if ($entry['faded'] ?? false) {
                    foreach (app(SongEndSpeechOnset::class)->windows($entry['cut'], $run->duration) as $window) {
                        $fadeCutWindows[$evidence->kind($evidence->identity($run, $window))] = $window;
                    }
                }
            }
        }
        if ($windows !== []) {
            $summary['dependent_openings'] = $this->prepare->prepareWindows($run, $windows);
            $run->refresh();
        }
        // Where each song's music starts just after talking, decoded so the song opens after the last word.
        $startWindows = $this->songStartWindows($run, $songs);
        if ($startWindows !== []) {
            $summary['song_starts'] = $this->prepare->prepareWindows($run, $startWindows);
            $run->refresh();
        }
        if ($fadeCutWindows !== []) {
            $summary['song_fade_cuts'] = $this->prepare->prepareWindows($run, $fadeCutWindows);
            $run->refresh();
        }
        // Every song end's voice and instruments, separated: how the song's outro ends (E29), and what voice a
        // silence cut still plays (journey 4).
        if ($fadeCuts !== []) {
            $summary['song_end_stems'] = ['cuts' => 0, 'separated' => 0, 'compute_seconds' => 0.0];
            foreach (array_unique($fadeCuts, SORT_REGULAR) as $entry) {
                $prepared = app(SongEndStems::class)->prepare($run, [$entry['cut']], $entry['tail_end'] ?? null);
                foreach ($prepared as $key => $value) {
                    $summary['song_end_stems'][$key] += $value;
                }
                $run->refresh();
            }
        }
        // Asked of the cuts the decoded words place, so only once they are decoded.
        $summary['sentence_check'] = $this->sentenceCheck->prepare($run, $composition['selected_section_ids'], $composition['introduction'] ?? null);
        $run->refresh();
        $this->resolver->persistComposition($run);
        $summary['join_check'] = $this->recordJoinCheck($run);

        return $summary;
    }

    /** @return array<string, mixed> */
    private function songPlan(MediaProcessingLog $run, ServiceSection $section): array
    {
        $songId = $section->resolvedSongId();

        return $this->cutPlans->forSpans($run, [['start_time' => (float) $section->start_time, 'end_time' => (float) $section->end_time]], songEnds: true,
            songLyrics: $songId === null ? null : Song::query()->whereKey($songId)->value('lyrics_plain'));
    }

    /**
     * The decodes {@see SongStartGap} reads, planned once the dependent openings are banked, which can move a start.
     *
     * @param  Collection<int, ServiceSection>  $songs
     * @return array<string, array{start: float, end: float, window_rule: string, word_timing: string}>
     */
    private function songStartWindows(MediaProcessingLog $run, Collection $songs): array
    {
        $timeline = $this->cutPlans->audioTimeline($run);
        $gap = app(SongStartGap::class);
        $evidence = app(OutputEdgeWordTimings::class);
        $windows = [];

        if ($timeline === null) {
            return [];
        }

        foreach ($songs as $section) {
            $plan = $this->songPlan($run, $section);
            $moved = array_find($plan['cue_edge_widening'], static fn (array $entry): bool => $entry['edge'] === 'start' && isset($entry['song_music_edge']));
            $start = (float) ($moved['song_music_edge']['music_time'] ?? $plan['segments'][0]['start_time']);

            foreach ($gap->isBesideTalking($timeline, $start) ? $gap->windows($start, $run->duration) : [] as $window) {
                $windows[$evidence->kind($evidence->identity($run, $window))] = $window;
            }
        }

        return $windows;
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

    /**
     * Every song end's cut, as the rules before {@see SongEndSpeechOnset} place it. Where the end fades into
     * speech or is a tail end (`faded`), its cut is also decoded again; a cut it or the voice track already moved is decoded at
     * the cut it replaced, so its windows stay the same. T uses its replaced cut, including a silence, with a
     * stem window covering the whole tail search; every other end is separated with that same window, so a
     * later tail reading of the end reuses it (journey 4: 29 of 96 flagged ends had no stems).
     *
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{cut: float, tail_end?: float, faded?: true}>
     */
    public static function songEndCuts(array $audit): array
    {
        $cuts = [];

        foreach ($audit as $entry) {
            if ($entry['edge'] !== 'end') {
                continue;
            }
            if (isset($entry['song_music_edge'])) {
                // The evidence is the replaced cut's; only the clip ends elsewhere.
                $entry = ['time' => $entry['song_music_edge']['placed_time'], 'reason' => $entry['song_music_edge']['placed_reason']] + $entry;
                unset($entry['song_music_edge']);
            }
            if (($entry['reason'] ?? null) === EdgeReason::SongEndTailSpeechOnset->value) {
                $cuts[] = ['cut' => (float) ($entry['replaced']['time'] ?? $entry['original_time']),
                    'tail_end' => (float) $entry['original_time'], 'faded' => true];

                continue;
            }
            $decision = SongEnding::cutBeforeTheMove($entry);
            $cuts[] = EdgeReason::of($decision)?->fadesIntoSpeech() === true
                ? ['cut' => (float) $decision['time'], 'faded' => true]
                : ['cut' => (float) $decision['time'], 'tail_end' => (float) $entry['original_time']];
        }

        return $cuts;
    }
}
