<?php

declare(strict_types=1);

namespace App\Services\ChurchService\Structure;

/**
 * The stretches of recording that answer a section check, so a volunteer hears the part that
 * decides it rather than seeking through the clip: a talk's introduction and opening words for
 * its type and speaker, a held song's doubted edge, a few recognisable sung lines for an
 * unidentified song.
 *
 * Step 3 of the review question redesign, docs/plans/SERVICE-REVIEW-2026-12-12.md. Deterministic
 * and read-only: it reads stored review reasons and the transcript and calls no model. Previews
 * share {@see EnsembleQuestionFocus}'s shape, so one player serves both kinds of question.
 *
 * @phpstan-import-type Focus from EnsembleQuestionFocus
 *
 * @phpstan-type Preview array{key: string, label: string, start: float, end: float, from: float, to: float, marks: list<array{at: float, label: string}>, cues: list<array{start: float, end: float, text: string, disputed: bool}>}
 */
final class SectionCheckFocus
{
    /**
     * Recording heard before a talk, for its introduction. Local checks, 16 December: of 147 talk
     * checks, the speaker was named 12.5–18 s before three talks and within 6 s of three more.
     * Matching proposed names found only those and matched a prayer for an eight-way "John" tie.
     */
    public const INTRODUCTION_LEAD_SECONDS = 20.0;

    /** How much of a talk's opening is heard after its first words. */
    public const OPENING_SECONDS = 45.0;

    /** The length of sung lines played to identify a song. */
    public const LYRIC_WINDOW_SECONDS = 25.0;

    /** Song review reasons that doubt the clip's start. */
    private const START_RISKS = [
        'song_musical_introduction_moved',
        'song_possible_quiet_introduction',
        'song_opening_missing',
    ];

    /** Song review reasons that doubt the clip's end. */
    private const END_RISKS = [
        'song_boundary_trailing_content',
        'song_cut_while_singing',
        'song_closing_missing',
    ];

    /**
     * @param  array{type: string, start: float, end: float}  $section
     * @param  list<string>  $reasonKeys  the section's review reason keys
     * @param  list<array<string, mixed>>  $songRisks  `song_publication_review.reasons`
     * @param  list<array<string, mixed>>  $cues  the recording's transcript cues
     * @return array{previews: list<Preview>, whole: array{start: float, end: float}}
     */
    public static function focus(array $section, array $reasonKeys, array $songRisks, array $cues, ?float $duration): array
    {
        $start = $section['start'];
        $end = $section['end'];

        $previews = match (true) {
            $section['type'] === 'short_talk' => self::talkPreviews($start, $end, $duration),
            $section['type'] === 'song' && $songRisks !== [] => self::songEdgePreviews($start, $end, $songRisks, $duration),
            $section['type'] === 'song' && in_array('unmatched_song', $reasonKeys, true) => self::lyricPreviews($start, $end, $cues, $duration),
            default => EnsembleQuestionFocus::spanPreviews($start, $end, $duration),
        };

        return [
            'previews' => array_map(static fn (array $preview): array => [
                ...$preview,
                // A section check has no disputed stretch, so no words are marked as between answers.
                'cues' => array_map(
                    static fn (array $cue): array => [...$cue, 'disputed' => false],
                    EnsembleQuestionFocus::cuesFor($cues, $preview['start'], $preview['end'], $preview['from'], $preview['to']),
                ),
            ], $previews),
            'whole' => ['start' => round($start, 2), 'end' => round($end, 2)],
        ];
    }

    /**
     * The talk's introduction and opening words: what a talk is and who gives it are usually said
     * in its first minute or just before it.
     *
     * @return list<array{key: string, label: string, start: float, end: float, from: float, to: float, marks: list<array{at: float, label: string}>}>
     */
    private static function talkPreviews(float $start, float $end, ?float $duration): array
    {
        $preview = EnsembleQuestionFocus::preview('opening', 'Its introduction and opening words', $start, $start, [['at' => $start, 'label' => 'Talk starts']], $duration, self::INTRODUCTION_LEAD_SECONDS);

        if ($preview === null) {
            return [];
        }

        $preview['end'] = round(min($end, $start + self::OPENING_SECONDS, $duration ?? INF), 2);

        return [$preview];
    }

    /**
     * Each edge the song's review reasons doubt; both edges when none says which.
     *
     * @param  list<array<string, mixed>>  $songRisks
     * @return list<array{key: string, label: string, start: float, end: float, from: float, to: float, marks: list<array{at: float, label: string}>}>
     */
    private static function songEdgePreviews(float $start, float $end, array $songRisks, ?float $duration): array
    {
        $edges = [];

        foreach ($songRisks as $risk) {
            $kind = (string) ($risk['kind'] ?? '');
            $detail = (string) ($risk['detail'] ?? '');

            $edge = match (true) {
                in_array($kind, self::START_RISKS, true) => 'start',
                in_array($kind, self::END_RISKS, true) => 'end',
                $kind === 'song_lyrics_outside_section' && str_contains($detail, ' before the clip') => 'start',
                $kind === 'song_lyrics_outside_section' && str_contains($detail, ' after the clip') => 'end',
                default => null,
            };

            if ($edge !== null) {
                $edges[$edge] = true;
            }
        }

        if ($edges === []) {
            return EnsembleQuestionFocus::spanPreviews($start, $end, $duration);
        }

        return array_values(array_filter([
            isset($edges['start']) ? EnsembleQuestionFocus::preview('start', 'How the clip starts', $start, $start, [['at' => $start, 'label' => 'Clip starts']], $duration) : null,
            isset($edges['end']) ? EnsembleQuestionFocus::preview('end', 'How the clip ends', $end, $end, [['at' => $end, 'label' => 'Clip ends']], $duration) : null,
        ]));
    }

    /**
     * The {@see self::LYRIC_WINDOW_SECONDS} of the song with the most transcribed words: the
     * lines most likely to be recognised. The opening when nothing was transcribed.
     *
     * @param  list<array<string, mixed>>  $cues
     * @return list<array{key: string, label: string, start: float, end: float, from: float, to: float, marks: list<array{at: float, label: string}>}>
     */
    private static function lyricPreviews(float $start, float $end, array $cues, ?float $duration): array
    {
        $inside = array_values(array_filter($cues, static fn (array $cue): bool => (float) ($cue['start'] ?? 0.0) >= $start
            && (float) ($cue['end'] ?? 0.0) <= $end
            && trim((string) ($cue['text'] ?? '')) !== ''));
        $best = null;

        foreach ($inside as $first => $cue) {
            $from = (float) $cue['start'];
            $to = (float) $cue['end'];
            $words = 0;

            for ($index = $first; $index < count($inside) && (float) $inside[$index]['end'] <= $from + self::LYRIC_WINDOW_SECONDS; $index++) {
                $words += str_word_count((string) $inside[$index]['text']);
                $to = (float) $inside[$index]['end'];
            }

            if ($best === null || $words > $best['words']) {
                $best = ['from' => $from, 'to' => $to, 'words' => $words];
            }
        }

        $preview = $best === null
            ? EnsembleQuestionFocus::preview('opening', 'The opening', $start, min($end, $start + self::LYRIC_WINDOW_SECONDS), [['at' => $start, 'label' => 'Song starts']], $duration, 0.0)
            : EnsembleQuestionFocus::preview('lyrics', 'Some of the words sung', $best['from'], $best['to'], [], $duration, 2.0);

        return $preview === null ? [] : [$preview];
    }
}
