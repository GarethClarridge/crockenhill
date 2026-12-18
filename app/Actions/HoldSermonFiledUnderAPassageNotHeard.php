<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SermonReferenceProvenance;
use App\Models\Sermon;
use App\Services\Scripture\ScriptureReferenceResolver;
use App\Services\Sermon\SuspectRecordingHold;

/**
 * Hold a sermon whose filed passage is not the passage its audio was heard to preach (video plan
 * W19, check 2). Sermons 194 and 291 were filed as Ephesians 4 and 2 Corinthians 12 while their audio
 * preaches Matthew 14 and 1 Samuel 22.
 *
 * The filed passage is the sermon's reference where a person, a tag or an import set it. The heard
 * passage is the analysis's reference: the analysis prompt is given the transcript and the series
 * list only, never the sermon's reference, so the heard side is derived without sight of the filed
 * one. An opening reading is legitimate (899's carols: the analysis took Matthew 2 while the
 * preacher's text was 2 Corinthians 9:15), so a sermon is held only when no heard passage overlaps
 * the filed one and the transcript never names it either, as book and chapter
 * ({@see ScriptureReferenceResolver::namesPassage()}).
 *
 * It withdraws nothing and moves no cut; the hold is {@see SuspectRecordingHold}'s. Derived like
 * {@see FlagPublishedReferenceContradictsSermon}: each analysis raises or withdraws it, and a
 * reference that is missing or cannot be parsed on either side makes no claim. A recording cannot be
 * judged against a passage nobody filed.
 */
class HoldSermonFiledUnderAPassageNotHeard
{
    public const string CHECK = 'filed_passage_not_heard';

    public function __construct(
        private readonly ScriptureReferenceResolver $resolver,
        private readonly SuspectRecordingHold $holds,
    ) {}

    /**
     * @return 'raised'|'held'|'lifted'|'clear'|'no_claim'
     */
    public function __invoke(Sermon $sermon, ?string $heardReference, string $transcript): string
    {
        $verdict = $this->verdict($sermon, $heardReference, $transcript);

        if ($verdict === 'no_claim') {
            return 'no_claim';
        }

        if ($verdict === 'clear') {
            return $this->holds->lift($sermon, self::CHECK) ? 'lifted' : 'clear';
        }

        $filed = trim((string) $sermon->reference);
        $heard = trim((string) $heardReference);

        return $this->holds->raise($sermon, self::CHECK, ['key' => "{$filed}|{$heard}", 'filed' => $filed, 'heard' => $heard])
            ? 'raised'
            : 'held';
    }

    /**
     * What the check concludes, writing nothing: `hold` when no heard passage overlaps the filed one,
     * `clear` when the filed passage stands or was never a person's, `no_claim` when either side is
     * missing or cannot be parsed.
     *
     * @return 'hold'|'clear'|'no_claim'
     */
    public function verdict(Sermon $sermon, ?string $heardReference, string $transcript): string
    {
        $filed = trim((string) $sermon->reference);

        // A withdrawn sermon has no recording to judge; a reference the analysis wrote is its own
        // reading of this audio, so it can contradict nothing.
        if ($sermon->hasNoRecording()
            || in_array($sermon->reference_provenance, [SermonReferenceProvenance::AiAnalysis, SermonReferenceProvenance::Generated], true)
            || $filed === '') {
            return 'clear';
        }

        $heard = trim((string) $heardReference);

        if ($heard === '' || $this->resolver->normalize($filed) === null || $this->resolver->normalize($heard) === null) {
            return 'no_claim';
        }

        return $this->resolver->referencesOverlap($filed, $heard) || $this->resolver->namesPassage($transcript, $filed)
            ? 'clear'
            : 'hold';
    }
}
