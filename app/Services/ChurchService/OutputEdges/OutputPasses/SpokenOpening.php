<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Services\ChurchService\JoinSplit;
use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\OutputEdges\WordEdges\OpeningSentenceTail;
use App\Services\ChurchService\OutputEdges\WordEdges\ReadingHandover;
use App\Services\ChurchService\OutputEdges\WordEdges\SplitJoin;
use App\Services\ChurchService\Structure\DeadFeedInsideSection;

/** A spoken part that opens before its speaker does: on room noise, a request to sit, or the tail of a lost reading. */
class SpokenOpening
{
    public function __construct(private readonly OpeningSentenceTail $tail, private readonly ReadingHandover $handover) {}

    /**
     * Three openings the word times cannot place, each moved only on measured evidence:
     *
     *  - a first line stretched back over a gap in which the denoised sound holds no voice (runs 32824 and 32825);
     *  - a line that only tells people to sit, followed by a pause (E35, run 1049);
     *  - a reading whose start the feed lost, heard again mid-verse, where another whole reading follows (K25, run 1308).
     *
     * It runs after the refused edges are answered, so a start the operator placed is left where it is.
     *
     * @param  list<array{start:float,end:float,text:string}>  $cues
     * @param  list<array{start_time:float,end_time:float}>  $spans
     * @param  list<array<string,mixed>>  $audit
     * @return list<array{start_time:float,end_time:float}>
     */
    public function apply(OutputEdgeEvidence $evidence, array $cues, array $spans, array &$audit): array
    {
        foreach ($spans as $i => $span) {
            $start = $span['start_time'];
            $previous = $spans[$i - 1]['end_time'] ?? null;
            if (EdgeDecision::isTheOperators($audit, $i, 'start')) {
                continue;
            }
            if ($previous !== null && $start - $previous < EdgeTimings::CUE_BOUNDARY_TOLERANCE) {
                continue;
            }
            $lines = array_values(array_filter($cues, static fn (array $c): bool => $c['end'] > $start && $c['start'] < $span['end_time'] && trim($c['text']) !== ''));
            if (! $lines) {
                continue;
            }
            $first = $lines[0];
            $time = null;
            $reason = EdgeReason::DenoisedOpening;
            if (preg_match(PastTheSongsLastNote::SEATING_LINE, trim($first['text'])) && abs($first['start'] - $start) <= EdgeTimings::FIRST_WORD_LEAD) {
                $reason = EdgeReason::AfterSeating;
                $time = $this->pause($evidence->levels(), $first['end'], $lines[1]['start'] ?? 0);
            } elseif ($previous !== null) {
                $join = $evidence->detachedJoin($previous, $start);
                $gap = $join['dead_start'] ?? 0;
                // A complete earlier line, or even an untranscribed sound run, vetoes removal.
                if (($join['evidence'] ?? null) === 'complete' && ($join['start_cuts_in'] ?? true) === false
                    && $gap > JoinSplit::MINIMUM_GAP && ($join['dead_speech'] ?? 0) >= $gap + ($join['dead_end'] ?? INF) - 0.02
                    && $first['start'] <= $start + EdgeTimings::FIRST_WORD_LEAD && $first['end'] > $start + $gap) {
                    $time = $start + $gap - SplitJoin::SPLIT_START_MARGIN;
                }
            } elseif (count($spans) > 1) {
                $fragment = $first['start'] < $start ? ($lines[1] ?? null) : $first;
                if ($fragment && preg_match('/^(?:\.\.\.|…)/u', trim($fragment['text']))) {
                    $reading = $evidence->sections()->first(static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::BibleReading && $section->start_time <= $fragment['end'] && $section->end_time >= $fragment['end']);
                    if (! $reading) {
                        continue;
                    }
                    $levels = $evidence->levels();
                    $reason = EdgeReason::IntactReading;
                    if ($levels && $this->lostOpening($levels, $start, $fragment['end'])) {
                        foreach ($lines as $k => $line) {
                            if ($k && $line['start'] >= $fragment['end'] && $line['end'] <= $reading->end_time && preg_match('/^(?:and )?(?:then )?(?:'.EdgeTimings::BIBLE_BOOKS.') chapter \d+\b/i', trim($line['text']))) {
                                $time = $this->pause($levels, $lines[$k - 1]['end'], $line['start']);
                                break;
                            }
                        }
                    }
                }
            }
            if ($time === null && ($handover = $this->handover->after($evidence, $lines, $audit, $i, $start)) !== null) {
                $time = $handover;
                $reason = EdgeReason::AfterHandover;
            }
            $opening = $time ?? $start;
            $remaining = array_values(array_filter($lines, static fn (array $line): bool => $line['end'] > $opening && $line['start'] >= $opening - 1.5));
            $afterMute = $this->tail->afterMute($evidence->levels(), $opening, $remaining);
            if ($afterMute !== null) {
                $time = $afterMute;
                $reason = EdgeReason::DenoisedOpening;
            }
            if ($time !== null && $time > $start && $time < $span['end_time']) {
                $audit[] = EdgeDecision::placed($i, 'start', $start, $time, $reason, EdgeDecision::NO_WORDS)->toArray();
                $spans[$i]['start_time'] = $time;
            }
        }

        return $spans;
    }

    private function pause(?SoundLevels $levels, float $from, float $to): ?float
    {
        if (! $levels || $to - $from < EdgeTimings::OBSERVED_PAUSE) {
            return null;
        }
        $quiet = $levels->firstQuiet($from, $to, SoundLevels::SONG_END_QUIET_SECONDS);

        return $quiet ? max($quiet['start'], $quiet['end'] - EdgeTimings::FIRST_WORD_LEAD) : null;
    }

    private function lostOpening(SoundLevels $levels, float $start, float $end): bool
    {
        $previous = $start;
        $peak = -INF;
        foreach ($levels->between($start, $end) as $sample) {
            if (EdgeTimings::OBSERVED_GAP + 0.001 < $sample['time'] - $previous) {
                return false;
            }
            if ($sample['rms'] >= $levels->threshold) {
                return $sample['time'] - $start >= DeadFeedInsideSection::MINIMUM_SECONDS && $sample['rms'] - $peak >= SoundLevels::ONSET_DIP_DECIBELS;
            }
            $peak = max($peak, $sample['rms']);
            $previous = $sample['time'];
        }

        return false;
    }
}
