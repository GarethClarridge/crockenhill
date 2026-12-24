<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\SongEndOutro;

/** A song that ends once its sound has died away. */
class SoundDiesAway
{
    public function __construct(
        private readonly SongEndOutro $songEndOutro,
    ) {}

    /**
     * Whichever rule placed a song's end, the song ends once its sound has died away before it
     * ({@see SongEndOutro::whereTheSoundDiesAway()}, journey 4, heard 12-13 and 12-14). The stems are those banked
     * for the cut the evidence was prepared at ({@see SongEnding::cutBeforeTheMove()}), with or without the tail's window,
     * and the next item still starts at that cut. No lyric guard: nothing in the part cut holds at −65 dB in either
     * track, and the decoder's lyric words there were heard as not sung (1648, 2994, heard better cut, 12-14).
     *
     * @param  array<string, mixed>  $decision
     * @param  list<float>  $preparedAt  Other cuts the evidence may have been prepared at
     * @return array<string, mixed>
     */
    public function after(OutputEdgeEvidence $evidence, float $end, array $decision, array $preparedAt = []): array
    {
        $cut = (float) $decision['time'];
        $stems = null;
        foreach (array_unique([$cut, (float) SongEnding::cutBeforeTheMove($decision)['time'], ...$preparedAt]) as $preparedCut) {
            // Looked up under each name it may be banked by, not asked for: a song's end is separated once, at its own cut.
            $stems ??= $evidence->unasked(static fn (): ?array => $evidence->stems($preparedCut, $end) ?? $evidence->stems($preparedCut));
        }
        $removal = $decision['voice_removal'] ?? null;
        $ending = $stems === null ? null : $this->songEndOutro->whereTheSoundDiesAway($stems, $cut, $removal['from'] ?? null);
        if ($ending === null) {
            return $decision;
        }
        $moved = [...array_diff_key($decision, ['voice_removal' => true]), 'time' => $ending['time'], 'fade_out' => $ending['fade_out'],
            'sound_died_away' => ['audible_until' => $ending['audible_until'], 'replaced_time' => $cut, 'replaced_fade_out' => $decision['fade_out'] ?? null]];

        return $removal !== null && (float) $removal['from'] < $ending['time'] - 1e-6 ? [...$moved, 'voice_removal' => $removal] : $moved;
    }
}
