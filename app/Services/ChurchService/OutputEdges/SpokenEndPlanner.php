<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

use App\Exceptions\OutputEdgeTimingsMissing;
use App\Services\ChurchService\OutputEdges\SpokenEnds\ClosingSongAnnouncement;
use App\Services\ChurchService\OutputEdges\SpokenEnds\LastLineSounds;
use App\Services\ChurchService\OutputEdges\SpokenEnds\LastWordSounds;
use App\Services\ChurchService\OutputEdges\SpokenEnds\NextLine;
use App\Services\ChurchService\OutputEdges\SpokenEnds\NextWordSound;
use App\Services\ChurchService\OutputEdges\SpokenEnds\SentenceStop;
use App\Services\ChurchService\OutputEdges\SpokenEnds\SpokenEndTail;
use App\Services\ChurchService\OutputEdges\SpokenEnds\WordHeardElsewhere;
use App\Services\ChurchService\OutputEdges\WordEdges\SentenceCheckedEdge;
use App\Services\ChurchService\OutputEdges\WordEdges\SplitJoin;
use App\Services\ChurchService\OutputEdges\WordEdges\WholeLines;
use App\Services\ChurchService\OutputEdges\WordEdges\WordPlacedEdge;

/**
 * Where a talk, reading or sermon part ends, by the words around its detected end. In order:
 *  - beside a song, the sermon's own last line, by the banked introduction answer (K16): it says which edge the rules
 *    below are placing, so it comes before all of them;
 *  - a talk's closing song announcement, left out in the same way ({@see ClosingSongAnnouncement});
 *  - a join between two parts that is cut out (J4), whose edge is the voice's and nothing else's;
 *  - the pause between the decoded words, and beside a song the tail after the last of them;
 *  - the sentence check, whose banked answers are bound to the cut it was asked about, so every rule that may move
 *    the cut comes after it;
 *  - on to the stop of a sentence it falls inside, only where the check was not asked and K16 has not named the line;
 *  - the tail after its last word, kept clear of a word another decode heard, of the line that introduces the song,
 *    and of the next word's sound;
 *  - its last word left to finish sounding, last, because it is the cut the others chose that must not clip it;
 *  - with no decoded words, the whole transcript lines the end falls inside, under the same guards.
 *
 * An end that nothing places is refused, not guessed ({@see EdgeReason::SpokenEndUnresolved}). Dead feed is judged
 * afterwards, in {@see OutputPasses}.
 */
class SpokenEndPlanner
{
    public function __construct(
        private readonly ClosingSongAnnouncement $closingSongAnnouncement,
        private readonly LastLineSounds $lastLineSounds,
        private readonly LastWordSounds $lastWordSounds,
        private readonly NextLine $nextLine,
        private readonly NextWordSound $nextWordSound,
        private readonly SentenceCheckedEdge $sentenceCheckedEdge,
        private readonly SentenceStop $sentenceStop,
        private readonly SpokenEndTail $spokenEndTail,
        private readonly SplitJoin $splitJoin,
        private readonly WordHeardElsewhere $wordHeardElsewhere,
        private readonly WordPlacedEdge $wordPlacedEdge,
    ) {}

    /** @param array{start_time: float, end_time: float} $span The part as planned so far, its start placed */
    public function plan(OutputToPlan $output, int $index, array $span): ?EdgeDecision
    {
        $evidence = $output->evidence;
        $cues = $output->cues;
        $original = $span['end_time'];
        $atSplitJoin = $output->meetsItsNeighbour($index, 'end');
        if ($atSplitJoin && ! $this->splitJoin->splitsAt($evidence, $original, $output->audioOnly)) {
            return null;
        }

        $movedFrom = null;
        $songIntroduction = null;
        $thoughtComplete = true;
        $besideSong = array_key_exists($index, $output->keptLines);
        if ($besideSong) {
            // Never asked is evidence not yet gathered, as undecoded words are: the edge
            // step asks before it decodes. Asked with no line named leaves it to the operator.
            $songIntroduction = $output->keptLines[$index]
                ?? throw new OutputEdgeTimingsMissing(sprintf('edge_word_timings_missing: run %s has no answer on where its sermon ends beside the song (K16)', $evidence->processingId));
            $thoughtComplete = ($songIntroduction['end'] ?? null) !== null;
            if ($thoughtComplete && abs($songIntroduction['end'] - $original) > 0.001) {
                [$movedFrom, $original] = [$original, $songIntroduction['end']];
            }
        }

        $keptLine = $output->talkEnd && $index === array_key_last($output->spans) ? $this->closingSongAnnouncement->lineBefore($evidence, $output->spans[$index]['start_time'], $original) : null;
        if ($keptLine !== null) {
            // The rules below keep a named last line, and nothing of the line after it, as they do a sermon's beside a song.
            [$besideSong, $songIntroduction, $movedFrom, $original] = [true, $keptLine, $original, $keptLine['end']];
        }

        $split = $atSplitJoin ? $this->splitJoin->place($evidence, $original, 'end') : null;
        if ($split !== null) {
            return SplitJoin::placed($index, 'end', $original, $split);
        }

        $window = $evidence->timingWindow($cues, $original);
        $words = $window === null ? [] : $this->splitJoin->wordsBeside($evidence, $window, $atSplitJoin);
        if ($window === null || $words === []) {
            $time = WholeLines::around($cues, $original, 'end');
            $decision = match (true) {
                ! $besideSong => $this->lastLineSounds->after($cues, $time, $evidence->levels()),
                $thoughtComplete => $this->nextLine->before(['time' => $time], $cues, $songIntroduction),
                default => ['time' => $time],
            };

            return $decision['time'] === $original && $window === null && $movedFrom === null && $thoughtComplete ? null
                : WholeLines::placed($index, 'end', $cues, $original, $window, $decision,
                    $thoughtComplete ? EdgeReason::NoWordsWholeCue : EdgeReason::SpokenEndUnresolved, $movedFrom, $songIntroduction);
        }

        $decision = $this->wordPlacedEdge->place($evidence, $words, $window, $cues, $original, 'end', songEnds: false,
            closingLine: $songIntroduction['line'] ?? null, untied: ($songIntroduction['ties_to_sermon'] ?? null) === false);
        $decision = $besideSong ? $this->spokenEndTail->besideASong($decision) : $decision;
        $reason = isset($decision['candidate_anchors']) ? EdgeReason::AmbiguousCueAnchor : EdgeReason::WordPause;
        $sentenceCheck = null;
        if ($reason === EdgeReason::WordPause) {
            [$decision, $sentenceCheck] = $this->sentenceCheckedEdge->apply($evidence, $cues, $words, $window, $original, 'end', $decision);
            $reason = $sentenceCheck['moved'] ?? false ? EdgeReason::SentenceCheck : $reason;
        }
        if (! $besideSong && $reason === EdgeReason::WordPause && ! ($sentenceCheck['asked'] ?? false)) {
            $decision = $this->sentenceStop->onTo($evidence, $cues, $words, $original, $decision);
        }

        $levels = $evidence->levels();
        $decision = $this->wordHeardElsewhere->before($this->spokenEndTail->after($decision), $evidence->heardWords(spokenOnly: true), $levels);
        if ($besideSong && $thoughtComplete) {
            $decision = $this->nextLine->before($decision, $cues, $songIntroduction, DecodedWords::withWindow($words, $window), $levels);
        }
        $decision = $this->nextWordSound->before($decision, $levels);
        $decision = $this->lastWordSounds->after($this->lastWordSounds->beforeWordInside($decision, $levels), $levels);

        $unplaced = ! $thoughtComplete || ($decision['end_by_sound']['continuous_sound'] ?? false)
            || (! $besideSong && $reason === EdgeReason::WordPause && $this->sentenceStop->stopsInsideASentence($decision, $original));

        return WordPlacedEdge::placed($index, 'end', $original, $words, $window, $decision, $unplaced ? EdgeReason::SpokenEndUnresolved : $reason,
            $sentenceCheck, $movedFrom, $songIntroduction);
    }
}
