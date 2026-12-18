<?php

declare(strict_types=1);

namespace App\Services\ChurchService\Structure;

use App\Data\ServiceStructure;
use App\Models\MediaProcessingLog;
use App\Services\Media\Audio\AudioTimeline;
use App\Support\ServiceArtifactDisk;
use Illuminate\Support\Facades\Storage;

/**
 * Which speech inside a service's span belongs to no section (D25, audio-only plan §14.5c A1).
 *
 * Speech is a transcript cue the audio timeline also hears speech under, or timeline speech no cue
 * covers (untranscribed, so still speech: missing words never pass as silence). Stretches shorter
 * than {@see self::MINIMUM_SECONDS} are section-edge slivers and do not count.
 *
 * The 1 s floor and the "any timeline speech" test are provisional: A1 must be measured against
 * source audio both ways (a smeared cue or sung lyric must not veto removing a false item; a
 * transcript omission must not let speech through) before the refusal is relied on.
 *
 * @phpstan-type Stretch array{start: float, end: float, text: string}
 */
final class InteriorSpeechCoverage
{
    public const float MINIMUM_SECONDS = 1.0;

    /** Speech pieces this close are one stretch of speech (a transcript line break is not a silence). */
    public const float JOIN_SECONDS = 0.5;

    public const string EVIDENCE_MISSING = 'Coverage evidence is missing.';

    /** The run's sound classification, or null when missing or unreadable (which never reads as silence). */
    public function timelineFor(MediaProcessingLog $log): ?AudioTimeline
    {
        $path = $log->audio_timeline_path;

        if (! is_string($path) || $path === '') {
            return null;
        }

        try {
            $disk = Storage::disk(ServiceArtifactDisk::for($path));
            $raw = $disk->exists($path) ? $disk->get($path) : null;

            return is_string($raw) ? AudioTimeline::fromJson($raw) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Speech the answer batch newly leaves without a section: what the sections covered before
     * and no longer cover, measured over the original interior only.
     *
     * Nothing is lost when the union of sections is unchanged, so no evidence is needed then; when
     * something is lost and there is no timeline, the lost stretch is reported as unverifiable.
     *
     * @param  list<array<string, mixed>>  $cues
     * @return list<Stretch>
     */
    public function newlyUncovered(ServiceStructure $before, ServiceStructure $after, array $cues, ?AudioTimeline $timeline): array
    {
        $interior = $this->interior($before);

        if ($interior === null) {
            return [];
        }

        $lost = $this->clip(self::subtract($this->union($before), $this->union($after)), $interior);

        return $this->speechIn($lost, $cues, $timeline);
    }

    /**
     * Speech inside a span (a question's, say) that the structure leaves without a section.
     *
     * @param  list<array<string, mixed>>  $cues
     * @return list<Stretch>
     */
    public function uncoveredWithin(ServiceStructure $structure, float $from, float $to, array $cues, ?AudioTimeline $timeline): array
    {
        $gaps = self::subtract([[$from, $to]], $this->union($structure));

        return $this->speechIn($gaps, $cues, $timeline);
    }

    /**
     * @param  list<array{0: float, 1: float}>  $regions
     * @param  list<array<string, mixed>>  $cues
     * @return list<Stretch>
     */
    private function speechIn(array $regions, array $cues, ?AudioTimeline $timeline): array
    {
        $regions = array_values(array_filter($regions, static fn (array $region): bool => $region[1] - $region[0] >= self::MINIMUM_SECONDS));

        if ($regions === []) {
            return [];
        }

        if (! $timeline instanceof AudioTimeline) {
            return array_map(static fn (array $region): array => ['start' => $region[0], 'end' => $region[1], 'text' => self::EVIDENCE_MISSING], $regions);
        }

        $pieces = [];
        $spoken = [];

        foreach ($cues as $cue) {
            $cueStart = (float) ($cue['start'] ?? 0.0);
            $cueEnd = (float) ($cue['end'] ?? $cueStart);
            $spoken[] = [$cueStart, $cueEnd];

            foreach ($regions as [$from, $to]) {
                $start = max($from, $cueStart);
                $end = min($to, $cueEnd);

                if ($end > $start && $timeline->speechShare($start, $end) > 0.0) {
                    $pieces[] = ['start' => $start, 'end' => $end, 'text' => (string) ($cue['text'] ?? '')];
                }
            }
        }

        usort($spoken, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        // Untranscribed speech is the classifier's own speech windows inside the untranscribed time, not the
        // whole stretch because some window of it speaks.
        foreach (self::subtract($regions, $spoken) as [$start, $end]) {
            foreach ($timeline->speechSpans($start, $end) as [$speechStart, $speechEnd]) {
                $pieces[] = ['start' => $speechStart, 'end' => $speechEnd, 'text' => ''];
            }
        }

        return $this->continuousSpeech($pieces);
    }

    /**
     * Pieces of speech joined where they touch (or lie within {@see self::JOIN_SECONDS}), and the floor
     * applied to each joined stretch: two adjacent 0.7 s cues are 1.4 s of speech, not two slivers.
     *
     * @param  list<Stretch>  $pieces
     * @return list<Stretch>
     */
    private function continuousSpeech(array $pieces): array
    {
        usort($pieces, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $joined = [];

        foreach ($pieces as $piece) {
            $last = array_key_last($joined);

            if ($last !== null && $piece['start'] <= $joined[$last]['end'] + self::JOIN_SECONDS) {
                $joined[$last]['end'] = max($joined[$last]['end'], $piece['end']);
                $joined[$last]['text'] = trim($joined[$last]['text'].' '.$piece['text']);

                continue;
            }

            $joined[] = $piece;
        }

        return array_values(array_filter($joined, static fn (array $stretch): bool => $stretch['end'] - $stretch['start'] >= self::MINIMUM_SECONDS));
    }

    /** @return array{0: float, 1: float}|null */
    private function interior(ServiceStructure $structure): ?array
    {
        $union = $this->union($structure);

        return $union === [] ? null : [$union[0][0], $union[count($union) - 1][1]];
    }

    /** @return list<array{0: float, 1: float}> */
    private function union(ServiceStructure $structure): array
    {
        return self::mergeSpans(array_map(static fn ($section): array => [(float) $section->startTime, (float) $section->endTime], $structure->sections));
    }

    /**
     * The union of spans, as disjoint [start, end] pairs in order. Touching spans join.
     *
     * @param  list<array{0: float, 1: float}>  $spans
     * @return list<array{0: float, 1: float}>
     */
    public static function mergeSpans(array $spans): array
    {
        usort($spans, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];

        foreach ($spans as $span) {
            $last = count($merged) - 1;

            if ($last >= 0 && $span[0] <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $span[1]);

                continue;
            }

            $merged[] = $span;
        }

        return $merged;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $from
     * @param  list<array{0: float, 1: float}>  $remove  Sorted by start
     * @return list<array{0: float, 1: float}>
     */
    public static function subtract(array $from, array $remove): array
    {
        $pieces = $from;

        foreach ($remove as [$cutStart, $cutEnd]) {
            $next = [];

            foreach ($pieces as [$start, $end]) {
                if ($cutEnd <= $start || $cutStart >= $end) {
                    $next[] = [$start, $end];

                    continue;
                }

                if ($cutStart > $start) {
                    $next[] = [$start, $cutStart];
                }

                if ($cutEnd < $end) {
                    $next[] = [$cutEnd, $end];
                }
            }

            $pieces = $next;
        }

        return $pieces;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $regions
     * @param  array{0: float, 1: float}  $window
     * @return list<array{0: float, 1: float}>
     */
    private function clip(array $regions, array $window): array
    {
        $clipped = [];

        foreach ($regions as [$start, $end]) {
            $start = max($start, $window[0]);
            $end = min($end, $window[1]);

            if ($end > $start) {
                $clipped[] = [$start, $end];
            }
        }

        return $clipped;
    }
}
