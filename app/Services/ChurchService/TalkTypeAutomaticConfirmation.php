<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Enums\TalkType;
use App\Services\ChurchService\Structure\ServiceStructureValidator;

/**
 * Decides, from a stored talk-type proposal, whether the answer is confirmed without the operator.
 *
 * Shared by weekly and historic processing. An operator's own `reviewed` answer is never touched;
 * an earlier automatic answer is replaced or removed when the proposal no longer supports it, so
 * a changed proposal that misses the bar returns to being a question.
 */
class TalkTypeAutomaticConfirmation
{
    /**
     * Least confidence at which a children's talk, testimony or church update proposal is confirmed (T12).
     *
     * Measured 11-17 on 331 sections: 165 confirmed at this bar with 1 error, a show-and-tell
     * labelled "not a talk" that withholds nothing a member should see. Church updates joined on
     * 12-17 after the operator answered every one proposed at this bar: 10 of 10 right; the three
     * church updates proposed as something else were all below it, so they stayed questions.
     */
    public const float CONFIDENCE_BAR = 0.95;

    public const string RULE_CONFIRMED_TYPE = 'T12';

    public const string RULE_NOT_A_TALK = 'T11';

    public const string RULE_PARTNER_UPDATE = 'T13';

    /**
     * A talk under a minute is not a talk (operator, 12-17). Checked after T12 and T13, so a
     * confirmed short type such as a 45 s catechism family talk (3751) stands while its proposal
     * holds. It answers only the type: the fragment flag still asks whether it is the whole item,
     * which is what catches the end of a family talk split off by a reading (4539).
     */
    public const string RULE_SHORT_TALK = 'T15';

    /**
     * Fewest recorded words a partner update is confirmed with (T13): an introduction to a
     * confidential update that was never recorded has 54-63 (3752, 3281); the shortest real
     * update measured 12-16 had 214. Set after seeing those cases, not validated beyond them.
     */
    public const int PARTNER_UPDATE_MIN_WORDS = 150;

    /**
     * @param  array<string, mixed>  $talkTypeRecord  The `talk_type` metadata record.
     * @param  int|null  $recordedWords  Words transcribed in the section; unknown confirms no partner update.
     * @param  float|null  $durationSeconds  The section's length; unknown withholds nothing by length (T15).
     * @return array<string, mixed> The record with `reviewed` set, kept or removed.
     */
    public function apply(array $talkTypeRecord, ?int $recordedWords = null, ?float $durationSeconds = null): array
    {
        $reviewed = is_array($talkTypeRecord['reviewed'] ?? null) ? $talkTypeRecord['reviewed'] : null;
        if ($reviewed !== null && ($reviewed['source'] ?? null) !== 'automatic') {
            return $talkTypeRecord;
        }

        $decision = $this->decide($talkTypeRecord, $recordedWords, $durationSeconds);
        if ($decision === null) {
            unset($talkTypeRecord['reviewed']);

            return $talkTypeRecord;
        }

        $unchanged = $reviewed !== null
            && ($reviewed['value'] ?? null) === $decision['value']
            && ($reviewed['rule'] ?? null) === $decision['rule']
            && ($reviewed['confidence'] ?? null) === ($decision['confidence'] ?? null);
        if ($unchanged) {
            return $talkTypeRecord;
        }

        $talkTypeRecord['reviewed'] = [...$decision, 'source' => 'automatic', 'at' => now()->toIso8601String()];

        return $talkTypeRecord;
    }

    /**
     * @param  array<string, mixed>  $record
     * @return array{value: string, rule: string, confidence?: float}|null
     */
    private function decide(array $record, ?int $recordedWords, ?float $durationSeconds): ?array
    {
        if (($record['disposition'] ?? null) === 'not_a_talk' && ($record['proposal_status'] ?? 'completed') === 'completed') {
            return ['value' => 'none', 'rule' => self::RULE_NOT_A_TALK];
        }

        $type = TalkType::tryFrom((string) ($record['proposed'] ?? ''));
        $confidence = $record['confidence'] ?? null;
        $signals = is_array($record['signals'] ?? null) ? $record['signals'] : [];
        $conflicts = $signals['conflicts'] ?? [];

        if (($record['proposal_status'] ?? null) === 'completed'
            && in_array($type, [TalkType::ChildrensTalk, TalkType::Testimony, TalkType::ChurchUpdate], true)
            && is_numeric($confidence) && (float) $confidence >= self::CONFIDENCE_BAR
            && $conflicts === []) {
            return ['value' => $type->value, 'rule' => self::RULE_CONFIRMED_TYPE, 'confidence' => (float) $confidence];
        }

        // T13: agreement and confidence alone passed an unrecorded update's introduction and a main address.
        if (($record['proposal_status'] ?? null) === 'completed'
            && $type === TalkType::PartnerUpdate
            && ($record['structure_proposed'] ?? null) === TalkType::PartnerUpdate->value
            && is_numeric($confidence) && (float) $confidence >= self::CONFIDENCE_BAR
            && $conflicts === []
            && ($signals['role_features']['separate_main_address'] ?? null) === true
            && $recordedWords !== null && $recordedWords >= self::PARTNER_UPDATE_MIN_WORDS) {
            return ['value' => $type->value, 'rule' => self::RULE_PARTNER_UPDATE, 'confidence' => (float) $confidence];
        }

        if ($durationSeconds !== null && $durationSeconds < ServiceStructureValidator::TALK_FRAGMENT_SECONDS) {
            return ['value' => 'none', 'rule' => self::RULE_SHORT_TALK];
        }

        return null;
    }
}
