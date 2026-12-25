<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\Structure\DeadFeedInsideSection;
use App\Services\ChurchService\TranscriptCueEvidence;
use App\Services\Media\Audio\RmsAnalysisService;

/** An edge left in a muted feed, moved to the sound. */
class OutOfDeadFeed
{
    /** The shortest dead run an end moves back to: a single dropped frame is not where the feed died. */
    private const DEAD_FEED_RUN_SECONDS = 0.5;

    /** The share of a transcript cue's frames above the dropout floor that shows its words sound. */
    private const HEARD_CUE_LIVE_SHARE = 0.5;

    /** What a start moved out of a dead feed keeps before the first sound. */
    private const DEAD_FEED_LEAD = 0.3;

    /** Known RMS logs sample at least every 0.1 s; missing frames cannot prove digital zero. */
    private const SONG_SILENCE_MAXIMUM_SAMPLE_GAP = 0.1;

    public function __construct(
        private readonly RmsAnalysisService $rmsAnalysisService,
    ) {}

    /**
     * A spoken edge that sits in a dead feed moves to the sound: a start to just before the first
     * thing heard, an end back to where the feed goes dead after the last. The words cannot place
     * these edges: a decode stretches the first or last cue over the silence (1023's "Well, I'm not
     * following…" ran 20 s, 16 s of it over a feed muted while the children went out; operator
     * listening, 2026-10-15). Only a dead feed counts, digital zero or a dropout at or below
     * {@see DeadFeedInsideSection::DROPOUT_LEVEL_DB}: a speaker's pause and a word's decay sit tens
     * of decibels above it, so no word's tail is cut (the 2026-10-12 clipped endings). Song starts
     * only remove verified digital zero and keep 0.3 s before the first finite sample (operator,
     * 2026-10-16). Song ends keep their existing rule; edges where two parts meet are not cuts.
     *
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans  The spans as detection gave them
     * @param  list<array{start_time: float, end_time: float}>  $spans  The spans as placed
     * @param  list<array<string, mixed>>  $audit
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputEdgeEvidence $evidence, array $sectionSpans, array $spans, array &$audit, bool $songStartsOnly = false, ?SoundLevels $levels = null, array $cues = []): array
    {
        $levels ??= $evidence->levels();

        if ($levels === null) {
            return $spans;
        }

        foreach ($spans as $index => $span) {
            foreach ($songStartsOnly ? ['start' => 'start_time'] : ['start' => 'start_time', 'end' => 'end_time'] as $edge => $key) {
                $neighbour = $edge === 'end' ? ($sectionSpans[$index + 1]['start_time'] ?? null) : ($sectionSpans[$index - 1]['end_time'] ?? null);
                if ($neighbour !== null && abs($neighbour - $sectionSpans[$index][$key]) < 0.001) {
                    continue;
                }

                $placed = (float) $span[$key];
                $time = match (true) {
                    $songStartsOnly => $this->songStartAfterDigitalSilence($levels, $placed, (float) $span['end_time']),
                    $edge === 'start' => $this->firstSoundAfterDeadFeed($levels, $placed, (float) $span['end_time']),
                    default => $this->deadFeedAfterLastSound($levels, (float) $span['start_time'], $placed),
                };

                if ($time === null || ($edge === 'start' && ! $songStartsOnly && $this->transcribedSpeechSounds($levels, $cues, $placed, $time))) {
                    continue;
                }

                $spans[$index][$key] = $time;
                $audit = EdgeDecision::amend($audit, $index, $edge, (float) $sectionSpans[$index][$key], $time, $songStartsOnly ? EdgeReason::SongStartDigitalSilence : EdgeReason::DeadFeed,
                    ['dead_feed' => ['placed_time' => $placed, 'time' => $time, ...($songStartsOnly ? ['digital_zero' => true] : [])]], keepsReason: true);
            }
        }

        return $spans;
    }

    /**
     * Never use a loudness threshold to discard a quiet note or a brief live sample. Only a
     * prefix of digital zero lasting at least two seconds may move a song's opening. An entirely
     * silent song has no opening to find; its existing content review remains responsible for it.
     */
    private function songStartAfterDigitalSilence(SoundLevels $levels, float $start, float $until): ?float
    {
        $samples = $levels->between($start, $until);
        $first = $samples[0]['time'] ?? null;
        $previous = $start;
        $rms = $this->rmsAnalysisService;

        foreach ($samples as $sample) {
            if (self::SONG_SILENCE_MAXIMUM_SAMPLE_GAP + 0.0001 < $sample['time'] - $previous) {
                return null;
            }
            $previous = $sample['time'];

            if ($rms->isDigitalSilence($sample['rms'])) {
                continue;
            }

            return $first !== null && $sample['time'] - $first >= EdgeTimings::DEAD_FEED_SECONDS
                ? max($start, $sample['time'] - self::DEAD_FEED_LEAD)
                : null;
        }

        return null;
    }

    /**
     * Whether a transcript cue that begins inside a stretch about to be skipped as dead feed sounds:
     * at least {@see self::HEARD_CUE_LIVE_SHARE} of its frames are above the dropout floor. A reader
     * spoken into a feed on that floor never reaches the threshold (1308's reading, ruled late), yet
     * the words are there; cues over digital zero (1347, 1020) are words no feed carried.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function transcribedSpeechSounds(SoundLevels $levels, array $cues, float $from, float $to): bool
    {
        foreach ($cues as $cue) {
            if (! TranscriptCueEvidence::hasWords($cue) || $cue['start'] < $from || $cue['start'] >= $to || $cue['end'] <= $cue['start']) {
                continue;
            }
            $samples = $levels->between($cue['start'], min($cue['end'], $to));
            if ($samples === []) {
                continue;
            }
            $live = count(array_filter($samples, fn (array $sample): bool => ! $levels->isDeadFeed($sample['rms'])));
            if ($live >= self::HEARD_CUE_LIVE_SHARE * count($samples)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Just before the first sound heard after a start, when at least {@see EdgeTimings::DEAD_FEED_SECONDS}
     * of the stretch before it is dead feed; otherwise null.
     */
    public function firstSoundAfterDeadFeed(SoundLevels $levels, float $start, float $until): ?float
    {
        $samples = $levels->between($start, $until);
        $heard = $levels->heardRuns($samples);

        if ($heard === []) {
            return null;
        }

        $sound = $heard[0]['start'];

        if ($levels->deadSeconds($samples, $start, $sound) < EdgeTimings::DEAD_FEED_SECONDS) {
            return null;
        }

        $time = max($start, $sound - self::DEAD_FEED_LEAD);

        return $time > $start + 0.001 ? $time : null;
    }

    /**
     * Where the feed goes dead after the last sound heard before an end, when at least
     * {@see EdgeTimings::DEAD_FEED_SECONDS} of the stretch from there is dead feed; otherwise null.
     */
    private function deadFeedAfterLastSound(SoundLevels $levels, float $from, float $end): ?float
    {
        $samples = $levels->between($from, $end);
        $heard = $levels->heardRuns($samples);

        if ($heard === []) {
            return null;
        }

        $sound = $heard[count($heard) - 1]['end'];
        $dead = null;
        $count = count($samples);

        for ($i = 0; $i < $count; $i++) {
            if ($samples[$i]['time'] <= $sound || ! $levels->isDeadFeed($samples[$i]['rms'])) {
                continue;
            }

            $j = $i;
            while ($j + 1 < $count && $levels->isDeadFeed($samples[$j + 1]['rms'])) {
                $j++;
            }

            $runEnd = $samples[$j + 1]['time'] ?? $end;
            if ($runEnd - $samples[$i]['time'] >= self::DEAD_FEED_RUN_SECONDS - 0.0001) {
                $dead = $samples[$i]['time'];

                break;
            }

            $i = $j;
        }

        if ($dead === null || $levels->deadSeconds($samples, $dead, $end) < EdgeTimings::DEAD_FEED_SECONDS) {
            return null;
        }

        return $dead < $end - 0.001 ? $dead : null;
    }
}
