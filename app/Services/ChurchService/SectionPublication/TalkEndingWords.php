<?php

declare(strict_types=1);

namespace App\Services\ChurchService\SectionPublication;

use App\Models\ServiceSection;
use App\Services\ChurchService\Structure\InteriorSpeechCoverage;
use App\Support\PublicationCandidate;

/**
 * The transcript's last lines in a talk's clip, for the reviewer judging where it ends.
 *
 * A cut's edges are placed after detection, so the section's own bounds can take in words the
 * clip leaves out, or stop before words it keeps (#1564 part 4). With no clip to match, the words
 * are those of the section's bounds, and only proposed.
 *
 * @phpstan-type Line array{text: string, crosses: bool}
 * @phpstan-type Ending array{recorded: bool, lines: list<Line>}
 */
final class TalkEndingWords
{
    /** Two times this close are one edge, as when a planned cut is compared with a recorded one. */
    private const SAME_EDGE_SECONDS = 0.01;

    private const SHOWN_CHARACTERS = 280;

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return Ending|null
     */
    public static function for(ServiceSection $section, array $cues): ?array
    {
        if ($cues === []) {
            return self::fromStoredEvidence($section);
        }

        $recorded = self::recordedSpans($section);
        $lines = self::lastLines($cues, $recorded ?? [[(float) $section->start_time, (float) $section->end_time]]);

        return $lines === [] ? null : ['recorded' => $recorded !== null, 'lines' => $lines];
    }

    /**
     * The spans of the clip the section holds now, or null when none can be matched to it. Returning
     * a talk for another cut clears its files but keeps the old cut's record, so both are needed.
     * A clip due for re-cutting still plays, so its record still says what is in it.
     *
     * @return list<array{0: float, 1: float}>|null
     */
    private static function recordedSpans(ServiceSection $section): ?array
    {
        $cut = $section->metadata?->raw['publication_candidate_extraction'] ?? null;

        if ((blank($section->extracted_audio_path) && blank($section->extracted_video_path))
            || ! is_array($cut) || ($cut['processing_id'] ?? null) !== $section->processingLog->processing_id) {
            return null;
        }

        $spans = [];
        foreach (PublicationCandidate::canonicalSegments($cut['segments'] ?? null) as $span) {
            if (! is_finite($span['start_time']) || ! is_finite($span['end_time']) || $span['end_time'] <= $span['start_time']) {
                return null;
            }
            $spans[] = [$span['start_time'], $span['end_time']];
        }

        return $spans === [] ? null : InteriorSpeechCoverage::mergeSpans($spans);
    }

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{0: float, 1: float}>  $spans
     * @return list<Line>
     */
    private static function lastLines(array $cues, array $spans): array
    {
        $lines = [];
        $characters = 0;

        foreach (array_reverse($cues) as $cue) {
            $whole = array_any($spans, static fn (array $span): bool => $cue['start'] >= $span[0] - self::SAME_EDGE_SECONDS
                && $cue['end'] <= $span[1] + self::SAME_EDGE_SECONDS);

            if (! $whole && ! array_any($spans, static fn (array $span): bool => min($cue['end'], $span[1]) - max($cue['start'], $span[0]) > self::SAME_EDGE_SECONDS)) {
                continue;
            }

            $characters += mb_strlen($cue['text']);
            if ($lines !== [] && $characters > self::SHOWN_CHARACTERS) {
                break;
            }

            array_unshift($lines, ['text' => $cue['text'], 'crosses' => ! $whole]);
        }

        return $lines;
    }

    /** @return Ending|null */
    private static function fromStoredEvidence(ServiceSection $section): ?array
    {
        $text = $section->metadata?->raw[ShortTalkBoundaryEvidenceService::METADATA_KEY]['tail']['text'] ?? null;
        $text = is_string($text) ? trim($text) : '';

        if ($text === '') {
            return null;
        }

        return ['recorded' => false, 'lines' => [[
            'text' => mb_strlen($text) > self::SHOWN_CHARACTERS ? '…'.mb_substr($text, -self::SHOWN_CHARACTERS) : $text,
            'crosses' => false,
        ]]];
    }
}
