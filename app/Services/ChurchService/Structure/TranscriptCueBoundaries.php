<?php

declare(strict_types=1);

namespace App\Services\ChurchService\Structure;

use App\Data\ChurchServiceTranscript;
use App\Data\ServiceStructure;
use App\Data\ServiceStructureSection;
use App\Enums\ServiceSectionType;
use App\Services\ChurchService\TranscriptCueEvidence;
use App\Services\Media\Audio\AudioTimeline;

/** Restores displayed cue times and enforces speech-safe edges after all composition steps. */
class TranscriptCueBoundaries
{
    public const CHECK = 'shared_cue';

    public const FLAG = 'structure_shared_cue';

    public function apply(ServiceStructure $structure, ChurchServiceTranscript $transcript): ServiceStructure
    {
        $sections = [];
        foreach ($structure->sections as $section) {
            $notes = [];
            $start = $this->restore($section->startTime, 'start', $transcript, $notes);
            $end = $this->restore($section->endTime, 'end', $transcript, $notes);
            $sections[] = $section->withTimes($start, $end, array_values(array_diff($notes, $section->notes)));
        }
        // Restoration must not allocate a shared spoken line to either neighbouring item.
        foreach ($sections as $index => $section) {
            if ($index === 0 || $sections[$index - 1]->endTime <= $section->startTime) {
                continue;
            }
            $sections[$index - 1] = $sections[$index - 1]->withTimes($sections[$index - 1]->startTime, $structure->sections[$index - 1]->endTime);
            $sections[$index] = $section->withTimes($structure->sections[$index]->startTime, $section->endTime);
        }

        return $this->withSections($structure, array_values($sections));
    }

    /** @return array{structure: ServiceStructure, questions: list<array<string, mixed>>} */
    public function finish(ServiceStructure $structure, ChurchServiceTranscript $transcript): array
    {
        $sections = $structure->sections;
        $starts = $ends = [];
        foreach ($sections as $index => $section) {
            $starts[$index] = $this->outsideCue($section->startTime, 'start', $transcript);
            $ends[$index] = $this->outsideCue($section->endTime, 'end', $transcript);
        }
        foreach ($sections as $index => $right) {
            if ($index > 0 && $ends[$index - 1] > $starts[$index]) {
                // Preserve the section join. Both cuts will include this cue independently.
                $ends[$index - 1] = $sections[$index - 1]->endTime;
                $starts[$index] = $right->startTime;
            }

            if ($index > 0 && $this->hymnAfterTheSermon($right)) {
                $starts[$index] = $right->startTime;
            }
        }
        foreach ($sections as $index => $section) {
            $notes = [];
            if ($starts[$index] !== $section->startTime || $ends[$index] !== $section->endTime) {
                $notes[] = sprintf('Final cue-safe edges %.3f–%.3fs → %.3f–%.3fs.', $section->startTime, $section->endTime, $starts[$index], $ends[$index]);
            }
            $flags = array_values(array_diff($section->reviewFlags, [self::FLAG]));
            $sections[$index] = $section->withTimes($starts[$index], $ends[$index], $notes)->withoutReviewFlags()->withReviewFlags($flags);
        }

        return ['structure' => $this->withSections($structure, $sections), 'questions' => []];
    }

    /**
     * Clamp a silence proposal to the speech-free interval surrounding this edge. A line too long
     * for its words over music, running across a spoken item's edge, is the music's, not speech the
     * edge must keep whole: 1311's baptism snapped on to the end of a 30 s "Thank you." written
     * over the song after it (canary 13). A song keeps such a line: it is the song's own.
     *
     * A proposal past the next item's first line goes back to the section's own outermost line, but
     * not across music the transcript could not see: no line there is no evidence the section has
     * ended. 1294's "From Heaven You Came" was transcribed to 196 and unobservable from there to the
     * prayer at 366; the pull-back to 196 cut 134 s of the song away, and the sound left over became a
     * second song (operator 11-05: "one song, one clip"). The edge keeps the window's music, up to
     * the last window that reads as music (1294: 330, before the prayer's untranscribed opening), and
     * no further: 1138's window after a 33 s introduction is five minutes of near-nothing and then
     * speech, which no song owns.
     */
    public function snapEdge(ServiceStructureSection $section, float $proposal, string $edge, ChurchServiceTranscript $transcript, ?AudioTimeline $timeline = null): float
    {
        $time = $edge === 'end' ? $section->endTime : $section->startTime;
        $contained = array_values(array_filter($transcript->cues, static fn (array $cue): bool => $cue['start'] < $section->endTime && $cue['end'] > $section->startTime
            && ! ($section->type !== ServiceSectionType::Song && $cue['start'] < $time && $cue['end'] > $time && TranscriptCueEvidence::isTimingSuspect($cue, $timeline))));
        $boundary = $contained === [] ? $time : ($edge === 'end' ? max(array_column($contained, 'end')) : min(array_column($contained, 'start')));
        $proposal = $edge === 'end' ? max($boundary, $proposal) : min($boundary, $proposal);
        foreach ($transcript->cues as $cue) {
            if ($edge === 'end' && $cue['start'] >= $boundary && $proposal > $cue['start']) {
                $proposal = $this->throughUnobservedMusic($boundary, $cue['start'], $transcript, $timeline);
            }
            if ($edge === 'start' && $cue['end'] <= $boundary && $proposal < $cue['end']) {
                $proposal = $this->backThroughUnobservedMusic($cue['end'], $boundary, $transcript, $timeline);
            }
        }

        return $proposal;
    }

    /**
     * Where an end pulled back from a later line stops: the section's last line, or the end of the
     * last music inside an unobservable window between that line and the later one.
     */
    private function throughUnobservedMusic(float $lastLineEnd, float $nextLineStart, ChurchServiceTranscript $transcript, ?AudioTimeline $timeline): float
    {
        if ($timeline === null) {
            return $lastLineEnd;
        }
        $end = $lastLineEnd;
        foreach ($transcript->unobservableWindows as $window) {
            $from = max($window['start'], $lastLineEnd);
            $to = min($window['end'], $nextLineStart);
            $music = $to > $from ? $timeline->lastMusicEnd($from, $to) : null;
            $end = $music === null ? $end : max($end, $music);
        }

        return $end;
    }

    /** The mirror of {@see self::throughUnobservedMusic()} for a start pushed forward past an earlier line. */
    private function backThroughUnobservedMusic(float $previousLineEnd, float $firstLineStart, ChurchServiceTranscript $transcript, ?AudioTimeline $timeline): float
    {
        if ($timeline === null) {
            return $firstLineStart;
        }
        $start = $firstLineStart;
        foreach ($transcript->unobservableWindows as $window) {
            $from = max($window['start'], $previousLineEnd);
            $to = min($window['end'], $firstLineStart);
            $music = $to > $from ? $timeline->firstMusicStart($from, $to) : null;
            $start = $music === null ? $start : min($start, $music);
        }

        return $start;
    }

    /**
     * @param  'start'|'end'  $edge
     * @param  list<string>  $notes
     */
    private function restore(float $time, string $edge, ChurchServiceTranscript $transcript, array &$notes): float
    {
        if ($time !== floor($time)) {
            return $time;
        }
        $matches = array_values(array_filter($transcript->cues, static fn (array $cue): bool => floor($cue[$edge]) === $time));
        if ($matches === []) {
            $notes[] = sprintf('%s cue boundary %.3fs has 0 matching cues; final cue safety will check it.', ucfirst($edge), $time);

            return $time;
        }
        $exact = $edge === 'end' ? max(array_column($matches, $edge)) : min(array_column($matches, $edge));
        $notes[] = sprintf('%s restored from displayed cue time %.3fs to exact cue %s %.3fs (%d matching cues).', ucfirst($edge), $time, $edge, $exact, count($matches));

        return $exact;
    }

    /**
     * Whether a song's start stays inside the line it falls in rather than taking the whole line:
     * a start {@see SongSpeechEdges} trimmed off the hymn announcement after the sermon or its
     * closing prayer, which neither holds (operator, 2026-10-28). Until 2026-12-16 the section
     * before ran on to such a song, so this edge was a join and kept; widening it instead moved 31
     * stored closing hymns earlier by up to 27 s. Every other song still takes the whole line.
     */
    private function hymnAfterTheSermon(ServiceStructureSection $section): bool
    {
        return $section->type === ServiceSectionType::Song && SongSpeechEdges::leavesAnnouncementOut($section);
    }

    /** @param 'start'|'end' $edge */
    private function outsideCue(float $time, string $edge, ChurchServiceTranscript $transcript): float
    {
        do {
            $before = $time;
            foreach ($transcript->cues as $cue) {
                if ($cue['start'] < $time && $cue['end'] > $time) {
                    $time = $edge === 'end' ? max($time, $cue['end']) : min($time, $cue['start']);
                }
            }
        } while ($time !== $before);

        return $time;
    }

    /** @param list<ServiceStructureSection> $sections */
    private function withSections(ServiceStructure $structure, array $sections): ServiceStructure
    {
        return ServiceStructure::fromSections($sections, $structure->notes, $structure->model, $structure->summary, $structure->notices, $structure->chapterMarkers, $structure->sermonAbsence);
    }
}
