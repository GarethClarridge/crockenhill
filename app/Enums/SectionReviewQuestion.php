<?php

declare(strict_types=1);

namespace App\Enums;

use App\Actions\FlagIncompleteSermonEvidence;
use App\Actions\FlagPublishedReferenceContradictsSermon;
use App\Actions\FlagSectionTruncatedBySource;
use App\Actions\FlagSermonAudioLengthMismatch;
use App\Actions\FlagSermonAudioLoudnessMissed;
use App\Actions\FlagSermonAudioPartUntreated;
use App\Actions\FlagSermonAudioSpeechNearNoise;
use App\Actions\FlagSermonPartsNotExtracted;
use App\Actions\FlagSermonRecutShortening;
use App\Actions\FlagSermonTextPredatesEvidence;
use App\Actions\FlagSuspectTranscriptRepetition;
use App\Actions\HoldSectionForContentReview;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\Media\Audio\RecordingTailAssessment;
use App\Support\SectionReviewQuestions;
use App\Support\SermonAutoExtractionPolicy;
use App\Support\SongCatalogueTitlePolicy;

/**
 * One question the review page can ask about a section. A section is asked its open questions one
 * at a time in this order, and each answer settles only its own question (operator, 17 December
 * 2026: saving a talk's speaker had also cleared a doubt about where the talk was).
 *
 * Every stored review flag belongs to exactly one question; a flag nobody has placed yet asks the
 * placement question, which is what the page asked about every flag before. Each structure doubt
 * asks its own question (operator, 17 December 2026: "Is this part of the service correct?" folded
 * fourteen doubts, and a start and an end, into one question).
 */
enum SectionReviewQuestion: string
{
    case ItemType = 'item_type';
    case TypeUnresolved = 'type_unresolved';
    case WholeItem = 'whole_item';
    case SeparateTalk = 'separate_talk';
    case StartPoint = 'start_point';
    case EndPoint = 'end_point';
    case MissingStart = 'missing_start';
    case PlanOrder = 'plan_order';
    case SharedPlanItem = 'shared_plan_item';
    case SpokenNotSung = 'spoken_not_sung';
    case SongAudible = 'song_audible';
    case OnlyTheSong = 'only_the_song';
    case AddedMusic = 'added_music';
    case Placement = 'placement';
    case SongIdentity = 'song_identity';
    case SermonParts = 'sermon_parts';
    case Edge = 'edge';
    case PreachedPassage = 'preached_passage';
    case ContentHold = 'content_hold';
    case Sound = 'sound';
    case Transcript = 'transcript';
    case TalkType = 'talk_type';
    case Speaker = 'speaker';
    case SongCheck = 'song_check';
    case Replacement = 'talk_replacement';
    case Publication = 'publication';

    public static function forFlag(string $flag): self
    {
        return match ($flag) {
            'talk_speaker_review' => self::Speaker,
            HoldSectionForContentReview::FLAG => self::ContentHold,
            'unmatched_song_section',
            'song_alignment_inferred',
            'song_identity_contradicted_by_transcript',
            SongCatalogueTitlePolicy::FLAG_IDENTITY_SINGLE_SOURCE,
            SongCatalogueTitlePolicy::FLAG_IDENTITY_CONTRADICTED_BY_LYRICS,
            SongCatalogueTitlePolicy::FLAG_IDENTITY_UNVERIFIED_FROM_SUSPECT_TRANSCRIPT,
            ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH,
            ServiceStructureValidator::FLAG_UNIDENTIFIED_SINGING => self::SongIdentity,
            SermonAutoExtractionPolicy::COMPOSITION_REVIEW_FLAG,
            ServiceStructureValidator::FLAG_SERMON_BOUNDARY_MATERIAL_RISK,
            ServiceStructureValidator::FLAG_SERMON_INTERRUPTION_MERGED,
            ServiceStructureValidator::FLAG_SERMON_ADJACENT_SPEECH_UNOWNED,
            ServiceStructureValidator::FLAG_SERMON_CONTAINS_SUNG_SPAN,
            FlagSermonRecutShortening::FLAG,
            FlagSermonPartsNotExtracted::FLAG,
            FlagIncompleteSermonEvidence::FLAG,
            RecordingTailAssessment::FLAG => self::SermonParts,
            ServiceStructureValidator::FLAG_MISSING_PREACHED_READING,
            FlagPublishedReferenceContradictsSermon::FLAG => self::PreachedPassage,
            FlagSermonAudioLoudnessMissed::FLAG,
            FlagSermonAudioSpeechNearNoise::FLAG,
            FlagSermonAudioPartUntreated::FLAG,
            FlagSermonAudioLengthMismatch::FLAG,
            FlagSectionTruncatedBySource::FLAG,
            ServiceStructureValidator::FLAG_TALK_AUDIO_DROPOUT => self::Sound,
            FlagSuspectTranscriptRepetition::FLAG,
            FlagSermonTextPredatesEvidence::FLAG => self::Transcript,
            ServiceStructureValidator::FLAG_LOW_CONFIDENCE => self::ItemType,
            ServiceStructureValidator::FLAG_OOS_TYPE_UNRESOLVED => self::TypeUnresolved,
            ServiceStructureValidator::FLAG_TALK_FRAGMENT,
            ServiceStructureValidator::FLAG_MICRO_SECTION => self::WholeItem,
            ServiceStructureValidator::FLAG_TALK_INTERRUPTED => self::SeparateTalk,
            SectionReviewQuestions::ENSEMBLE_START_UNCONFIRMED,
            ServiceStructureValidator::FLAG_ENSEMBLE_DISAGREES => self::StartPoint,
            SectionReviewQuestions::ENSEMBLE_END_UNCONFIRMED => self::EndPoint,
            ServiceStructureValidator::FLAG_UNTRANSCRIBED_SPEECH_BEFORE_SECTION => self::MissingStart,
            ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION => self::PlanOrder,
            ServiceStructureValidator::FLAG_OOS_SHARED_ITEM => self::SharedPlanItem,
            ServiceStructureValidator::FLAG_SECTION_READS_AS_SUNG => self::SpokenNotSung,
            ServiceStructureValidator::FLAG_SONG_OVER_DEAD_FEED => self::SongAudible,
            ServiceStructureValidator::FLAG_SONG_SWALLOWS_SPEECH => self::OnlyTheSong,
            ServiceStructureValidator::FLAG_SONG_WIDENED_INTO_MUSIC => self::AddedMusic,
            default => self::Placement,
        };
    }

    /**
     * The question a hold's recorded reason asks, for a section held with no flag to say why:
     * a speaker the model could not name asks who spoke; anything else asks as its flag would.
     */
    public static function forReason(?string $reason): self
    {
        return is_string($reason) && str_starts_with($reason, 'talk_speaker') ? self::Speaker : self::forFlag((string) $reason);
    }

    /** The question as the page asks it. */
    public function asked(ServiceSectionType $type): string
    {
        $noun = match ($type) {
            ServiceSectionType::ShortTalk => 'talk',
            ServiceSectionType::Song => 'song',
            ServiceSectionType::Sermon => 'sermon',
            default => 'clip',
        };

        $item = self::itemNoun($type);

        return match ($this) {
            self::ItemType => 'Was this '.self::withArticle($type).'?',
            self::TypeUnresolved => 'What happened in this part of the service?',
            self::WholeItem => "Is this a whole {$item}, not part of something else?",
            self::SeparateTalk => 'Is this a separate talk from the talk on the other side of the reading or prayer?',
            self::StartPoint => "Does this {$item} start in the right place?",
            self::EndPoint => "Does this {$item} end in the right place?",
            self::MissingStart => "Is this {$item} complete at its start?",
            self::PlanOrder => "Did this {$item} come out of the printed order?",
            self::SharedPlanItem => "Does this {$item} share one plan item with another part of the service?",
            self::SpokenNotSung => "Was this {$item} spoken, not sung?",
            self::SongAudible => 'Can this song be heard all the way through?',
            self::OnlyTheSong => 'Is this only the song, with no prayer or talk inside?',
            self::AddedMusic => 'Does the music added to this song belong to it?',
            self::Placement => 'Is this part of the service correct?',
            self::SongIdentity => 'Which song was sung?',
            self::SermonParts => 'Which parts belong in the sermon?',
            self::Edge => "Where does this {$noun} start or end?",
            self::PreachedPassage => 'Which passage was preached?',
            self::ContentHold => "Has the problem found in this {$noun} been fixed?",
            self::Sound => "Can every word of this {$noun} be heard?",
            self::Transcript => "Does the transcript match what was said in this {$noun}?",
            self::TalkType => 'What kind of talk was this?',
            self::Speaker => 'Who gave this talk?',
            self::SongCheck => 'Is this song ready to publish?',
            self::Replacement => 'Should the new recording replace the published talk?',
            self::Publication => 'Should we publish this clip?',
        };
    }

    /**
     * The button that answers Yes from the page, or null where the answer is chosen or typed
     * instead (a type, a speaker, a song, the sermon's parts) or given by publishing.
     */
    public function yesLabel(?ServiceSectionType $type = null): ?string
    {
        $item = $type === null ? 'item' : self::itemNoun($type);

        return match ($this) {
            self::ItemType => $type === null ? 'Yes' : 'Yes, it was '.self::withArticle($type),
            self::WholeItem => "Yes, it’s a whole {$item}",
            self::SeparateTalk => 'Yes, they’re separate talks',
            self::StartPoint => 'Yes, it starts in the right place',
            self::EndPoint => 'Yes, it ends in the right place',
            self::MissingStart => 'Yes, nothing is missing from its start',
            self::PlanOrder => 'Yes, it came out of order',
            self::SharedPlanItem => 'Yes, they share it',
            self::SpokenNotSung => 'Yes, it was spoken',
            self::SongAudible => 'Yes, it can be heard throughout',
            self::OnlyTheSong => 'Yes, it’s only the song',
            self::AddedMusic => 'Yes, the music belongs to the song',
            self::Placement => 'Yes, it’s correct',
            self::SongIdentity => 'Yes, that’s the song',
            self::ContentHold => 'Yes, it’s fixed',
            self::Sound => 'Yes, every word can be heard',
            self::Transcript => 'Yes, the transcript matches',
            default => null,
        };
    }

    /** Whether saving the details form answers this question, when it is the one being asked. */
    public function answeredBySaving(): bool
    {
        return $this->isStructureDoubt()
            || in_array($this, [self::Placement, self::SongIdentity, self::SermonParts, self::PreachedPassage, self::TalkType, self::Speaker], true);
    }

    /** A doubt about what a section is or where it lies: answered Yes, or by correcting its details. */
    public function isStructureDoubt(): bool
    {
        return in_array($this, [
            self::ItemType, self::TypeUnresolved, self::WholeItem, self::SeparateTalk, self::StartPoint,
            self::EndPoint, self::MissingStart, self::PlanOrder, self::SharedPlanItem, self::SpokenNotSung,
            self::SongAudible, self::OnlyTheSong, self::AddedMusic,
        ], true);
    }

    public function saveLabel(): string
    {
        return match ($this) {
            self::TalkType => 'Save the talk type',
            self::Speaker => 'Save the speaker',
            self::SongIdentity => 'Save the song',
            self::SermonParts => 'Save the sermon parts',
            self::PreachedPassage => 'Save the passage',
            self::TypeUnresolved => 'Save what happened',
            default => 'Save the changes',
        };
    }

    /** What the section is called in a question about it. */
    private static function itemNoun(ServiceSectionType $type): string
    {
        return match ($type) {
            ServiceSectionType::ShortTalk => 'talk',
            ServiceSectionType::BibleReading => 'reading',
            ServiceSectionType::Other => 'part of the service',
            default => strtolower($type->label()),
        };
    }

    private static function withArticle(ServiceSectionType $type): string
    {
        return match ($type) {
            ServiceSectionType::Notices => 'the notices',
            ServiceSectionType::BibleReading => 'a Bible reading',
            ServiceSectionType::Other => 'a separate part of the service',
            default => 'a '.self::itemNoun($type),
        };
    }
}
