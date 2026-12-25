<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Services\ChurchService\OutputEdges\OutputToPlan;
use App\Services\ChurchService\TranscriptCueEvidence;

/** A song's start moved past the end of the sentence spoken before it, by the edge's own decode and by the wide one. */
class SongStartSentence
{
    public function __construct(
        private readonly DroppedWords $droppedWords,
        private readonly SongOpeningSentence $songOpeningSentence,
    ) {}

    /**
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, right_boundary?: string}  $window
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array<string, mixed>|null The moved start, or null where no sentence is cut
     */
    public function after(OutputToPlan $output, array $words, array $window, float $original, float $songEnd, array $decision): ?array
    {
        $afterSentence = $this->songOpeningSentence->after($words, $window, $output->cues, $decision);
        if ($afterSentence['time'] >= $songEnd) {
            $afterSentence = $decision;
        }
        $sentenceWindow = $output->evidence->wideWindow($output->cues, $original);
        if ($sentenceWindow !== null && isset($sentenceWindow['window_rule'])) {
            // A line that cannot have been said where it is timed is no sign that a
            // sentence runs on past the decode (1005 §1240, an intro's invented 30 s line).
            $said = array_values(array_filter($output->cues, static fn (array $cue): bool => ! TranscriptCueEvidence::isTimingSuspect($cue, $output->timeline)));
            $sentenceWords = $this->songOpeningSentence->evidenceAtTiming($words, $output->evidence->decode($sentenceWindow)['words'], $sentenceWindow, $said);
            $wideSentence = $this->songOpeningSentence->after($sentenceWords, $sentenceWindow, $said, $afterSentence, textEvidence: true);
            // Unknown wide text never retimes an existing cut. A confirmed stop can.
            if ($wideSentence['time'] > $afterSentence['time']) {
                $afterSentence = $wideSentence;
            }
        }

        return $afterSentence['time'] > $decision['time'] && $afterSentence['time'] < $songEnd
            ? $this->droppedWords->afterDroppedWordSounds($afterSentence, $output->evidence->levels()) : null;
    }
}
