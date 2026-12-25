<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Exceptions\OutputEdgeTimingsMissing;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\SpokenEdgeSentenceCheck;

/** An edge moved where the sentence check's banked answer says. */
class SentenceCheckedEdge
{
    public function __construct(
        private readonly SpokenEdgeSentenceCheck $spokenEdgeSentenceCheck,
    ) {}

    /**
     * The word-pause cut, moved where both banked answers agree it splits a thought between two
     * spoken items ({@see SpokenEdgeSentenceCheck}). The move takes the named words across the cut
     * whole, to the gap beside the last of them; words that are not the ones beside the cut, or a
     * gap a word is still sounding in, move nothing.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @param  array<string, mixed>  $decision
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null}
     */
    public function apply(OutputEdgeEvidence $evidence, array $cues, array $words, array $window, float $original, string $edge, array $decision, bool $deadFeedOpening = false): array
    {
        $check = $this->spokenEdgeSentenceCheck;

        if (! $check->canCheck($evidence, $original, $edge, $deadFeedOpening)) {
            return [$decision, null];
        }

        $sentenceWindow = $evidence->wideWindow($cues, $original);
        $answer = null;
        $source = 'timing';
        if ($sentenceWindow !== null && isset($sentenceWindow['window_rule'])) {
            try {
                $sentenceWords = $evidence->decode($sentenceWindow)['words'];
                $answer = $check->read($evidence, $check->identityFor($evidence, $cues, $sentenceWords, $sentenceWindow, $original, $edge, $decision['time'], $deadFeedOpening));
                $source = 'wide';
            } catch (OutputEdgeTimingsMissing) {
                // An exact legacy question can still be answered from its original evidence.
            }
        }
        if ($answer === null) {
            // This is the original question and cut, not an answer rebound to the wider text.
            $answer = $check->read($evidence, $check->identityFor($evidence, $cues, $words, $window, $original, $edge, $decision['time'], $deadFeedOpening));
            $source = 'timing';
        }

        if ($answer === null) {
            return [$decision, ['asked' => false]];
        }

        $audit = ['asked' => true, ...$answer, 'moved' => false, 'evidence_source' => $source];

        if (! $answer['agreed'] || ! in_array($answer['decision'], ['extend', 'shrink'], true)) {
            return [$decision, $audit];
        }

        $normalize = static fn (string $text): string => trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($text)));
        $moving = $normalize((string) $answer['words_to_move']);
        $cut = $decision['time'];
        $tokens = DecodedWords::tokens($cues, $words, $window, $cut - 40.0, $cut + 40.0);
        $before = array_values(array_filter($tokens, static fn (array $token): bool => ($token['start'] + $token['end']) / 2 < $cut));
        $after = array_values(array_filter($tokens, static fn (array $token): bool => ($token['start'] + $token['end']) / 2 >= $cut));
        // Which side the words cross from: the output's own side when it drops them, the other
        // when it takes them in.
        $fromBefore = ($edge === 'start') === ($answer['decision'] === 'extend');
        $side = $fromBefore ? $before : $after;
        $count = 0;

        // The run beside the cut whose words, read in order, are the words named: grown one word
        // at a time, since a transcript word and an answer word need not split alike ("let's").
        for ($length = 1; $moving !== '' && $length <= count($side); $length++) {
            $run = $fromBefore ? array_slice($side, -$length) : array_slice($side, 0, $length);
            $text = $normalize(implode(' ', array_column($run, 'word')));

            if ($text === $moving) {
                $count = $length;

                break;
            }

            if (strlen($text) > strlen($moving)) {
                break;
            }
        }

        if ($count === 0) {
            return [$decision, $audit];
        }

        $run = $fromBefore ? array_slice($side, -$count) : array_slice($side, 0, $count);

        $previous = $fromBefore ? ($before[count($before) - $count - 1] ?? null) : $run[$count - 1];
        $next = $fromBefore ? $run[0] : ($after[$count] ?? null);

        if ($previous === null || $next === null || $previous['end'] > $next['start'] + 0.001) {
            return [$decision, $audit];
        }

        $time = ($previous['end'] + $next['start']) / 2;

        return [['time' => $time, 'chosen_pause' => ['start' => $previous['end'], 'end' => $next['start']],
            'word_before' => $previous, 'word_after' => $next], [...$audit, 'moved' => true, 'word_pause_time' => $cut]];
    }
}
