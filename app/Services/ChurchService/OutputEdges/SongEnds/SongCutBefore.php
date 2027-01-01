<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\TranscriptCueEvidence;

/** Where the song just before a start lets the next item begin. */
class SongCutBefore
{
    /** Seconds before a spoken part's start within which a song's end runs straight into it. */
    private const SONG_BEFORE_REACH = 2.0;

    public function __construct(
        private readonly SongEnd $songEnd,
    ) {}

    /**
     * Where the song just before a start lets the next item begin: the song's own end rule, the speech's
     * smeared opening, whichever is later. Null where no song ends within reach before the start, or its
     * end is no cut the next item may follow (the song keeps its last note up to the agreed speech, but
     * agreement can miss the speech's first word, 796's "Would you", so the next item still starts at the cut before it).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{song: ServiceSection, decision: array<string, mixed>, smeared: array<string, mixed>|null, time: float}|null
     */
    public function at(OutputEdgeEvidence $evidence, array $cues, float $original): ?array
    {
        $song = $evidence->songSections()->filter(static fn (ServiceSection $song): bool => (float) $song->start_time < $original
            && (float) $song->end_time >= $original - self::SONG_BEFORE_REACH && (float) $song->end_time <= $original + EdgeTimings::CUE_BOUNDARY_TOLERANCE)
            ->sortByDesc(static fn (ServiceSection $song): float => (float) $song->end_time)->first();

        if ($song === null) {
            return null;
        }

        $ending = $evidence->once('sound ends for the next item '.serialize([$song->id, $song->start_time, $song->end_time]), fn (): ?array => $evidence->unasked(fn (): ?array => $this->soundEnds($evidence, $cues, $song)));

        return $ending === null ? null : ['song' => $song, ...$ending];
    }

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{decision: array<string, mixed>, smeared: array<string, mixed>|null, time: float}|null
     */
    private function soundEnds(OutputEdgeEvidence $evidence, array $cues, ServiceSection $song): ?array
    {
        $songEnd = (float) $song->end_time;
        $window = $evidence->timingWindow($cues, $songEnd);
        // The gap after a song cut may contain noise that belongs to neither output.
        $decision = $this->songEnd->place($evidence, $cues, $window, $songEnd, $evidence->levels(), $evidence->timeline(), requireSustainedReturn: false,
            start: (float) $song->start_time);
        if ($decision !== null) {
            $decision = SongEnding::cutBeforeTheMove($decision);
        }

        if ($decision === null || EdgeReason::of($decision)?->placesTheNextItem() !== true) {
            return null;
        }

        // Only a fade leaves the speech's onset unestablished: silence or a heard onset already places it.
        $smeared = EdgeReason::of($decision) === EdgeReason::SongEndFade ? $this->smearedOpening($evidence, $decision['speech_cue'] ?? null) : null;

        return ['decision' => $decision, 'smeared' => $smeared, 'time' => max((float) $decision['time'], $smeared['time'] ?? 0.0)];
    }

    /**
     * Where a speech cue's first words were said when the decode smeared them over a song's fading
     * music: the first of its words heard at speaking pace, less the time the smeared words before it take to say
     * at the speaker's own pace ({@see DecodedWords::secondsPerLetter()}). 1250 §3131's reading opened on 3.5 s of music because
     * "Marlene" ran 4.4 s up to "is" (operator listening, 2026-10-29); 1216, 1235 and 1342 heard
     * either way. Null when the cue's first word is heard at speaking pace, is not heard reaching
     * the cue, or no later word of the cue is.
     *
     * @param  array{start: float, end: float, text: string}|null  $speech
     * @return array{time: float, heard: string, smeared: int}|null
     */
    private function smearedOpening(OutputEdgeEvidence $evidence, ?array $speech): ?array
    {
        if ($speech === null) {
            return null;
        }

        $tokens = TranscriptCueEvidence::tokens($speech['text']);
        $words = DecodedWords::merged(array_map(static fn (array $word): array => [...$word, 'window_start' => $word['start']], array_values(array_filter(
            $evidence->heardWords(),
            static fn (array $word): bool => $word['end'] >= $speech['start'] - EdgeTimings::SONG_END_LEAD && $word['start'] <= $speech['end'],
        ))));
        $at = 0;
        $smeared = 0;
        $letters = 0;

        foreach ($words as $word) {
            $heard = TranscriptCueEvidence::tokens($word['word']);

            if ($heard === [] || array_slice($tokens, $at, count($heard)) !== $heard) {
                continue;
            }

            $atSpeakingPace = $word['end'] - $word['start'] <= EdgeTimings::LONGEST_SPOKEN_WORD;

            if ($at === 0 && $atSpeakingPace) {
                return null;
            }

            $at += count($heard);

            if (! $atSpeakingPace) {
                $smeared++;
                $letters += DecodedWords::letters($word['word']);

                continue;
            }

            return ['time' => round($word['start'] - $letters * DecodedWords::secondsPerLetter($words, $word['start']), 3), 'heard' => $heard[0], 'smeared' => $smeared];
        }

        return null;
    }
}
