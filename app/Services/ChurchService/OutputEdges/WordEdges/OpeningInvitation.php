<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;

/** A start that would lose, or cut into, the line inviting people to turn to a reading. */
class OpeningInvitation
{
    /** Seconds of undecoded quiet at a window's opening that show a sentence began after it, not before. */
    private const OPENING_MARGIN_PAUSE = 0.5;

    /**
     * A start the pause rule moved inward keeps an opening invitation it passed, and never opens inside
     * a sentence (K19, operator 2026-11-06). The largest pause in 1137's window was the closing margin
     * after "Luke chapter 13.", 0.08 s longer than the pause before "Well, do have your Bibles open",
     * so the sermon opened after that invitation (pre-round discovery, 2026-11-05: 87 starts in 84 runs
     * moved inward past decoded words). A start the move left inside a sentence goes back to that
     * sentence's start (1105's "We're taking │ our way", heard better whole). Then each whole sentence
     * the move passed comes back while it is an invitation or the reading's announcement, nearest the
     * cut first; another sentence stays out and stops the walk: the leader's "Thank you, Lisa." (1292)
     * and a handover's reply (1233) were heard as not the reading's (operator, 2026-11-06).
     *
     * A boundary is a pause between a decoded sentence end and a word. The window's opening is not one:
     * recordings that begin mid-speech opened at their first fragment, against starts ruled right
     * there. Dropping the tail of the sentence before the item stands: that tail is no sentence of its
     * own (1214's "Lord."). A start is carried earlier than detection put it only back to an invitation detection cut
     * inside ({@see self::opened()}).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    public function kept(array $words, array $window, float $original, array $decision): array
    {
        if (isset($decision['candidate_anchors']) || $decision['time'] <= $original + EdgeTimings::CUE_BOUNDARY_TOLERANCE) {
            return $decision;
        }

        $placed = static fn (array $pause): float => max($pause['start'], min($original, $pause['end']));
        $boundaries = array_values(array_filter(DecodedWords::pauses($words, $window), fn (array $pause): bool => $pause['word_after'] !== null
            && $pause['word_before'] !== null && DecodedWords::endsSentence($pause['word_before']['word'])
            && $pause['word_after']['end'] - $pause['word_after']['start'] <= EdgeTimings::ANCHOR_REACH
            && $placed($pause) >= $original - 0.001 && $placed($pause) < $decision['time'] - EdgeTimings::CUE_BOUNDARY_TOLERANCE));
        usort($boundaries, static fn (array $a, array $b): int => $placed($b) <=> $placed($a));

        if ($boundaries === []) {
            return $decision;
        }

        $kept = null;
        $until = $decision['time'];
        $before = $decision['word_before'];

        if ($before !== null && ! DecodedWords::endsSentence($before['word'])) {
            $kept = array_shift($boundaries);
            $until = $placed($kept);
        }

        foreach ($boundaries as $pause) {
            $sentence = implode('', array_column(array_filter($words, static fn (array $word): bool => ($word['start'] + $word['end']) / 2 >= $placed($pause)
                && ($word['start'] + $word['end']) / 2 < $until), 'word'));

            if (preg_match(EdgeTimings::OPENING_INVITATION, $sentence) !== 1) {
                break;
            }

            $kept = $pause;
            $until = $placed($pause);
        }

        return $kept === null ? $decision : ['time' => $placed($kept), 'chosen_pause' => ['start' => $kept['start'], 'end' => $kept['end']],
            'word_before' => $kept['word_before'], 'word_after' => $kept['word_after']];
    }

    /**
     * A start detection cut inside an invitation or the reading's announcement opens on that sentence's start, earlier
     * than detection, where it stayed at detection or moved only to that sentence's end: 1308 lost "Colossians chapter
     * 4, starting to read at verse 2.", 1339 "Genesis chapter 37 verses 1 to 11.", and 1250's join opened inside the
     * preacher's handover; each was heard better whole (operator, "Opening Invitations", 2026-11-06). The sentence
     * begins at a sentence boundary or after the window's quiet opening, at least {@see self::OPENING_MARGIN_PAUSE} with
     * no word decoded (1308's). A window clipped onto the line before it, as 1354's song cue, or opening with the
     * recording has no such margin. Never across music: 1154's hard cut from a song into the middle of its reading's
     * introduction was heard worse than dropping that part sentence (K18 page, 2026-11-06), and without a timeline
     * nothing shows the stretch is not music.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    public function opened(OutputEdgeEvidence $evidence, array $words, array $window, float $original, array $decision): array
    {
        if (isset($decision['candidate_anchors'])) {
            return $decision;
        }

        $placed = static fn (array $pause): float => max($pause['start'], min($original, $pause['end']));
        $endsSentence = fn (array $pause): bool => $pause['word_before'] !== null && DecodedWords::endsSentence($pause['word_before']['word']);
        $quietOpening = static fn (array $pause): bool => $pause['word_before'] === null && $pause['length'] >= self::OPENING_MARGIN_PAUSE && $window['start'] > 0.0;
        $pauses = DecodedWords::pauses($words, $window);
        $before = array_values(array_filter($pauses, static fn (array $pause): bool => $pause['word_after'] !== null
            && $pause['word_after']['end'] - $pause['word_after']['start'] <= EdgeTimings::ANCHOR_REACH
            && ($endsSentence($pause) || $quietOpening($pause)) && $placed($pause) < $original - 0.001));
        $after = array_filter($pauses, static fn (array $pause): bool => $endsSentence($pause) && $placed($pause) >= $original - 0.001);

        if ($before === []) {
            return $decision;
        }

        usort($before, static fn (array $a, array $b): int => $placed($b) <=> $placed($a));
        $from = $placed($before[0]);
        $until = $after === [] ? INF : min(array_map($placed, $after));

        if (abs($decision['time'] - $original) > EdgeTimings::CUE_BOUNDARY_TOLERANCE && abs($decision['time'] - $until) > EdgeTimings::CUE_BOUNDARY_TOLERANCE) {
            return $decision;
        }

        $sentence = array_filter($words, static fn (array $word): bool => ($word['start'] + $word['end']) / 2 >= $from && ($word['start'] + $word['end']) / 2 < $until);

        if (! array_any($sentence, static fn (array $word): bool => ($word['start'] + $word['end']) / 2 < $original)
            || preg_match(EdgeTimings::OPENING_INVITATION, implode('', array_column($sentence, 'word'))) !== 1) {
            return $decision;
        }

        $timeline = $evidence->timeline();

        if ($timeline === null || $timeline->musicShare($from, $original) >= 0.5) {
            return $decision;
        }

        return ['time' => $from, 'chosen_pause' => ['start' => $before[0]['start'], 'end' => $before[0]['end']],
            'word_before' => $before[0]['word_before'], 'word_after' => $before[0]['word_after']];
    }
}
