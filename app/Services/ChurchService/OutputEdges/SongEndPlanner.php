<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\OutputEdges\SongEnds\SongEnd;
use App\Services\ChurchService\OutputEdges\SpokenEnds\NextWordSound;
use App\Services\ChurchService\OutputEdges\SpokenEnds\SpokenEndTail;
use App\Services\ChurchService\OutputEdges\SpokenEnds\WordHeardElsewhere;
use App\Services\ChurchService\OutputEdges\WordEdges\SentenceCheckedEdge;
use App\Services\ChurchService\OutputEdges\WordEdges\WholeLines;
use App\Services\ChurchService\OutputEdges\WordEdges\WordPlacedEdge;

/**
 * Where a song ends. In order:
 *  - its own sound, and the speech after it: {@see SongEnd}, which holds its rules in their order. It comes first
 *    because the last words of a song say nothing of the music after them;
 *  - only where the sound cannot say, the pause between the decoded words, the sentence check on that cut, and then
 *    the end kept clear of the next word, whose guards may move the cut and so follow the check;
 *  - with no decoded words, the whole transcript lines the end falls inside.
 *
 * A dip between two songs and the song's last music are judged afterwards, in {@see OutputPasses}.
 */
class SongEndPlanner
{
    public function __construct(
        private readonly NextWordSound $nextWordSound,
        private readonly SentenceCheckedEdge $sentenceCheckedEdge,
        private readonly SongEnd $songEnd,
        private readonly SpokenEndTail $spokenEndTail,
        private readonly WordHeardElsewhere $wordHeardElsewhere,
        private readonly WordPlacedEdge $wordPlacedEdge,
    ) {}

    /** @param array{start_time: float, end_time: float} $span The song as planned so far, its start placed */
    public function plan(OutputToPlan $output, int $index, array $span): ?EdgeDecision
    {
        if ($output->meetsItsNeighbour($index, 'end')) {
            return null;
        }
        $evidence = $output->evidence;
        $original = $span['end_time'];
        $window = $evidence->timingWindow($output->cues, $original);
        $decision = $this->songEnd->place($evidence, $output->cues, $window, $original, $output->levels, $output->timeline,
            start: max((float) $output->spans[$index]['start_time'], (float) $span['start_time']), lyrics: $output->lyrics);
        if ($decision !== null) {
            return EdgeDecision::placed($index, 'end', $original, $decision['time'], EdgeReason::from($decision['reason']),
                ['window' => $window, 'cue' => $window['cues'][0] ?? null, 'cues' => $window['cues'] ?? [], ...$decision]);
        }

        $words = $window === null ? [] : $evidence->decode($window)['words'];
        if ($window === null || $words === []) {
            $time = WholeLines::around($output->cues, $original, 'end');

            return $time === $original && $window === null ? null : WholeLines::placed($index, 'end', $output->cues, $original, $window, ['time' => $time]);
        }

        $decision = $this->wordPlacedEdge->place($evidence, $words, $window, $output->cues, $original, 'end', songEnds: true);
        $reason = isset($decision['candidate_anchors']) ? EdgeReason::AmbiguousCueAnchor : EdgeReason::WordPause;
        $sentenceCheck = null;
        if ($reason === EdgeReason::WordPause) {
            [$decision, $sentenceCheck] = $this->sentenceCheckedEdge->apply($evidence, $output->cues, $words, $window, $original, 'end', $decision);
            $reason = $sentenceCheck['moved'] ?? false ? EdgeReason::SentenceCheck : $reason;
        }
        $levels = $output->levels ?? $evidence->levels();
        $decision = $this->wordHeardElsewhere->before($this->spokenEndTail->after($decision), $evidence->heardWords(), $levels);
        $decision = $this->nextWordSound->before($decision, $levels);

        return WordPlacedEdge::placed($index, 'end', $original, $words, $window, $decision, $reason, $sentenceCheck);
    }
}
