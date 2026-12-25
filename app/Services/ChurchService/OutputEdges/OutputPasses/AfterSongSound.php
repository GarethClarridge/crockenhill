<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SongEnds\SongCutBefore;

/** A spoken start moved past the sound of the song before it. */
class AfterSongSound
{
    public function __construct(
        private readonly SongCutBefore $songCutBefore,
    ) {}

    /**
     * A spoken part starting as a song ends starts no earlier than the song's sound does, where the
     * song's own end rule found it stopping in silence, at speech, or fading out before speech it
     * knows follows: what plays before that is the song's outro. 1335's sermon opened on 12 s of
     * "Rock of Ages" and 1229's on "Creator God"'s outro, both joined straight from the reading
     * (operator listening, 2026-10-11). 1291's reading opened on its song's held last note, which the
     * decode heard as a pause between words; the song faded out at 1124.62, and the reading belongs
     * there (operator listening, 2026-10-29: "about 18:45"). Where a song fades out and the speech's
     * first words are smeared over its music, the speech starts where they were said
     * ({@see SongCutBefore::smearedOpening()}).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans  The spans as detection gave them
     * @param  list<array{start_time: float, end_time: float}>  $spans  The spans as placed
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputEdgeEvidence $evidence, array $cues, array $sectionSpans, array $spans, array &$audit): array
    {
        foreach ($sectionSpans as $index => $sectionSpan) {
            $original = (float) $sectionSpan['start_time'];
            $cut = $this->songCutBefore->at($evidence, $cues, $original);

            if ($cut === null) {
                continue;
            }

            ['song' => $song, 'decision' => $decision, 'smeared' => $smeared, 'time' => $time] = $cut;

            $span = $spans[$index] ?? null;

            if ($span === null || $time <= $span['start_time'] + EdgeTimings::CUE_BOUNDARY_TOLERANCE || $time >= $span['end_time']) {
                continue;
            }

            $placed = $span['start_time'];
            $spans[$index] = [...$span, 'start_time' => $time];
            $audit = EdgeDecision::amend($audit, $index, 'start', $original, $time, EdgeReason::AfterSongSound,
                ['after_song_sound' => ['section_id' => $song->id, 'reason' => $decision['reason'], 'placed_time' => $placed,
                    ...($smeared !== null && $smeared['time'] > (float) $decision['time'] ? ['song_cut' => (float) $decision['time'], 'smeared_opening' => $smeared] : [])]],
                keepsReason: true, whenNew: ['window' => $evidence->timingWindow($cues, (float) $song->end_time)]);
        }

        return $spans;
    }
}
