<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Actions\HoldSectionForContentReview;
use App\Data\ChurchServiceTranscript;
use App\Data\ServiceSectionMetadata;
use App\Enums\ContentHoldCheck;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\SectionPublication\SongLyricsOutsideSection;
use App\Services\ChurchService\SectionPublication\SongPublicationBoundaryEvidenceService;
use App\Services\Media\Audio\ServiceTranscriptRepetitionScreen;
use App\Services\Song\SongLyricIdentityCheck;
use App\Support\SectionReviewFlagPolicy;
use App\Support\SongPublicationReviewHold;
use Carbon\CarbonImmutable;

/**
 * Re-run, after a repair, the check that found each content hold, and clear the
 * holds it no longer finds.
 *
 * Operator ruling 2026-09-23. The 181 content holds were made by mechanical
 * checks, not by anyone listening, so the check that made a hold can usually
 * re-test it; leaving every one for a person to clear left 1287's two "wrong song"
 * holds standing on content its re-transcription had already repaired.
 *
 * **Only when the evidence changes.** A record is re-checked only when the transcript
 * its check read has been rewritten since — its `transcript_sha256` differs from the
 * stored transcript's, or is {@see self::SUPERSEDED} — or, for a lyric comparison, when
 * the section is now bound to a different song. A record with no fingerprint was found
 * on a transcript nobody could read, so whether it has been repaired is unknown and it
 * is left for a person. A failed re-check records the fingerprint and binding it read,
 * so it is not repeated until one of them changes.
 *
 * **Never weaker than what raised it.** Clearing re-runs the code check, so a hold is
 * recheckable only when that check is at least as strict as whatever found it. Short
 * loops and cadence hallucinations sit below the repetition screen's floors and were
 * confirmed against the source audio, so they are {@see ContentHoldCheck::SourceAudio},
 * not {@see ContentHoldCheck::LoopScreen}. A loop hold clears only when the screen finds
 * no block in the section at all, where the song-loop census needed half of it; a lyric
 * hold clears only on {@see SongLyricIdentityCheck::confirms()}, the census scorer's
 * positive reading of the bound song.
 *
 * **Boundary holds on songs (2026-12-17).** A song clip the §4.1b census found leaving out
 * its own verses is re-tested by {@see SongLyricsOutsideSection}, built from that census, once
 * a re-detection has moved its span — and only where that check sees the defect at the held
 * span and the clip still contains it ({@see self::lyricEdges()}). Every other boundary hold
 * is a judgement and stays.
 *
 * Otherwise only {@see ContentHoldCheck::isRecheckable()} checks run. Decisions and
 * judgements stay live until someone re-decides them, and the section stays held
 * while any record does. It runs after structure detection and again after song
 * matching, so a lyric comparison reads the run's settled bindings.
 */
class ContentHoldRechecker
{
    /** The transcript the hold was found on is known to have been replaced since. */
    public const SUPERSEDED = 'superseded';

    /** How far a span must move, in seconds, before a boundary hold's span counts as changed. */
    private const SPAN_TOLERANCE_SECONDS = 0.5;

    /**
     * The share of the held span the current span must still contain. A clip that left out
     * verses is repaired by growing over them; one that no longer contains what the hold was
     * found on is other content (989, 2026-12-17: a joined-songs hold carried to the next song).
     */
    private const HELD_CONTENT_KEPT_SHARE = 0.9;

    public function __construct(
        private readonly ServiceTranscriptRepetitionScreen $repetitionScreen,
        private readonly SongLyricIdentityCheck $lyricIdentity,
        private readonly SongPublicationBoundaryEvidenceService $boundaryEvidence,
    ) {}

    /**
     * @param  bool  $dryRun  Run the checks and count, but write nothing
     * @return array{cleared: int, kept: int}
     */
    public function recheck(MediaProcessingLog $run, bool $dryRun = false): array
    {
        $outcome = ['cleared' => 0, 'kept' => 0];

        $contents = $run->storedServiceTranscriptContents();

        if ($contents === null) {
            return $outcome;
        }

        $fingerprint = hash('sha256', $contents);
        $transcript = $this->decode($contents);

        if ($transcript === null) {
            return $outcome;
        }

        $sections = $run->serviceSections()->with('churchServiceItem')->get()
            ->filter(static fn (ServiceSection $section): bool => HoldSectionForContentReview::isHeld($section->metadata->reviewFlags ?? []));

        foreach ($sections as $section) {
            $sectionOutcome = $this->recheckSection($section, $transcript, $fingerprint, $dryRun);
            $outcome['cleared'] += $sectionOutcome['cleared'];
            $outcome['kept'] += $sectionOutcome['kept'];
        }

        return $outcome;
    }

    /**
     * @return array{cleared: int, kept: int}
     */
    private function recheckSection(ServiceSection $section, ChurchServiceTranscript $transcript, string $fingerprint, bool $dryRun): array
    {
        $outcome = ['cleared' => 0, 'kept' => 0];
        $metadata = $section->metadata?->toArray() ?? [];
        $records = HoldSectionForContentReview::holdsIn($metadata);
        $now = CarbonImmutable::now()->toIso8601String();

        foreach ($records as $index => $record) {
            $check = ContentHoldCheck::tryFrom(is_string($record['found_by'] ?? null) ? $record['found_by'] : '');

            if (! HoldSectionForContentReview::isLive($record)
                || $check === null
                || ! $this->canRetest($check, $section)
                || ! $this->evidenceChanged($record, $check, $section, $fingerprint)) {
                continue;
            }

            [$passes, $detail] = $this->run($check, $section, $transcript, $record);

            if ($passes) {
                $records[$index] = [...$record, 'cleared_at' => $now, 'cleared_by' => $check->value, 'cleared_reason' => $detail];
                $outcome['cleared']++;

                continue;
            }

            $records[$index] = [
                ...$record,
                'rechecked_at' => $now,
                'recheck_result' => $detail,
                'transcript_sha256' => $fingerprint,
                'song_id' => $section->resolvedSongId(),
                ...($check === ContentHoldCheck::Boundary ? ['rechecked_span' => self::spanOf($section)] : []),
            ];
            $outcome['kept']++;
        }

        if ($dryRun || $outcome === ['cleared' => 0, 'kept' => 0]) {
            return $outcome;
        }

        $metadata[HoldSectionForContentReview::METADATA_KEY] = $records;

        $stillHeld = array_filter($records, HoldSectionForContentReview::isLive(...)) !== [];

        if (! $stillHeld) {
            $metadata['review_flags'] = array_values(array_diff($section->metadata->reviewFlags ?? [], [HoldSectionForContentReview::FLAG]));
        }

        $keepsPublicationHold = SongPublicationReviewHold::keepsHold($section, $metadata);
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        $section->needs_manual_review = SectionReviewFlagPolicy::requiresManualReview(
            $section->section_type,
            is_array($metadata['review_flags'] ?? null) ? $metadata['review_flags'] : [],
            is_string($metadata['sermon_reference'] ?? null) ? $metadata['sermon_reference'] : null,
        ) || $keepsPublicationHold;
        $section->save();

        return $outcome;
    }

    /**
     * Whether the evidence the check reads has changed since the record last read it.
     *
     * A record with no fingerprint was found on a transcript nobody could read, so
     * whether it has been repaired is unknown and it waits for a person. Otherwise the
     * transcript being rewritten is a change. A lyric comparison also reads the song
     * the section is bound to, so a binding decision is a change too; a record from
     * before bindings were recorded has not read one, and is checked once.
     *
     * @param  array<string, mixed>  $record
     */
    private function evidenceChanged(array $record, ContentHoldCheck $check, ServiceSection $section, string $fingerprint): bool
    {
        if ($check === ContentHoldCheck::Boundary) {
            return $this->spanChanged($record, $section);
        }

        if (! is_string($record['transcript_sha256'] ?? null)) {
            return false;
        }

        if ($record['transcript_sha256'] !== $fingerprint) {
            return true;
        }

        return $check === ContentHoldCheck::LyricComparison
            && (! array_key_exists('song_id', $record) || $record['song_id'] !== $section->resolvedSongId());
    }

    /**
     * Whether a code check can re-test a hold of this kind on this section.
     *
     * Beyond the recheckable checks, a boundary hold on a song can be re-tested by the
     * lyric-edge check, but only where {@see self::lyricEdges()} first proves that check sees
     * the defect at the span the hold was found on. Most boundary holds are judgements no
     * check can see, so {@see ContentHoldCheck::isRecheckable()} stays false for them.
     */
    private function canRetest(ContentHoldCheck $check, ServiceSection $section): bool
    {
        return $check->isRecheckable()
            || ($check === ContentHoldCheck::Boundary && $section->section_type === ServiceSectionType::Song);
    }

    /**
     * A boundary hold is about the span it was found on, so the evidence that changes is the
     * span: moved by a re-detection since the hold, or since its last failed re-check.
     *
     * @param  array<string, mixed>  $record
     */
    private function spanChanged(array $record, ServiceSection $section): bool
    {
        $read = is_array($record['rechecked_span'] ?? null)
            ? $record['rechecked_span']
            : ['start' => $record['start_time'] ?? null, 'end' => $record['end_time'] ?? null];

        if (! is_numeric($read['start'] ?? null) || ! is_numeric($read['end'] ?? null)) {
            return false;
        }

        return abs((float) $read['start'] - (float) $section->start_time) > self::SPAN_TOLERANCE_SECONDS
            || abs((float) $read['end'] - (float) $section->end_time) > self::SPAN_TOLERANCE_SECONDS;
    }

    /**
     * @return array{start: float, end: float}
     */
    private static function spanOf(ServiceSection $section): array
    {
        return ['start' => (float) $section->start_time, 'end' => (float) $section->end_time];
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array{0: bool, 1: string}
     */
    private function run(ContentHoldCheck $check, ServiceSection $section, ChurchServiceTranscript $transcript, array $record): array
    {
        return match ($check) {
            ContentHoldCheck::LoopScreen => $this->loopScreen($section, $transcript),
            ContentHoldCheck::LyricComparison => $this->lyricComparison($section, $transcript),
            ContentHoldCheck::Boundary => $this->lyricEdges($section, $record),
            default => [false, "{$check->value} is not a check in code."],
        };
    }

    /**
     * The repetition screen over the rewritten transcript finds no block inside the
     * section. Songs are judged the same way: a chorus that repeats keeps its hold,
     * which costs a look, where reading the chorus as clean could release a loop.
     *
     * @return array{0: bool, 1: string}
     */
    private function loopScreen(ServiceSection $section, ChurchServiceTranscript $transcript): array
    {
        $blocks = $this->repetitionScreen->within(
            $this->repetitionScreen->screen($transcript),
            [['start' => (float) $section->start_time, 'end' => (float) $section->end_time]],
        );

        return $blocks === []
            ? [true, 'The repetition screen finds no loop inside the section in the rewritten transcript.']
            : [false, sprintf('The repetition screen still finds %d block(s) inside the section.', count($blocks))];
    }

    /**
     * The section's sung words positively name its bound song, read by the scorer that
     * raised the lyric holds ({@see SongLyricIdentityCheck}, the ported 09-14 census rule).
     *
     * It clears on {@see SongLyricIdentityCheck::confirms()}, never on the absence of a
     * contradiction: Whisper drops much singing, and a reading too thin to contradict the
     * binding is too thin to vouch for it.
     *
     * @return array{0: bool, 1: string}
     */
    private function lyricComparison(ServiceSection $section, ChurchServiceTranscript $transcript): array
    {
        $boundSongId = $section->resolvedSongId();

        if ($boundSongId === null) {
            return [false, 'The section is bound to no song, so its lyrics have nothing to agree with.'];
        }

        $assessment = $this->lyricIdentity->assess($transcript, (float) $section->start_time, (float) $section->end_time, $boundSongId);

        if (SongLyricIdentityCheck::confirms($assessment)) {
            return [true, sprintf('The sung words now name the bound song (#%d) with %d shared word pairs.', $boundSongId, $assessment['bound_score']['word_pairs'])];
        }

        return [false, match (true) {
            $assessment['verdict'] === SongLyricIdentityCheck::CONTRADICTED => sprintf('The sung words still name song #%d, not the bound #%d.', (int) $assessment['rival_song_id'], $boundSongId),
            $assessment['verdict'] === SongLyricIdentityCheck::INSUFFICIENT_WORDS => sprintf('The transcript heard %d distinct sung words, too few to name any song.', $assessment['words']),
            default => sprintf('The sung words do not clearly name the bound song #%d (%d shared word pairs).', $boundSongId, $assessment['bound_score']['word_pairs']),
        }];
    }

    /**
     * A song clip that left out verses of its own song, re-tested by the check built from the
     * census that raised those holds ({@see SongLyricsOutsideSection}, 2026-09-14/15).
     *
     * It clears only when the current span still contains the content the hold was found on,
     * the check finds the song's lyrics outside that held span, and it finds none outside the
     * current span. A hold the check cannot see at its own span
     * (a missing opening it did not catch, speech absorbed, a benediction kept) is a judgement
     * the check cannot vouch for, and stays.
     *
     * @param  array<string, mixed>  $record
     * @return array{0: bool, 1: string}
     */
    private function lyricEdges(ServiceSection $section, array $record): array
    {
        $held = clone $section;
        $held->start_time = (float) $record['start_time'];
        $held->end_time = (float) $record['end_time'];
        $held->duration = $held->end_time - $held->start_time;
        $kept = max(0.0, min($held->end_time, (float) $section->end_time) - max($held->start_time, (float) $section->start_time));

        if ($held->duration <= 0.0 || $kept / $held->duration < self::HELD_CONTENT_KEPT_SHARE) {
            return [false, sprintf('The section no longer holds the content the hold was found on (%.1f-%.1f s), so only a person can say whether it was repaired.', $held->start_time, $held->end_time)];
        }

        $then = $this->boundaryEvidence->lyricsOutsideRisks($held);
        $now = $this->boundaryEvidence->lyricsOutsideRisks($section);

        if ($then === null || $now === null) {
            return [false, 'The transcript or the sound cannot be read, so the lyric-edge check cannot run.'];
        }

        if ($then === []) {
            return [false, sprintf('The lyric-edge check does not see this defect at the held span %.1f-%.1f s, so it cannot vouch for a repair.', $held->start_time, $held->end_time)];
        }

        if ($now !== []) {
            return [false, 'The lyric-edge check still finds the song sung outside the clip: '.implode(' ', $now)];
        }

        return [true, sprintf(
            'The lyric-edge check found the song sung outside the held span %.1f-%.1f s and finds none outside the current span %.1f-%.1f s.',
            $held->start_time,
            $held->end_time,
            (float) $section->start_time,
            (float) $section->end_time,
        )];
    }

    private function decode(string $contents): ?ChurchServiceTranscript
    {
        try {
            $transcript = ChurchServiceTranscript::fromArray(json_decode($contents, true, 512, JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            return null;
        }

        return $transcript->isEmpty() ? null : $transcript;
    }
}
