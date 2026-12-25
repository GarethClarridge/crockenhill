<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\SpokenEdgeSentenceCheck;

/** An edge placed by the words decoded around it. */
class WordPlacedEdge
{
    public function __construct(
        private readonly HeardStart $heardStart,
        private readonly OpeningInvitation $openingInvitation,
        private readonly OpeningSentenceTail $openingSentenceTail,
        private readonly SongOpeningSentence $songOpeningSentence,
        private readonly WordPause $wordPause,
    ) {}

    /**
     * Where the words place an edge, with the guards on what they cannot show: one placement for
     * the plan and for the cut the sentence check is asked about, or a guarded edge's answer is
     * never found (Codex review, 2026-10-13).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, between?: true}  $window
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    public function place(OutputEdgeEvidence $evidence, array $words, array $window, array $cues, float $original, string $edge, bool $songEnds, ?string $closingLine = null, bool $untied = false): array
    {
        $unclipped = $this->heardStart->withoutClippedOpening($words, $window, $cues);
        $decision = $this->wordPause->place($words, $unclipped, $original, $edge, $closingLine, $untied);

        if ($edge === 'start') {
            // A song start drops the rest of a spoken sentence on purpose ({@see SongOpeningSentence::after()}).
            $decision = $songEnds ? $decision : $this->openingInvitation->kept($words, $unclipped, $original, $decision);
            $decision = $songEnds ? $decision : $this->openingInvitation->opened($evidence, $words, $unclipped, $original, $decision);
            $decision = $this->heardStart->keptAtHeardStart($evidence, $words, $original, $decision);

            return $songEnds ? $this->heardStart->keptMusicalOpening($evidence, $original, $decision) : $this->openingSentenceTail->after($words, $window, $cues, $original, $decision);
        }

        return $songEnds ? $decision : $this->songOpeningSentence->atWideStop($evidence, $cues, $original, $this->heardStart->keptOutOfMusic($evidence, $original, $decision));
    }

    /**
     * Where the word pause puts an edge, before any sentence check: the cut
     * {@see SpokenEdgeSentenceCheck::prepare()} asks about. Null when the edge has no decoded
     * words or its cue anchor is ambiguous, which the check leaves alone.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{time: float, window: array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}, words: list<array{start: float, end: float, word: string}>}|null
     */
    public function read(MediaProcessingLog|OutputEdgeEvidence $run, array $cues, float $original, string $edge): ?array
    {
        $evidence = OutputEdgeEvidence::of($run);
        $window = $evidence->timingWindow($cues, $original);

        if ($window === null) {
            return null;
        }

        try {
            $words = $evidence->decode($window)['words'];
        } catch (OutputEdgeTimingsMissing) {
            return null;
        }

        if ($words === []) {
            return null;
        }

        // A spoken edge: the sentence check is asked about the cut the plan makes.
        $decision = $this->place($evidence, $words, $window, $cues, $original, $edge, songEnds: false);

        return isset($decision['candidate_anchors']) ? null : ['time' => $decision['time'], 'window' => $window, 'words' => $words];
    }

    /**
     * What is recorded of an edge its words placed.
     *
     * @param  'start'|'end'  $edge
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, ...<string, mixed>}  $window
     * @param  array<string, mixed>  $decision
     * @param  array<string, mixed>|null  $sentenceCheck
     * @param  float|null  $movedFrom  Where detection put the edge, when K16 looked elsewhere
     * @param  array<string, mixed>|null  $songIntroduction
     */
    public static function placed(int $index, string $edge, float $original, array $words, array $window, array $decision, EdgeReason $reason, ?array $sentenceCheck, ?float $movedFrom = null, ?array $songIntroduction = null): EdgeDecision
    {
        return EdgeDecision::placed($index, $edge, $movedFrom ?? $original, $decision['time'], $reason,
            ['window' => $window, 'cue' => $window['cues'][0], 'cues' => $window['cues'], ...$decision, 'sentence_check' => $sentenceCheck,
                'text_disagreement' => DecodedWords::disagrees($words, $window['cues']),
                'moved_beside_song_from' => $movedFrom, 'song_introduction' => $songIntroduction]);
    }
}
