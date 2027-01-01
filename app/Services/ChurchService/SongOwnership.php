<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\SectionPublication\SongLyricsOutsideSection;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\SustainedNotesTrack;

/**
 * Bracket a lyric by spoken cues, without reading a proposed cut.
 * The returned window still needs SongMusicTrace to locate the notes.
 *
 * @phpstan-type Anchors array{list<array{float,float}>, list<array{float,float,int}>, list<array{float,float}>}
 * @phpstan-type Window array{status: string, from: ?float, until: ?float, speech_onset?: float, lyrics_sha256: string, anchors: int}
 */
class SongOwnership
{
    /** @return Window */
    public static function window(OutputEdgeEvidence $evidence, ServiceSection $section): array
    {
        [$lyrics, $anchors] = $evidence->once(self::class, static function () use ($evidence): array {
            $lyrics = [];
            foreach ($evidence->songSections() as $song) {
                $lyrics[$song->id] = $evidence->lyricsOf($song);
            }
            $timeline = $evidence->timeline();
            $notes = $evidence->sustainedNotes();

            return [$lyrics, $timeline === null || $notes === null ? null : self::anchors($lyrics, $evidence->cues(), $timeline, $notes)];
        });

        return self::between($section->id, $lyrics, $anchors);
    }

    /**
     * @param  array<int, ?string>  $lyrics  Lyrics by section in service order
     * @param  list<array{start:float, end:float, text:string}>  $cues
     * @return Window
     */
    public static function infer(int $id, array $lyrics, array $cues, ?AudioTimeline $timeline, ?SustainedNotesTrack $notes): array
    {
        return self::between($id, $lyrics, $timeline === null || $notes === null ? null : self::anchors($lyrics, $cues, $timeline, $notes));
    }

    /**
     * @param  array<int, ?string>  $lyrics
     * @param  list<array{start:float, end:float, text:string}>  $cues
     * @return Anchors
     */
    private static function anchors(array $lyrics, array $cues, AudioTimeline $timeline, SustainedNotesTrack $notes): array
    {
        $owners = [];
        foreach ($lyrics as $key => $text) {
            foreach (SongLyricsOutsideSection::wordPairs($text) as $pair => $_) {
                $owners[$pair][] = $key;
            }
        }
        $speech = $sung = $mixed = [];
        foreach ($cues as $cue) {
            $a = $cue['start'];
            $b = $cue['end'];
            if ($a < 0 || $b <= $a || $b > min($timeline->end(), $notes->audioSeconds)) {
                continue;
            }
            $pairs = SongLyricsOutsideSection::wordPairs($cue['text']);
            if ($pairs === []) {
                continue;
            }
            $music = $timeline->musicShare($a, $b);
            $talk = $timeline->speechShare($a, $b);
            if ($music === 0.0 && $talk > 0.0 && $notes->shareHeard($a, $b) === 0.0) {
                $speech[] = [$a, $b];

                continue;
            }
            $window = $timeline->windows[$timeline->windowAt($a) ?? -1] ?? null;
            if ($window !== null && $window['speech'] > $window['music'] && $window['music'] >= AudioTimeline::MUSIC_CUTOFF
                && count($pairs) >= 2 && array_intersect_key($pairs, $owners) === []) {
                $mixed[] = [$a, $b];
            }
            if ($music === 0.0 || $talk > 0.0 || $notes->shareHeard($a, $b) === 0.0) {
                continue;
            }
            $matches = [];
            foreach ($pairs as $pair => $_) {
                if (isset($owners[$pair]) && count($owners[$pair]) === 1) {
                    $matches[] = $owners[$pair][0];
                }
            }
            // Require distinct corroborating pairs, as in SongLyricsOutsideSection.
            if (count($matches) >= 2 && count(array_unique($matches)) === 1) {
                $sung[] = [$a, $b, $matches[0]];
            }
        }

        return [$speech, $sung, $mixed];
    }

    /**
     * @param  array<int, ?string>  $lyrics
     * @param  Anchors|null  $anchors
     * @return Window
     */
    private static function between(int $id, array $lyrics, ?array $anchors): array
    {
        $held = ['from' => null, 'until' => null, 'lyrics_sha256' => hash('sha256', serialize($lyrics)), 'anchors' => 0];
        if (! trim($lyrics[$id] ?? '')) {
            return ['status' => 'missing_lyrics', ...$held];
        }
        if ($anchors === null) {
            return ['status' => 'missing_evidence', ...$held];
        }

        $order = array_flip(array_keys($lyrics));
        [$speech, $sung, $mixed] = $anchors;
        $own = array_values(array_filter($sung, static fn (array $line): bool => $line[2] === $id));
        if ($own === []) {
            return ['status' => 'no_unique_lyrics', ...$held];
        }
        $held['anchors'] = count($own);
        $first = min(array_column($own, 0));
        $last = max(array_column($own, 1));
        $from = $until = null;
        foreach ($speech as [$a, $b]) {
            if ($b <= $first) {
                $from = max($from ?? $b, $b);
            } elseif ($a >= $last) {
                $until = min($until ?? $a, $a);
            } else {
                return ['status' => 'interrupted_lyrics', ...$held];
            }
        }
        if ($from === null || $until === null) {
            return ['status' => 'unbounded', ...$held];
        }
        foreach ($sung as [$a, $b, $other]) {
            if ($other === $id) {
                continue;
            }
            if ($a < $until && $b > $from) {
                return ['status' => 'ambiguous_songs', ...$held];
            }
            if (($order[$other] < $order[$id]) !== ($b <= $from)) {
                return ['status' => 'out_of_order', ...$held];
            }
        }

        // A non-lyric phrase running straight into confirmed speech may begin
        // in the preceding music window. It cannot supply a divider by itself.
        foreach ($mixed as [$a, $b]) {
            if ($a >= $last && $a < $until && $b === $until) {
                $held['speech_onset'] = $until = $a;
                break;
            }
        }

        return [...$held, 'status' => 'attributed', 'from' => $from, 'until' => $until];
    }
}
