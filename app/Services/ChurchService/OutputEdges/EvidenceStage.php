<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\DependentSongOpening;
use App\Services\ChurchService\SongEndSpeechOnset;
use App\Services\ChurchService\SongMusicEdges;
use App\Services\ChurchService\SongStartGap;
use App\Services\ChurchService\SongTailSpeechOnset;

/**
 * What a rule can ask for, in the order it is worth gathering. Each kind is asked of a cut the kinds before it place, so
 * gathering a later one first would pay for evidence at a cut that is about to move.
 */
enum EvidenceStage: string
{
    /** Where a sermon beside a song ends (K16), which says where its last words are decoded. */
    case SermonEnd = 'song_introduction';

    /** The words at every edge, and before every spoken start. */
    case Words = 'words';

    /** A song's tail in overlapping windows (RA3 fix b). */
    case SongTail = 'song_tails';

    /** When the music plays, to a tenth of a second ({@see SongMusicEdges}). */
    case HeldNotes = 'sustained_notes';

    /** The linking announcement a song opens on. */
    case DependentOpening = 'dependent_openings';

    /** The talking just before a song's music, once the dependent openings have placed its start. */
    case SongStart = 'song_starts';

    /** The speech on a song's cut (RA3, heard 11-07), and over its last note (E33). */
    case SongCut = 'song_fade_cuts';

    /** The voice and instruments around a song's cut, separated (E29, journey 4). */
    case SongStems = 'song_end_stems';

    /** @param array{start: float, end: float, window_rule?: string, ...<string, mixed>} $window */
    public static function ofWindow(array $window): self
    {
        return match ($window['window_rule'] ?? null) {
            SongTailSpeechOnset::RULE => self::SongTail,
            DependentSongOpening::RULE => self::DependentOpening,
            SongStartGap::RULE => self::SongStart,
            SongEndSpeechOnset::RULE => self::SongCut,
            default => self::Words,
        };
    }
}
