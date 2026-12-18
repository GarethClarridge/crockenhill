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
use App\Support\SermonAutoExtractionPolicy;
use App\Support\SongCatalogueTitlePolicy;

/**
 * One question the review page can ask about a section. A section is asked its open questions one
 * at a time in this order, and each answer settles only its own question (operator, 17 December
 * 2026: saving a talk's speaker had also cleared a doubt about where the talk was).
 *
 * Every stored review flag belongs to exactly one question; a flag nobody has placed yet asks the
 * placement question, which is what the page asked about every flag before.
 */
enum SectionReviewQuestion: string
{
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

        return match ($this) {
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
            self::Publication => 'Should we publish this clip?',
        };
    }

    /**
     * The button that answers Yes from the page, or null where the answer is chosen or typed
     * instead (a type, a speaker, a song, the sermon's parts) or given by publishing.
     */
    public function yesLabel(): ?string
    {
        return match ($this) {
            self::Placement => 'Yes, it’s correct',
            self::SongIdentity => 'Yes, that’s the song',
            self::PreachedPassage => 'Yes, the passage is right',
            self::ContentHold => 'Yes, it’s fixed',
            self::Sound => 'Yes, every word can be heard',
            self::Transcript => 'Yes, the transcript matches',
            default => null,
        };
    }

    /** Whether saving the details form answers this question, when it is the one being asked. */
    public function answeredBySaving(): bool
    {
        return in_array($this, [self::Placement, self::SongIdentity, self::SermonParts, self::TalkType, self::Speaker], true);
    }

    public function saveLabel(): string
    {
        return match ($this) {
            self::TalkType => 'Save the talk type',
            self::Speaker => 'Save the speaker',
            self::SongIdentity => 'Save the song',
            self::SermonParts => 'Save the sermon parts',
            default => 'Save the changes',
        };
    }
}
