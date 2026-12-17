<?php

declare(strict_types=1);

namespace App\Services\Preacher;

use App\Data\SpeakerNamingVerdict;

/**
 * The speaker-naming rule (video plan §4.1f W12 step 5; register P9, P8).
 *
 * Written evidence names; the voice confirms. The two measurements behind that split:
 * text alone bound 2 of 10 checked mentions to the wrong day, and the voice alone is only
 * as good as its library, which cannot hold a visitor it has never heard. Each covers the
 * other's failure, so:
 *
 * - a written name for this exact service that the voice's closest confirmed speaker agrees
 *   with names the speaker;
 * - either alone is a ranked proposal, except that the voice alone names a COMMON speaker
 *   (many confirmed recordings) at or above a high similarity bar the operator has ruled.
 *   and clearly ahead of the next speaker. Everyone else is a recommendation: the voice is right
 *   about the common few about 99% of the time and about the rest far less;
 * - a written name the voice contradicts is a question, unless the voice alone qualifies to name a common
 *   speaker: then the voice outranks it. Ruled 2026-11-26 on 33 listened talk clips, 12 of them such conflicts,
 *   every one with the voice right and the written name wrong; for sermons it changes one recording and no
 *   confirmed sermon has a written name that contradicts its confirmed speaker. The same holds for a written
 *   name that matches no preacher record: 9 of 9 listened talks had the voice right (two of them possible
 *   visitors that were Laurie Everest), and the 5 sermons with such a name and a qualifying voice are all
 *   confirmed by ear as that voice. The earlier assumption that an unknown name means a visitor speaks was wrong;
 * - neither leaves the talk waiting (P8).
 *
 * A mention with no exact service is weaker still and never names, even when the voice
 * agrees. The rule is pure: it reads no database and writes nothing.
 */
class SpeakerNamingRule
{
    /**
     * P16 (12-17): how far a voice matching a talk the operator named by ear must lead the next speaker to
     * name someone with too few recordings to be common. Every such match in the five voice groups led by
     * more than 0.30; the common-speaker lead is 0.15.
     */
    public const NAMED_TALK_MIN_LEAD = 0.25;

    /**
     * @param  list<array{preacher_ids: list<int>, exact_service: bool, spoken_name: string}>  $written
     * @param  list<array{preacher_id: int, similarity: float, recordings?: int, named_talk?: bool}>  $voice  Best match first.
     */
    public function decide(array $written, array $voice): SpeakerNamingVerdict
    {
        $floor = (float) config('media-processing.speaker_identification.naming.agree_min_similarity', 0.80);
        $voiceTop = $voice[0] ?? null;
        $voiceUsable = $voiceTop !== null && $voiceTop['similarity'] >= $floor;
        $voiceIds = $voiceUsable ? array_column($voice, 'preacher_id') : [];

        $exactIds = $this->preacherIds($written, exact: true);
        $looseIds = $this->preacherIds($written, exact: false);
        $unresolved = $this->unresolvedNames($written);

        if ($exactIds !== []) {
            if (! $voiceUsable) {
                return $this->proposal($exactIds, $unresolved, 'text', $voiceTop, 'A written name for this service, with no voice evidence to confirm it.');
            }

            if (in_array($voiceTop['preacher_id'], $exactIds, true)) {
                return new SpeakerNamingVerdict(
                    outcome: SpeakerNamingVerdict::NAMED,
                    preacherId: $voiceTop['preacher_id'],
                    basis: 'text_and_voice',
                    reason: 'The written name for this service and the closest confirmed voice are the same preacher.',
                    proposals: [$voiceTop['preacher_id']],
                    unresolvedNames: $unresolved,
                    voiceSimilarity: $voiceTop['similarity'],
                );
            }

            if ($this->voiceAloneQualifies($voice)) {
                return new SpeakerNamingVerdict(
                    outcome: SpeakerNamingVerdict::NAMED,
                    preacherId: $voiceTop['preacher_id'],
                    basis: 'voice',
                    reason: 'The closest confirmed voice meets the bar ruled for a voice alone, and the written name for this service, which disagrees, does not outrank it.',
                    proposals: [$voiceTop['preacher_id']],
                    unresolvedNames: $unresolved,
                    voiceSimilarity: $voiceTop['similarity'],
                );
            }

            return new SpeakerNamingVerdict(
                outcome: SpeakerNamingVerdict::CONFLICT,
                preacherId: null,
                basis: 'text_and_voice',
                reason: 'The written name for this service and the closest confirmed voice are different preachers.',
                proposals: $this->merge($exactIds, $voiceIds),
                unresolvedNames: $unresolved,
                voiceSimilarity: $voiceTop['similarity'],
            );
        }

        if ($unresolved !== [] && $this->hasExact($written)) {
            if ($voiceUsable && $this->voiceAloneQualifies($voice)) {
                return new SpeakerNamingVerdict(
                    outcome: SpeakerNamingVerdict::NAMED,
                    preacherId: $voiceTop['preacher_id'],
                    basis: 'voice',
                    reason: 'The closest confirmed voice meets the bar ruled for a voice alone, and the written name for this service matches no preacher record.',
                    proposals: [$voiceTop['preacher_id']],
                    unresolvedNames: $unresolved,
                    voiceSimilarity: $voiceTop['similarity'],
                );
            }

            return $this->proposal($voiceIds, $unresolved, 'text', $voiceTop, 'A written name for this service that matches no preacher record.');
        }

        if ($looseIds !== []) {
            return $this->proposal($this->merge($looseIds, $voiceIds), $unresolved, 'text', $voiceTop, 'A written name with no exact service, so it can only be proposed.');
        }

        if ($voiceUsable) {
            if ($this->voiceAloneQualifies($voice)) {
                return new SpeakerNamingVerdict(
                    outcome: SpeakerNamingVerdict::NAMED,
                    preacherId: $voiceTop['preacher_id'],
                    basis: 'voice',
                    reason: 'The closest confirmed voice meets the bar ruled for a voice alone.',
                    proposals: [$voiceTop['preacher_id']],
                    voiceSimilarity: $voiceTop['similarity'],
                );
            }

            return $this->proposal($voiceIds, [], 'voice', $voiceTop, 'The closest confirmed voice, with no written name to confirm it.');
        }

        return new SpeakerNamingVerdict(
            outcome: SpeakerNamingVerdict::WAITS,
            preacherId: null,
            basis: 'none',
            reason: 'No written name and no confirmed voice close enough; the talk waits for the operator.',
            voiceSimilarity: $voiceTop['similarity'] ?? null,
        );
    }

    /**
     * Whether the voice alone may name the speaker: a COMMON speaker (many confirmed recordings), at or
     * above the ruled similarity, clearly ahead of the next speaker. Null bar: the voice alone never names.
     * An uncommon speaker qualifies when the closest recording is a talk the operator named by ear and the
     * lead is at least {@see NAMED_TALK_MIN_LEAD} (P16).
     *
     * Public so that `speakers:name --measure` scores candidate bars through this very test.
     *
     * @param  list<array{preacher_id: int, similarity: float, recordings?: int, named_talk?: bool}>  $voice  Best match first.
     * @param  float|null  $bar  A candidate similarity bar to score in place of the ruled one.
     */
    public function voiceAloneQualifies(array $voice, ?float $bar = null): bool
    {
        $top = $voice[0] ?? null;
        $bar ??= config('media-processing.speaker_identification.naming.voice_alone_min_similarity');

        if ($top === null || ! is_numeric($bar)) {
            return false;
        }

        $commonAt = $this->commonSpeakerRecordings();
        $leadAt = (float) config('media-processing.speaker_identification.naming.voice_alone_min_lead', 0.15);
        $lead = $top['similarity'] - (float) ($voice[1]['similarity'] ?? 0.0);

        if ($top['similarity'] < (float) $bar) {
            return false;
        }

        if (($top['recordings'] ?? 0) >= $commonAt && $lead >= $leadAt) {
            return true;
        }

        return ($top['named_talk'] ?? false) === true && $lead >= self::NAMED_TALK_MIN_LEAD;
    }

    /** How many confirmed recordings make a speaker common enough for the voice alone to name. */
    public function commonSpeakerRecordings(): int
    {
        return (int) config('media-processing.speaker_identification.naming.voice_alone_min_recordings', 10);
    }

    /**
     * @param  list<int>  $proposals
     * @param  list<string>  $unresolved
     * @param  array{preacher_id: int, similarity: float, recordings?: int}|null  $voiceTop
     */
    private function proposal(array $proposals, array $unresolved, string $basis, ?array $voiceTop, string $reason): SpeakerNamingVerdict
    {
        return new SpeakerNamingVerdict(
            outcome: SpeakerNamingVerdict::PROPOSAL,
            preacherId: null,
            basis: $basis,
            reason: $reason,
            proposals: $proposals,
            unresolvedNames: $unresolved,
            voiceSimilarity: $voiceTop['similarity'] ?? null,
        );
    }

    /**
     * @param  list<array{preacher_ids: list<int>, exact_service: bool, spoken_name: string}>  $written
     * @return list<int>
     */
    private function preacherIds(array $written, bool $exact): array
    {
        $ids = [];

        foreach ($written as $mention) {
            if ($mention['exact_service'] === $exact) {
                $ids = array_merge($ids, $mention['preacher_ids']);
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<array{preacher_ids: list<int>, exact_service: bool, spoken_name: string}>  $written
     * @return list<string>
     */
    private function unresolvedNames(array $written): array
    {
        $names = [];

        foreach ($written as $mention) {
            if ($mention['preacher_ids'] === []) {
                $names[] = $mention['spoken_name'];
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param  list<array{preacher_ids: list<int>, exact_service: bool, spoken_name: string}>  $written
     */
    private function hasExact(array $written): bool
    {
        foreach ($written as $mention) {
            if ($mention['exact_service']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<int>  $first
     * @param  list<int>  $second
     * @return list<int>
     */
    private function merge(array $first, array $second): array
    {
        return array_values(array_unique(array_merge($first, $second)));
    }
}
