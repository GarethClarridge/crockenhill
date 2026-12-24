<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Enums\ServiceSectionType;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\ServiceSection;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SongEnds\SoundDiesAway;
use App\Services\ChurchService\OutputEdges\SoundLevels;

/** Two songs that run together, parted at the quietest second. */
class SongChangeDip
{
    /**
     * A change of song hidden by a broken transcript ({@see self::at()}): the
     * transcript is read this far either side of the change, and one cue this long, or the same
     * line three times running, is not what was sung (1267's 30 s "Cumbered with the Lord of
     * care" cues; 1307's nine "Yes.").
     */
    private const SONG_CHANGE_TRANSCRIPT_REACH = 30.0;

    private const SONG_CHANGE_STRETCHED_CUE = 20.0;

    /** Where the quietest second is sought: before and after the detected change, and never this near either song's other edge. */
    private const SONG_CHANGE_SEARCH_BEFORE = 45.0;

    private const SONG_CHANGE_SEARCH_AFTER = 15.0;

    private const SONG_CHANGE_SONG_MINIMUM = 30.0;

    /**
     * Heard blind 10-20: of 24 such changes, the quietest second was right in all 8 where it lay
     * more than this before the cut, and a matter of taste or wrong where it lay after.
     */
    private const SONG_CHANGE_MOVE = 5.0;

    /** How far the quietest second falls below the median of the 30 s before it: 19.7 dB at least in those 8. */
    private const SONG_CHANGE_DEPTH = 15.0;

    public function __construct(
        private readonly SoundDiesAway $soundDiesAway,
    ) {}

    /**
     * A song that runs straight into another, where the transcript breaks down across the change,
     * ends at the quietest second near it when that lies well before its cut. The transcript placed
     * the change, so it cannot be trusted to have placed it right (1267 §3349 ran 35 s into the next
     * song). Heard for ends only: the next song's start keeps its rules until its starts are heard.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function at(OutputEdgeEvidence $evidence, array $cues, array $sectionSpans, array $spans, array &$audit, ?SoundLevels $levels, bool $start = false): array
    {
        if ($levels === null || $spans === []) {
            return $spans;
        }
        $index = $start ? array_key_first($spans) : array_key_last($spans);
        $songStart = (float) $sectionSpans[array_key_first($spans)]['start_time'];
        $end = (float) $sectionSpans[$index]['end_time'];
        if ($start) {
            $before = $evidence->sections()->filter(static fn (ServiceSection $section): bool => (float) $section->start_time < $songStart
                && (float) $section->end_time <= $songStart + EdgeTimings::CUE_BOUNDARY_TOLERANCE)
                ->sortBy(static fn (ServiceSection $section): array => [(float) $section->end_time, $section->id])->last();
            if ($before?->section_type !== ServiceSectionType::Song || $songStart - (float) $before->end_time > EdgeTimings::SONG_END_REACH) {
                return $spans;
            }
            $afterEnd = $end;
            $end = (float) $before->end_time;
            $songStart = (float) $before->start_time;
        } else {
            $after = $evidence->sections()->first(static fn (ServiceSection $section): bool => (float) $section->start_time >= $end - EdgeTimings::CUE_BOUNDARY_TOLERANCE);
            if ($after?->section_type !== ServiceSectionType::Song || (float) $after->start_time - $end > EdgeTimings::SONG_END_REACH) {
                return $spans;
            }
            $afterEnd = (float) $after->end_time;
        }
        if (! $this->transcriptBreaksDown($cues, $end)) {
            return $spans;
        }
        $span = $spans[$index];
        $edge = $start ? 'start' : 'end';
        $placed = (float) $span[$edge.'_time'];
        $dip = $levels->quietestSecond(max($end - self::SONG_CHANGE_SEARCH_BEFORE, $songStart + self::SONG_CHANGE_SONG_MINIMUM),
            min($end + self::SONG_CHANGE_SEARCH_AFTER, $afterEnd - self::SONG_CHANGE_SONG_MINIMUM));
        if ($dip === null || $dip['time'] >= $placed - self::SONG_CHANGE_MOVE || $dip['depth'] < self::SONG_CHANGE_DEPTH
            || $dip['time'] <= ($start ? $songStart : (float) $span['start_time']) || ($start && $dip['time'] >= (float) $span['end_time'])) {
            return $spans;
        }

        if ($start) {
            try {
                $previousPlan = app(CueSafeExtractionPlan::class)->forSection($before, evidence: $evidence->onRecordedTranscript());
            } catch (OutputEdgeTimingsMissing) {
                return $spans;
            }
            $previousEnd = $previousPlan['segments'] === [] ? null : end($previousPlan['segments'])['end_time'];
            // A song ended at the dip may end earlier where its sound died away before it; the dip still places the start.
            $endsAtDip = $previousEnd !== null && array_any($previousPlan['cue_edge_widening'], static fn (array $entry): bool => $entry['edge'] === 'end'
                && EdgeReason::of($entry) === EdgeReason::SongChangeDip && abs((float) CueSafeExtractionPlan::cutBeforeTheMove($entry)['time'] - $dip['time']) <= EdgeTimings::CUE_BOUNDARY_TOLERANCE);
            // A song ending at speech over its last music, before the dip, leaves the dip as where the
            // next song's introduction starts: 1272's "Bless you." (heard 10-30) and §3404 at 885.5 (10-21).
            // Speech the song ends at otherwise keeps the next song's own start (977 §1005).
            $endsAtSpeechBeforeDip = $previousEnd !== null && $previousEnd <= $dip['time'] + EdgeTimings::CUE_BOUNDARY_TOLERANCE
                && array_any($previousPlan['cue_edge_widening'], static fn (array $entry): bool => $entry['edge'] === 'end'
                    && EdgeReason::of($entry) === EdgeReason::SongEndSpeechOverMusic);
            if (! $endsAtDip && ! $endsAtSpeechBeforeDip) {
                return $spans;
            }
        }

        $moved = ['time' => $dip['time'], 'reason' => EdgeReason::SongChangeDip->value, 'fade_out' => null, 'song_change_dip' => ['placed_time' => $placed, ...$dip]];
        if (! $start) {
            $moved = $this->soundDiesAway->after($evidence, $end, $moved, [$placed]);
        }
        $time = (float) $moved['time'];
        $spans[$index] = $start
            ? ['start_time' => $time, 'end_time' => $span['end_time']]
            : ['start_time' => $span['start_time'], 'end_time' => $time];
        $audit = EdgeDecision::amend($audit, $index, $edge, (float) $sectionSpans[$index][$edge.'_time'], $time, EdgeReason::SongChangeDip, $moved);

        return $spans;
    }

    /**
     * Whether the transcript fails to say what was sung across a change of song: a cue of
     * {@see self::SONG_CHANGE_STRETCHED_CUE} seconds or more, or the same words three cues running.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function transcriptBreaksDown(array $cues, float $change): bool
    {
        $near = array_values(array_filter($cues, static fn (array $cue): bool => $cue['end'] > $change - self::SONG_CHANGE_TRANSCRIPT_REACH
            && $cue['start'] < $change + self::SONG_CHANGE_TRANSCRIPT_REACH));
        usort($near, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $words = static fn (array $cue): string => trim((string) preg_replace('/[^a-z ]+/', '', strtolower($cue['text'])));

        foreach ($near as $index => $cue) {
            if ($cue['end'] - $cue['start'] >= self::SONG_CHANGE_STRETCHED_CUE) {
                return true;
            }
            if ($index >= 2 && $words($cue) !== '' && $words($cue) === $words($near[$index - 1]) && $words($cue) === $words($near[$index - 2])) {
                return true;
            }
        }

        return false;
    }
}
