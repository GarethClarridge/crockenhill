<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\TranscriptCueEvidence;
use App\Services\Media\Audio\AudioTimeline;

/** The first speech after a song, by the transcript's lines, and the songs either side of it. */
class SpeechAfterSong
{
    /** A cue mostly below the run's threshold is whisper hearing words in silence (1028's "Thank you."). */
    private const SILENT_CUE_SHARE = 0.8;

    public function __construct(
        private readonly SungWords $sungWords,
    ) {}

    /**
     * The speech that ends a song, as its end rule reads it: the first cue after it that can be, in the run's own levels,
     * timeline and sections.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{start: float, end: float, text: string}|null
     */
    public function after(OutputEdgeEvidence $evidence, array $cues, float $end, ?SoundLevels $levels, ?AudioTimeline $timeline): ?array
    {
        return $this->speechAfterSong($cues, $end, $levels, $timeline, $this->sungWords->singingStops($timeline, $end), $this->songAfter($this->songStarts($evidence), $end) !== null);
    }

    /**
     * The first cue after a song that can be its speech: one with words, not whisper hearing words
     * in silence, starting at or just before the song's end, or, where the classifier hears the
     * singing stop inside the section, after that, starting in a window that holds speech (B3). A cue too
     * long for its words ({@see TranscriptCueEvidence::isTimingSuspect()}) can be the speech, but
     * only its heard words say where it starts.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{from: float, speech_by: float, speech_alone_from: float|null, inside: bool}|null  $singing
     * @param  bool  $songFollows  The next section is a song, whose opening lyric bounds this one
     * @return array{start: float, end: float, text: string}|null
     */
    public function speechAfterSong(array $cues, float $end, ?SoundLevels $levels, ?AudioTimeline $timeline = null, ?array $singing = null, bool $songFollows = false): ?array
    {
        $from = $singing !== null && $singing['inside'] ? min($singing['from'], $end - EdgeTimings::SONG_END_LEAD) : $end - EdgeTimings::SONG_END_LEAD;
        $after = array_values(array_filter($cues, static fn (array $cue): bool => $cue['start'] >= $from
            && $cue['start'] <= $end + EdgeTimings::SONG_END_REACH && TranscriptCueEvidence::hasWords($cue)));
        usort($after, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        foreach ($after as $cue) {
            if (! $songFollows && $cue['start'] >= $end - EdgeTimings::SONG_END_LEAD && $this->cueIsOnlyMusic($cue, $timeline)) {
                continue;
            }
            // Inside the section a cue is speech only where it starts in speech: 1311 §4931's last
            // sung line ran on into a window the classifier half-hears as speech.
            if ($cue['start'] < $end - EdgeTimings::SONG_END_LEAD) {
                $window = $timeline?->windowAt($cue['start']);

                if ($window === null || $timeline->windows[$window]['speech'] < AudioTimeline::SPEECH_CUTOFF) {
                    continue;
                }
            }

            if ($levels === null) {
                return $cue;
            }

            $inside = array_filter($levels->samples, static fn (array $sample): bool => $sample['time'] >= $cue['start'] && $sample['time'] < $cue['end']);
            $silent = array_filter($inside, static fn (array $sample): bool => $sample['rms'] < $levels->threshold);

            if ($inside === [] || count($silent) / count($inside) < self::SILENT_CUE_SHARE) {
                return $cue;
            }
        }

        return null;
    }

    /**
     * A lyric beyond a song's recorded edge is still singing (1291's "Your goodness…").
     * Require complete classifier coverage, music, and no speech anywhere in the cue; an early
     * speech cue spanning the transition must still be decoded at its own onset. Not asked when
     * a song follows: there the next song's first lyric bounds this one, and skipping it moved
     * 13 song ends, heard 10-20 as better twice and worse three times.
     *
     * @param  array{start: float, end: float, text: string}  $cue
     */
    private function cueIsOnlyMusic(array $cue, ?AudioTimeline $timeline): bool
    {
        if (count(TranscriptCueEvidence::tokens($cue['text'])) < 4) {
            return false;
        }
        $windows = array_values(array_filter($timeline->windows ?? [], static fn (array $window): bool => $window['end'] > $cue['start'] && $window['start'] < $cue['end']));

        return $windows !== [] && $windows[0]['start'] <= $cue['start'] && $windows[array_key_last($windows)]['end'] >= $cue['end']
            && array_any($windows, static fn (array $window): bool => $window['music'] >= AudioTimeline::MUSIC_CUTOFF)
            && ! array_any($windows, static fn (array $window): bool => $window['speech'] >= AudioTimeline::SPEECH_CUTOFF);
    }

    /**
     * Each section's start in time order, and whether it is a song's.
     *
     * @return list<array{start: float, song: bool}>
     */
    public function songStarts(OutputEdgeEvidence $evidence): array
    {
        return array_values($evidence->sections()
            ->map(static fn (ServiceSection $section): array => ['start' => (float) $section->start_time, 'song' => $section->section_type === ServiceSectionType::Song])
            ->all());
    }

    /**
     * The start of the song a spoken end runs into: the next section to start, within a song
     * end's reach, when that section is a song. A spoken item between them keeps its own edge
     * (1117's hymn introduction is a section, not the sermon's stretch).
     *
     * @param  list<array{start: float, song: bool}>  $starts
     */
    public function songAfter(array $starts, float $end): ?float
    {
        foreach ($starts as $start) {
            if ($start['start'] >= $end - EdgeTimings::CUE_BOUNDARY_TOLERANCE) {
                return $start['song'] && $start['start'] <= $end + EdgeTimings::SONG_END_REACH ? $start['start'] : null;
            }
        }

        return null;
    }
}
