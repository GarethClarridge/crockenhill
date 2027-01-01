<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Data\SpeakerNamingVerdict;
use App\Enums\PreacherSource;
use App\Enums\RotaRole;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\RotaServicePlan;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\SpeakerEmbedding;
use App\Models\SpeakerNameExtraction;
use App\Models\SpeakerNameMention;
use App\Services\Preacher\SpeakerNaming;
use App\Services\Preacher\SpeakerNamingRule;
use App\Services\Preacher\SpeakerVoiceLibrary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * The naming rule (video plan §4.1f W12 step 5; register P9, P8).
 *
 * A written name and the voice agreeing names the speaker. Either alone is a ranked proposal.
 * Disagreeing is a question, unless a common speaker's clear voice outranks the written name.
 * Neither leaves the talk waiting for the operator.
 */
class SpeakerNamingTest extends TestCase
{
    use RefreshDatabase;

    // ── The rule, over evidence alone ────────────────────────────────────────

    #[Test]
    public function a_written_name_and_the_voice_agreeing_names_the_speaker(): void
    {
        $verdict = $this->rule()->decide(
            written: [['preacher_ids' => [7], 'exact_service' => true, 'spoken_name' => 'Brian Hassler']],
            voice: [['preacher_id' => 7, 'similarity' => 0.93], ['preacher_id' => 9, 'similarity' => 0.60]],
        );

        $this->assertSame(SpeakerNamingVerdict::NAMED, $verdict->outcome);
        $this->assertSame(7, $verdict->preacherId);
        $this->assertSame('text_and_voice', $verdict->basis);
    }

    /**
     * "Andrew or Adam" resolves to two candidates; the voice is what chooses between them.
     */
    #[Test]
    public function the_voice_chooses_between_the_candidates_of_an_ambiguous_written_name(): void
    {
        $verdict = $this->rule()->decide(
            written: [['preacher_ids' => [4, 7], 'exact_service' => true, 'spoken_name' => 'Andrew']],
            voice: [['preacher_id' => 7, 'similarity' => 0.88]],
        );

        $this->assertSame(SpeakerNamingVerdict::NAMED, $verdict->outcome);
        $this->assertSame(7, $verdict->preacherId);
    }

    #[Test]
    public function a_written_name_the_voice_contradicts_is_a_question(): void
    {
        $verdict = $this->rule()->decide(
            written: [['preacher_ids' => [7], 'exact_service' => true, 'spoken_name' => 'Brian Hassler']],
            voice: [['preacher_id' => 9, 'similarity' => 0.95]],
        );

        $this->assertSame(SpeakerNamingVerdict::CONFLICT, $verdict->outcome);
        $this->assertNull($verdict->preacherId);
        $this->assertSame([7, 9], $verdict->proposals);
    }

    /**
     * Ruled 2026-11-26: on 33 listened talk clips, all 12 where the written name disagreed with a
     * common speaker's clear voice had the voice right and the written name wrong.
     */
    #[Test]
    public function a_common_speakers_clear_voice_outranks_a_written_name_that_disagrees(): void
    {
        $verdict = $this->rule()->decide(
            written: [['preacher_ids' => [7], 'exact_service' => true, 'spoken_name' => 'Laurie Everest']],
            voice: [
                ['preacher_id' => 9, 'similarity' => 0.95, 'recordings' => 284],
                ['preacher_id' => 7, 'similarity' => 0.45, 'recordings' => 21],
            ],
        );

        $this->assertSame(SpeakerNamingVerdict::NAMED, $verdict->outcome);
        $this->assertSame(9, $verdict->preacherId);
        $this->assertSame('voice', $verdict->basis);
        $this->assertSame([9], $verdict->proposals);
    }

    #[Test]
    public function a_disagreeing_written_name_still_wins_over_a_voice_that_cannot_name_alone(): void
    {
        $written = [['preacher_ids' => [7], 'exact_service' => true, 'spoken_name' => 'Brian Hassler']];

        $cases = [
            'not a common speaker' => [['preacher_id' => 9, 'similarity' => 0.95, 'recordings' => 3]],
            'next speaker too close' => [
                ['preacher_id' => 9, 'similarity' => 0.90, 'recordings' => 284],
                ['preacher_id' => 7, 'similarity' => 0.80, 'recordings' => 21],
            ],
            'below the voice-alone bar' => [['preacher_id' => 9, 'similarity' => 0.84, 'recordings' => 284]],
        ];

        config(['media-processing.speaker_identification.naming.voice_alone_min_similarity' => 0.90]);

        foreach ($cases as $label => $voice) {
            $verdict = $this->rule()->decide($written, $voice);

            $this->assertSame(SpeakerNamingVerdict::CONFLICT, $verdict->outcome, $label);
            $this->assertNull($verdict->preacherId, $label);
        }
    }

    #[Test]
    public function with_the_voice_alone_bar_switched_off_a_disagreement_stays_a_question(): void
    {
        config(['media-processing.speaker_identification.naming.voice_alone_min_similarity' => null]);

        $verdict = $this->rule()->decide(
            written: [['preacher_ids' => [7], 'exact_service' => true, 'spoken_name' => 'Brian Hassler']],
            voice: [['preacher_id' => 9, 'similarity' => 0.97, 'recordings' => 284]],
        );

        $this->assertSame(SpeakerNamingVerdict::CONFLICT, $verdict->outcome);
    }

    #[Test]
    public function a_written_name_with_no_usable_voice_is_a_proposal_not_a_name(): void
    {
        $noVoice = $this->rule()->decide(
            written: [['preacher_ids' => [7], 'exact_service' => true, 'spoken_name' => 'Brian Hassler']],
            voice: [],
        );
        $weakVoice = $this->rule()->decide(
            written: [['preacher_ids' => [7], 'exact_service' => true, 'spoken_name' => 'Brian Hassler']],
            voice: [['preacher_id' => 7, 'similarity' => 0.55]],
        );

        foreach ([$noVoice, $weakVoice] as $verdict) {
            $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $verdict->outcome);
            $this->assertNull($verdict->preacherId);
            $this->assertSame([7], $verdict->proposals);
        }
    }

    /**
     * Voice cannot name someone it has never heard, and below the bar it is wrong about as
     * often as right, so by default it proposes and never names alone.
     */
    #[Test]
    public function the_voice_alone_proposes_when_no_bar_is_set(): void
    {
        config(['media-processing.speaker_identification.naming.voice_alone_min_similarity' => null]);

        $verdict = $this->rule()->decide(
            written: [],
            voice: [['preacher_id' => 7, 'similarity' => 0.97, 'recordings' => 200], ['preacher_id' => 9, 'similarity' => 0.70, 'recordings' => 5]],
        );

        $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $verdict->outcome);
        $this->assertNull($verdict->preacherId);
        $this->assertSame([7, 9], $verdict->proposals);
    }

    #[Test]
    public function the_ruled_default_bar_names_a_common_speaker_at_0_80(): void
    {
        $named = $this->rule()->decide(written: [], voice: [['preacher_id' => 7, 'similarity' => 0.81, 'recordings' => 120]]);
        $below = $this->rule()->decide(written: [], voice: [['preacher_id' => 7, 'similarity' => 0.79, 'recordings' => 120]]);

        $this->assertSame(SpeakerNamingVerdict::NAMED, $named->outcome);
        // At 0.80 the bar meets the floor below which a voice is not evidence at all.
        $this->assertSame(SpeakerNamingVerdict::WAITS, $below->outcome);
    }

    #[Test]
    public function the_voice_alone_names_only_once_the_operator_has_ruled_a_bar(): void
    {
        config(['media-processing.speaker_identification.naming.voice_alone_min_similarity' => 0.95]);

        $named = $this->rule()->decide(written: [], voice: [['preacher_id' => 7, 'similarity' => 0.97, 'recordings' => 120]]);
        $below = $this->rule()->decide(written: [], voice: [['preacher_id' => 7, 'similarity' => 0.93, 'recordings' => 120]]);

        $this->assertSame(SpeakerNamingVerdict::NAMED, $named->outcome);
        $this->assertSame('voice', $named->basis);
        $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $below->outcome);
    }

    /**
     * The voice is right about the common speakers 99% of the time and about everyone else far
     * less, so a speaker with few confirmed recordings is only ever recommended.
     */
    #[Test]
    public function the_voice_alone_never_names_an_uncommon_speaker(): void
    {
        config([
            'media-processing.speaker_identification.naming.voice_alone_min_similarity' => 0.95,
            'media-processing.speaker_identification.naming.voice_alone_min_recordings' => 50,
        ]);

        $verdict = $this->rule()->decide(written: [], voice: [['preacher_id' => 7, 'similarity' => 0.99, 'recordings' => 12]]);

        $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $verdict->outcome);
        $this->assertSame([7], $verdict->proposals);
    }

    /**
     * Ruled 11-25: ten confirmed recordings make a speaker common. Measured on the 2020-and-later
     * recordings, naming speakers with ten or more is as precise as naming only those with fifty.
     */
    #[Test]
    public function a_speaker_with_ten_confirmed_recordings_is_common_by_default(): void
    {
        $ten = $this->rule()->decide(written: [], voice: [['preacher_id' => 50, 'similarity' => 0.95, 'recordings' => 10]]);
        $nine = $this->rule()->decide(written: [], voice: [['preacher_id' => 50, 'similarity' => 0.95, 'recordings' => 9]]);

        $this->assertSame(SpeakerNamingVerdict::NAMED, $ten->outcome);
        $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $nine->outcome);
    }

    /**
     * A recording between two library voices is the case a high score can hide: the closest
     * speaker barely beats the next. Every voice-named recording so far leads by 0.30 or more.
     */
    #[Test]
    public function the_voice_alone_does_not_name_when_two_speakers_are_close(): void
    {
        $close = $this->rule()->decide(written: [], voice: [
            ['preacher_id' => 1, 'similarity' => 0.93, 'recordings' => 200],
            ['preacher_id' => 7, 'similarity' => 0.84, 'recordings' => 200],
        ]);
        $clear = $this->rule()->decide(written: [], voice: [
            ['preacher_id' => 1, 'similarity' => 0.93, 'recordings' => 200],
            ['preacher_id' => 7, 'similarity' => 0.60, 'recordings' => 200],
        ]);

        $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $close->outcome);
        $this->assertSame([1, 7], $close->proposals);
        $this->assertSame(SpeakerNamingVerdict::NAMED, $clear->outcome);
    }

    /**
     * P16 (12-17): a talk the operator named by ear is a stronger reference than a common speaker's file
     * tag, so a voice that matches one names an uncommon speaker, provided it is far clear of the next.
     */
    #[Test]
    public function a_voice_matching_a_talk_named_by_ear_names_an_uncommon_speaker_well_clear_of_the_next(): void
    {
        $clear = $this->rule()->decide(written: [], voice: [
            ['preacher_id' => 7, 'similarity' => 0.85, 'recordings' => 5, 'named_talk' => true],
            ['preacher_id' => 9, 'similarity' => 0.55, 'recordings' => 200, 'named_talk' => false],
        ]);
        $close = $this->rule()->decide(written: [], voice: [
            ['preacher_id' => 7, 'similarity' => 0.85, 'recordings' => 5, 'named_talk' => true],
            ['preacher_id' => 9, 'similarity' => 0.64, 'recordings' => 200, 'named_talk' => false],
        ]);
        $belowBar = $this->rule()->decide(written: [], voice: [
            ['preacher_id' => 7, 'similarity' => 0.79, 'recordings' => 5, 'named_talk' => true],
        ]);
        $fromATag = $this->rule()->decide(written: [], voice: [
            ['preacher_id' => 7, 'similarity' => 0.95, 'recordings' => 5, 'named_talk' => false],
        ]);

        $this->assertSame(SpeakerNamingVerdict::NAMED, $clear->outcome);
        $this->assertSame(7, $clear->preacherId);
        $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $close->outcome);
        $this->assertSame(SpeakerNamingVerdict::WAITS, $belowBar->outcome);
        $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $fromATag->outcome);
    }

    #[Test]
    public function the_library_says_when_a_speakers_closest_recording_is_a_talk_named_by_hand(): void
    {
        [$ann, $bob] = [Preacher::factory()->create(), Preacher::factory()->create()];
        $this->libraryEntry($ann, [0.0, 1.0], '2010-01-03', PreacherSource::Manual);
        $this->namedTalk($ann, [1.0, 0.0], '2011-02-06', PreacherSource::Manual);
        $this->libraryEntry($bob, [0.6, 0.8], '2010-01-10', PreacherSource::Id3);

        $ranked = app(SpeakerVoiceLibrary::class)->rank($this->talkEmbedding([1.0, 0.0], '2024-06-02'));

        $this->assertSame([$ann->id, $bob->id], array_column($ranked, 'preacher_id'));
        $this->assertSame([true, false], array_column($ranked, 'named_talk'));
    }

    #[Test]
    public function a_speaker_with_no_recording_count_is_treated_as_uncommon(): void
    {
        config(['media-processing.speaker_identification.naming.voice_alone_min_similarity' => 0.95]);

        $verdict = $this->rule()->decide(written: [], voice: [['preacher_id' => 7, 'similarity' => 0.99]]);

        $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $verdict->outcome);
    }

    /**
     * This once asserted that a written name matching nobody says a visitor is speaking, so a high voice
     * must not override it. Ruled otherwise 2026-11-26: the 5 sermons with such a name and a qualifying voice
     * were all confirmed by ear as that voice ("Ralph", "Jacob", "PP", "NIP" were not their speakers).
     * A voice that cannot name alone still leaves a proposal: see an_unmatched_written_name_still_leaves_a_proposal_when_the_voice_cannot_name_alone.
     */
    #[Test]
    public function an_unknown_written_name_does_not_block_a_qualifying_voice(): void
    {
        config(['media-processing.speaker_identification.naming.voice_alone_min_similarity' => 0.90]);

        $verdict = $this->rule()->decide(
            written: [['preacher_ids' => [], 'exact_service' => true, 'spoken_name' => 'Ralph']],
            voice: [['preacher_id' => 7, 'similarity' => 0.97, 'recordings' => 200]],
        );

        $this->assertSame(SpeakerNamingVerdict::NAMED, $verdict->outcome);
        $this->assertSame(7, $verdict->preacherId);
        $this->assertSame(['Ralph'], $verdict->unresolvedNames);
    }

    #[Test]
    public function no_written_name_and_no_usable_voice_leaves_the_talk_waiting(): void
    {
        $none = $this->rule()->decide(written: [], voice: []);
        $weak = $this->rule()->decide(written: [], voice: [['preacher_id' => 7, 'similarity' => 0.40]]);

        $this->assertSame(SpeakerNamingVerdict::WAITS, $none->outcome);
        $this->assertSame(SpeakerNamingVerdict::WAITS, $weak->outcome);
        $this->assertNull($none->preacherId);
    }

    /**
     * A mention with no exact service may name the wrong day's preacher (the 11-17 wrong-date
     * bindings), so even the voice agreeing leaves it a proposal.
     */
    #[Test]
    public function a_date_only_mention_never_names_even_when_the_voice_agrees(): void
    {
        $verdict = $this->rule()->decide(
            written: [['preacher_ids' => [7], 'exact_service' => false, 'spoken_name' => 'Brian Hassler']],
            voice: [['preacher_id' => 7, 'similarity' => 0.95]],
        );

        $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $verdict->outcome);
        $this->assertSame([7], $verdict->proposals);
    }

    /**
     * Ruled 2026-11-26: 9 of 9 listened talks whose written name matched no preacher were the voice's
     * common speaker. The name stays on the verdict as said, but it does not block the voice.
     */
    #[Test]
    public function a_common_speakers_clear_voice_names_the_recording_when_the_written_name_matches_no_preacher(): void
    {
        $verdict = $this->rule()->decide(
            written: [['preacher_ids' => [], 'exact_service' => true, 'spoken_name' => 'Charles Wesley']],
            voice: [
                ['preacher_id' => 7, 'similarity' => 0.95, 'recordings' => 284],
                ['preacher_id' => 9, 'similarity' => 0.45, 'recordings' => 21],
            ],
        );

        $this->assertSame(SpeakerNamingVerdict::NAMED, $verdict->outcome);
        $this->assertSame(7, $verdict->preacherId);
        $this->assertSame('voice', $verdict->basis);
        $this->assertSame(['Charles Wesley'], $verdict->unresolvedNames);

    }

    #[Test]
    public function an_unmatched_written_name_still_leaves_a_proposal_when_the_voice_cannot_name_alone(): void
    {
        $written = [['preacher_ids' => [], 'exact_service' => true, 'spoken_name' => 'Terry Bear']];

        $notCommon = $this->rule()->decide($written, [['preacher_id' => 7, 'similarity' => 0.95, 'recordings' => 3]]);
        $narrowLead = $this->rule()->decide($written, [
            ['preacher_id' => 7, 'similarity' => 0.90, 'recordings' => 284],
            ['preacher_id' => 9, 'similarity' => 0.82, 'recordings' => 21],
        ]);

        foreach ([$notCommon, $narrowLead] as $verdict) {
            $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $verdict->outcome);
            $this->assertNull($verdict->preacherId);
            $this->assertSame(['Terry Bear'], $verdict->unresolvedNames);
        }
    }

    /**
     * Two of the 232 mentions named someone outside `preachers`. That name is kept as said,
     * never guessed at, and never turned into a preacher by this rule.
     */
    #[Test]
    public function a_written_name_that_matches_no_preacher_is_kept_as_said(): void
    {
        $verdict = $this->rule()->decide(
            written: [['preacher_ids' => [], 'exact_service' => true, 'spoken_name' => 'Terry Bear']],
            voice: [['preacher_id' => 7, 'similarity' => 0.91]],
        );

        $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $verdict->outcome);
        $this->assertNull($verdict->preacherId);
        $this->assertSame(['Terry Bear'], $verdict->unresolvedNames);
        $this->assertSame([7], $verdict->proposals);
    }

    // ── The voice library ────────────────────────────────────────────────────

    #[Test]
    public function the_library_ranks_confirmed_speakers_by_their_closest_recording(): void
    {
        [$ann, $bob] = [Preacher::factory()->create(), Preacher::factory()->create()];
        $this->libraryEntry($ann, [1.0, 0.0], '2010-01-03', PreacherSource::Id3);
        $this->libraryEntry($ann, [0.6, 0.8], '2010-01-10', PreacherSource::Id3);
        $this->libraryEntry($bob, [0.0, 1.0], '2010-01-17', PreacherSource::Manual);

        $subject = $this->subject('2024-05-12', 'morning', [0.99, 0.141]);

        $ranked = app(SpeakerVoiceLibrary::class)->rank($this->embeddingOf($subject));

        $this->assertSame([$ann->id, $bob->id], array_column($ranked, 'preacher_id'));
        $this->assertEqualsWithDelta(0.99, $ranked[0]['similarity'], 0.01);
    }

    #[Test]
    public function the_library_reports_how_many_recordings_each_speaker_has(): void
    {
        [$ann, $bob] = [Preacher::factory()->create(), Preacher::factory()->create()];
        $this->libraryEntry($ann, [1.0, 0.0], '2010-01-03', PreacherSource::Id3);
        $this->libraryEntry($ann, [0.9, 0.436], '2010-01-10', PreacherSource::Id3);
        $this->libraryEntry($bob, [0.0, 1.0], '2010-01-17', PreacherSource::Manual);

        $ranked = app(SpeakerVoiceLibrary::class)->rank($this->embeddingOf($this->subject('2024-05-12', 'morning', [1.0, 0.0])));

        $this->assertSame([2, 1], array_column($ranked, 'recordings'));
    }

    /**
     * Open-set: how would a speaker the library had never heard fare? Rank without them.
     */
    #[Test]
    public function the_library_can_rank_as_if_one_speaker_were_absent(): void
    {
        [$ann, $bob] = [Preacher::factory()->create(), Preacher::factory()->create()];
        $this->libraryEntry($ann, [1.0, 0.0], '2010-01-03', PreacherSource::Id3);
        $this->libraryEntry($bob, [0.6, 0.8], '2010-01-10', PreacherSource::Id3);

        $ranked = app(SpeakerVoiceLibrary::class)->rank($this->embeddingOf($this->subject('2024-05-12', 'morning', [1.0, 0.0])), excludingPreacherId: $ann->id);

        $this->assertSame([$bob->id], array_column($ranked, 'preacher_id'));
    }

    /**
     * A model's own guess, a placeholder or a historic-video name is not evidence of who the
     * voice belongs to (operator 10-23: those names are all treated as wrong).
     */
    #[Test]
    public function the_library_holds_confirmed_names_only(): void
    {
        $ann = Preacher::factory()->create();
        $this->libraryEntry($ann, [1.0, 0.0], '2010-01-03', PreacherSource::SpeakerModel);
        $this->libraryEntry($ann, [1.0, 0.0], '2010-01-10', PreacherSource::Default);

        $ranked = app(SpeakerVoiceLibrary::class)->rank($this->embeddingOf($this->subject('2024-05-12', 'morning', [1.0, 0.0])));

        $this->assertSame([], $ranked);
    }

    /**
     * A morning and evening pair share a preacher, so a recording must not vouch for itself
     * through its own service day.
     */
    #[Test]
    public function the_library_excludes_recordings_from_the_same_day(): void
    {
        $ann = Preacher::factory()->create();
        $this->libraryEntry($ann, [1.0, 0.0], '2024-05-12', PreacherSource::Manual);

        $ranked = app(SpeakerVoiceLibrary::class)->rank($this->embeddingOf($this->subject('2024-05-12', 'evening', [1.0, 0.0])));

        $this->assertSame([], $ranked);
    }

    /** P15 (12-16): a talk named by hand is a reference exactly as a sermon with a hand-set preacher is. */
    #[Test]
    public function a_hand_named_talk_is_a_reference_voice_and_counts_toward_the_speaker(): void
    {
        $ann = Preacher::factory()->create();
        $this->libraryEntry($ann, [0.0, 1.0], '2010-01-03', PreacherSource::Id3);
        $this->namedTalk($ann, [1.0, 0.0], '2011-02-06', PreacherSource::Manual);
        $this->namedTalk($ann, [1.0, 0.0], '2011-02-13', PreacherSource::SpeakerModel);

        $sermonSubject = app(SpeakerVoiceLibrary::class)->rank($this->embeddingOf($this->subject('2024-05-12', 'morning', [1.0, 0.0])));
        $this->assertSame([['preacher_id' => $ann->id, 'similarity' => 1.0, 'recordings' => 2, 'named_talk' => true]], $sermonSubject);

        $talkSubject = $this->talkEmbedding([1.0, 0.0], '2024-06-02');
        $this->assertSame([['preacher_id' => $ann->id, 'similarity' => 1.0, 'recordings' => 2, 'named_talk' => true]], app(SpeakerVoiceLibrary::class)->rank($talkSubject));
    }

    /** A recording never vouches for itself, and the same-day rule holds for a talk reference too. */
    #[Test]
    public function a_named_talk_does_not_vouch_for_itself_or_its_own_service_day(): void
    {
        $ann = Preacher::factory()->create();
        $talk = $this->namedTalk($ann, [1.0, 0.0], '2024-05-12', PreacherSource::Manual);

        $this->assertSame([], app(SpeakerVoiceLibrary::class)->rank($talk));
        $this->assertSame([], app(SpeakerVoiceLibrary::class)->rank($this->embeddingOf($this->subject('2024-05-12', 'evening', [1.0, 0.0]))));
    }

    /**
     * A talk section of a held service, with its voice embedding.
     *
     * @param  list<float>  $vector
     * @return array{ServiceSection, SpeakerEmbedding}
     */
    private function serviceTalk(ChurchService $service, ?string $type, array $vector): array
    {
        $embedding = $this->talkEmbedding($vector, $service->date->toDateString(), $type === null ? [] : ['talk_type' => ['reviewed' => ['value' => $type]]]);
        $section = $embedding->serviceSection()->firstOrFail();
        $section->update(['church_service_item_id' => ChurchServiceItem::factory()->create(['church_service_id' => $service->id])->id]);

        return [$section->refresh(), $embedding];
    }

    /**
     * A talk whose speaker was set in review, with its voice embedding.
     *
     * @param  list<float>  $vector
     */
    private function namedTalk(Preacher $preacher, array $vector, string $date, PreacherSource $source): SpeakerEmbedding
    {
        return $this->talkEmbedding($vector, $date, ['talk_speaker' => ['reviewed' => [
            'preacher_id' => $preacher->id, 'preacher_name' => $preacher->name, 'source' => $source->value,
        ]]]);
    }

    /**
     * @param  list<float>  $vector
     * @param  array<string, mixed>  $metadata
     */
    private function talkEmbedding(array $vector, string $date, array $metadata = []): SpeakerEmbedding
    {
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => MediaProcessingLog::factory()->livestream()->create(['extracted_date' => $date])->id,
            'section_type' => ServiceSectionType::ShortTalk,
            'metadata' => $metadata,
        ]);

        return SpeakerEmbedding::factory()->create(['sermon_id' => null, 'service_section_id' => $section->id, 'embedding' => $vector]);
    }

    // ── A sermon's verdict ───────────────────────────────────────────────────

    #[Test]
    public function a_sermon_is_named_when_its_service_mention_and_its_voice_agree(): void
    {
        $brian = Preacher::factory()->create(['name' => 'Brian Hassler']);
        $this->libraryEntry($brian, [1.0, 0.0], '2012-03-04', PreacherSource::Id3);
        $sermon = $this->subject('2024-05-12', 'morning', [0.99, 0.141]);
        $this->mention('2024-05-12', 'morning', [$brian->id]);

        $verdict = app(SpeakerNaming::class)->verdictForSermon($sermon);

        $this->assertSame(SpeakerNamingVerdict::NAMED, $verdict->outcome);
        $this->assertSame($brian->id, $verdict->preacherId);
    }

    #[Test]
    public function a_mention_for_the_other_service_that_day_does_not_count_as_exact(): void
    {
        $brian = Preacher::factory()->create();
        $this->libraryEntry($brian, [1.0, 0.0], '2012-03-04', PreacherSource::Id3);
        $sermon = $this->subject('2024-05-12', 'morning', [0.99, 0.141]);
        $this->mention('2024-05-12', 'evening', [$brian->id]);

        $verdict = app(SpeakerNaming::class)->verdictForSermon($sermon);

        $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $verdict->outcome);
        $this->assertSame([$brian->id], $verdict->proposals);
    }

    /**
     * A mention's stored resolution is as old as the extraction. The preacher list has
     * changed since (variants, merges, aliases), so the spoken name is resolved again.
     */
    #[Test]
    public function a_mention_stored_as_unresolved_is_resolved_again_at_read_time(): void
    {
        $jon = Preacher::factory()->create(['name' => 'Jon Summers']);
        $this->libraryEntry($jon, [1.0, 0.0], '2012-03-04', PreacherSource::Id3);
        $sermon = $this->subject('2024-11-10', 'morning', [0.99, 0.141]);
        $this->staleMention('2024-11-10', 'morning', 'John Summers');

        $verdict = app(SpeakerNaming::class)->verdictForSermon($sermon);

        $this->assertSame(SpeakerNamingVerdict::NAMED, $verdict->outcome);
        $this->assertSame($jon->id, $verdict->preacherId);
    }

    /**
     * Stored candidates that no longer resolve (a merged or renamed preacher) are not trusted.
     */
    #[Test]
    public function a_stored_preacher_id_is_not_trusted_over_the_spoken_name(): void
    {
        $brian = Preacher::factory()->create(['name' => 'Brian Hassler']);
        $other = Preacher::factory()->create(['name' => 'Someone Else']);
        $this->libraryEntry($brian, [1.0, 0.0], '2012-03-04', PreacherSource::Id3);
        $sermon = $this->subject('2024-05-12', 'morning', [0.99, 0.141]);
        $this->staleMention('2024-05-12', 'morning', 'Brian Hassler', storedPreacherId: $other->id);

        $verdict = app(SpeakerNaming::class)->verdictForSermon($sermon);

        $this->assertSame($brian->id, $verdict->preacherId);
    }

    #[Test]
    public function a_superseded_extraction_is_not_evidence(): void
    {
        $brian = Preacher::factory()->create();
        $this->libraryEntry($brian, [1.0, 0.0], '2012-03-04', PreacherSource::Id3);
        $sermon = $this->subject('2024-05-12', 'morning', [0.99, 0.141]);
        $this->mention('2024-05-12', 'morning', [$brian->id], superseded: true);

        $verdict = app(SpeakerNaming::class)->verdictForSermon($sermon);

        $this->assertSame('voice', $verdict->basis);
        $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $verdict->outcome);
    }

    /**
     * Only a person who preaches names the preacher. The same document mentions the leader
     * and the reader by name.
     */
    #[Test]
    public function only_preaching_mentions_count(): void
    {
        $leader = Preacher::factory()->create();
        $this->libraryEntry($leader, [1.0, 0.0], '2012-03-04', PreacherSource::Id3);
        $sermon = $this->subject('2024-05-12', 'morning', [0.99, 0.141]);
        $this->mention('2024-05-12', 'morning', [$leader->id], role: 'leading');

        $verdict = app(SpeakerNaming::class)->verdictForSermon($sermon);

        $this->assertNotSame(SpeakerNamingVerdict::NAMED, $verdict->outcome);
    }

    #[Test]
    public function a_sermon_with_neither_evidence_waits(): void
    {
        $sermon = $this->subject('2024-05-12', 'morning', [1.0, 0.0]);

        $verdict = app(SpeakerNaming::class)->verdictForSermon($sermon);

        $this->assertSame(SpeakerNamingVerdict::WAITS, $verdict->outcome);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Silence embeds to a fixed vector, so a recording that is mostly silent matches whoever has a
     * mostly silent reference: section 4775 was heard as Steve Marchant from 25 s of sound in 182.
     */
    #[Test]
    #[TestWith([0.69, false])]
    #[TestWith([0.70, true])]
    #[TestWith([null, false])]
    public function a_recording_too_silent_to_judge_has_no_voice_evidence(?float $share, bool $heard): void
    {
        $this->libraryEntry(Preacher::factory()->create(), [1.0, 0.0], '2015-03-01', PreacherSource::Id3);
        $subject = $this->subject('2026-04-05', 'morning', [1.0, 0.0]);
        SpeakerEmbedding::query()->where('sermon_id', $subject->id)->update(['audible_share' => $share]);

        $voice = app(SpeakerNaming::class)->evidenceForSermon($subject)['voice'];

        $this->assertSame($heard, $voice !== []);
    }

    #[Test]
    #[TestWith([0.69, false])]
    #[TestWith([0.70, true])]
    #[TestWith([null, false])]
    public function a_mostly_silent_recording_is_not_a_reference_voice(?float $share, bool $used): void
    {
        $reference = $this->libraryEntry(Preacher::factory()->create(), [1.0, 0.0], '2015-03-01', PreacherSource::Id3);
        SpeakerEmbedding::query()->where('sermon_id', $reference->id)->update(['audible_share' => $share]);
        $subject = $this->subject('2026-04-05', 'morning', [1.0, 0.0]);

        $ranked = app(SpeakerVoiceLibrary::class)->rank($this->embeddingOf($subject));

        $this->assertSame($used, $ranked !== []);
    }

    #[Test]
    public function the_subject_and_reference_bars_are_set_apart(): void
    {
        config([
            'media-processing.speaker_identification.naming.subject_min_audible_share' => 0.5,
            'media-processing.speaker_identification.naming.reference_min_audible_share' => 0.9,
        ]);
        $reference = $this->libraryEntry(Preacher::factory()->create(), [1.0, 0.0], '2015-03-01', PreacherSource::Id3);
        $subject = $this->subject('2026-04-05', 'morning', [1.0, 0.0]);
        SpeakerEmbedding::query()->where('sermon_id', $subject->id)->update(['audible_share' => 0.6]);

        $this->assertNotSame([], app(SpeakerNaming::class)->evidenceForSermon($subject)['voice']);

        SpeakerEmbedding::query()->where('sermon_id', $reference->id)->update(['audible_share' => 0.6]);
        $this->app->forgetInstance(SpeakerVoiceLibrary::class);

        $this->assertSame([], app(SpeakerNaming::class)->evidenceForSermon($subject)['voice']);
    }

    // ── The Sunday rota as a written name (#1584) ────────────────────────────

    #[Test]
    public function the_rota_names_a_sermon_only_when_the_voice_agrees(): void
    {
        [$brian, $colin] = [Preacher::factory()->create(['name' => 'Brian Hassler']), Preacher::factory()->create(['name' => 'Colin Webb'])];
        $this->libraryEntry($brian, [1.0, 0.0], '2012-03-04', PreacherSource::Id3);
        $sermon = $this->subject('2024-05-12', 'morning', [0.99, 0.141]);
        $plan = RotaServicePlan::factory()->on('2024-05-12')->create(['preacher_id' => $brian->id, 'preacher_name' => $brian->name]);
        $naming = app(SpeakerNaming::class);

        $agrees = $naming->verdictForSermon($sermon);
        $this->assertSame([SpeakerNamingVerdict::NAMED, $brian->id], [$agrees->outcome, $agrees->preacherId]);

        // The rota is read as it stands, so the earlier name stops counting at once.
        $plan->update(['preacher_id' => $colin->id, 'preacher_name' => $colin->name]);
        $contradicts = $naming->verdictForSermon($sermon);
        $this->assertSame([SpeakerNamingVerdict::CONFLICT, null], [$contradicts->outcome, $contradicts->preacherId]);

        SpeakerEmbedding::query()->where('sermon_id', $sermon->id)->delete();
        $cannotConfirm = $naming->verdictForSermon($sermon->refresh());
        $this->assertSame([SpeakerNamingVerdict::PROPOSAL, null], [$cannotConfirm->outcome, $cannotConfirm->preacherId]);
        $this->assertSame([$colin->id], $cannotConfirm->proposals);
    }

    #[Test]
    public function the_rota_names_a_childrens_talk_only_when_the_voice_agrees(): void
    {
        [$brian, $colin] = [Preacher::factory()->create(['name' => 'Brian Hassler']), Preacher::factory()->create(['name' => 'Colin Webb'])];
        $this->libraryEntry($brian, [1.0, 0.0], '2012-03-04', PreacherSource::Id3);
        $service = ChurchService::factory()->create(['date' => '2024-05-12', 'service' => 'morning']);
        $embedding = $this->talkEmbedding([0.99, 0.141], '2024-05-12', ['talk_type' => ['reviewed' => ['value' => 'childrens_talk']]]);
        $section = $embedding->serviceSection()->firstOrFail();
        $section->update(['church_service_item_id' => ChurchServiceItem::factory()->create(['church_service_id' => $service->id])->id]);
        $section->refresh();
        $plan = RotaServicePlan::factory()->on('2024-05-12')->create(['preacher_id' => $colin->id, 'childrens_talk_speaker' => 'Brian Hassler']);

        $verdict = function () use ($section, $embedding): SpeakerNamingVerdict {
            $voice = app(SpeakerVoiceLibrary::class)->rank($embedding);

            return $this->rule()->decide(app(SpeakerNaming::class)->writtenEvidenceForSection($section), $voice);
        };

        $this->assertSame([SpeakerNamingVerdict::NAMED, $brian->id], [$verdict()->outcome, $verdict()->preacherId]);

        $plan->update(['childrens_talk_speaker' => 'Colin Webb']);
        $this->assertSame([SpeakerNamingVerdict::CONFLICT, null], [$verdict()->outcome, $verdict()->preacherId]);

        $written = app(SpeakerNaming::class)->writtenEvidenceForSection($section);
        $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $this->rule()->decide($written, [])->outcome);

        // Somebody chosen from the list is that preacher, whatever name was saved with them.
        $plan->update(['childrens_talk_preacher_id' => $brian->id]);
        $this->assertSame([SpeakerNamingVerdict::NAMED, $brian->id], [$verdict()->outcome, $verdict()->preacherId]);
    }

    #[Test]
    public function a_visitor_on_the_rota_is_kept_as_written_and_creates_no_preacher(): void
    {
        $sermon = $this->subject('2024-05-12', 'morning', [1.0, 0.0]);
        RotaServicePlan::factory()->on('2024-05-12')->create(['preacher_id' => null, 'preacher_name' => 'Terry Bear']);
        $preachers = Preacher::query()->count();

        $verdict = app(SpeakerNaming::class)->verdictForSermon($sermon);

        $this->assertNull($verdict->preacherId);
        $this->assertSame(['Terry Bear'], $verdict->unresolvedNames);
        $this->assertSame($preachers, Preacher::query()->count());
    }

    #[Test]
    public function the_rota_names_nobody_for_another_service_or_one_not_held_or_needing_cover(): void
    {
        $brian = Preacher::factory()->create(['name' => 'Brian Hassler']);
        $this->libraryEntry($brian, [1.0, 0.0], '2012-03-04', PreacherSource::Id3);
        $sermon = $this->subject('2024-05-12', 'morning', [1.0, 0.0]);
        $named = ['preacher_id' => $brian->id, 'preacher_name' => $brian->name];
        $evening = RotaServicePlan::factory()->on('2024-05-12')->evening()->create($named);
        $naming = app(SpeakerNaming::class);

        $this->assertNotSame(SpeakerNamingVerdict::NAMED, $naming->verdictForSermon($sermon)->outcome);

        $plan = RotaServicePlan::factory()->create([...$named, 'rota_sunday_id' => $evening->rota_sunday_id, 'not_held_here' => true]);
        $this->assertNotSame(SpeakerNamingVerdict::NAMED, $naming->verdictForSermon($sermon)->outcome);

        $plan->update(['not_held_here' => false, 'needs_cover' => [RotaRole::Preacher->value]]);
        $this->assertNotSame(SpeakerNamingVerdict::NAMED, $naming->verdictForSermon($sermon)->outcome);

        $plan->update(['needs_cover' => []]);
        $this->assertSame(SpeakerNamingVerdict::NAMED, $naming->verdictForSermon($sermon)->outcome);
    }

    /**
     * The rota's children's speaker is evidence about the children's talk only (#1595).
     */
    #[Test]
    #[TestWith(['partner_update', false])]
    #[TestWith(['church_update', false])]
    #[TestWith(['testimony', false])]
    #[TestWith([null, false])]
    #[TestWith(['none', false])]
    #[TestWith(['partner_update', true])]
    #[TestWith([null, true])]
    public function the_rotas_childrens_speaker_is_not_evidence_for_another_talk(?string $type, bool $linked): void
    {
        $brian = Preacher::factory()->create(['name' => 'Brian Hassler']);
        $this->libraryEntry($brian, [1.0, 0.0], '2012-03-04', PreacherSource::Id3);
        $service = ChurchService::factory()->create(['date' => '2024-05-12', 'service' => 'morning']);
        [$childrens] = $this->serviceTalk($service, 'childrens_talk', [0.99, 0.141]);
        [$other] = $this->serviceTalk($service, $type, [0.99, 0.141]);
        RotaServicePlan::factory()->on('2024-05-12')->create([
            'childrens_talk_speaker' => $linked ? null : $brian->name,
            'childrens_talk_preacher_id' => $linked ? $brian->id : null,
        ]);
        $naming = app(SpeakerNaming::class);

        $this->assertSame(SpeakerNamingVerdict::NAMED, $naming->verdictForSection($childrens)->outcome);
        $this->assertSame([], $naming->writtenEvidenceForSection($other));
        $this->assertSame(SpeakerNamingVerdict::PROPOSAL, $naming->verdictForSection($other)->outcome);
    }

    #[Test]
    public function other_written_evidence_survives_without_the_rotas_childrens_speaker(): void
    {
        [$brian, $colin] = [Preacher::factory()->create(['name' => 'Brian Hassler']), Preacher::factory()->create(['name' => 'Colin Webb'])];
        $this->libraryEntry($colin, [0.0, 1.0], '2012-03-04', PreacherSource::Id3);
        $service = ChurchService::factory()->create(['date' => '2024-05-12', 'service' => 'morning']);
        [$section] = $this->serviceTalk($service, 'partner_update', [0.141, 0.99]);
        RotaServicePlan::factory()->on('2024-05-12')->create(['childrens_talk_speaker' => $brian->name]);
        $this->mention('2024-05-12', 'morning', [$colin->id], role: 'other_talk');

        $verdict = app(SpeakerNaming::class)->verdictForSection($section);

        $this->assertSame([SpeakerNamingVerdict::NAMED, $colin->id], [$verdict->outcome, $verdict->preacherId]);
        $this->assertSame(['Colin Webb'], array_column(app(SpeakerNaming::class)->writtenEvidenceForSection($section), 'spoken_name'));
    }

    #[Test]
    public function a_change_of_talk_type_or_rota_changes_the_evidence_on_the_next_read(): void
    {
        $service = ChurchService::factory()->create(['date' => '2024-05-12', 'service' => 'morning']);
        [$section] = $this->serviceTalk($service, null, [1.0, 0.0]);
        $names = fn (): array => array_column(app(SpeakerNaming::class)->writtenEvidenceForSection($section->refresh()), 'spoken_name');

        $this->assertSame([], $names());
        $section->update(['metadata' => ['talk_type' => ['reviewed' => ['value' => 'childrens_talk']]]]);
        $this->assertSame([], $names(), 'no plan');

        $evening = RotaServicePlan::factory()->on('2024-05-12')->evening()->create(['childrens_talk_speaker' => 'Evening Speaker']);
        $this->assertSame([], $names(), 'another service');

        $plan = RotaServicePlan::factory()->create(['rota_sunday_id' => $evening->rota_sunday_id, 'childrens_talk_speaker' => 'Brian Hassler']);
        $this->assertSame(['Brian Hassler'], $names());

        $plan->update(['childrens_talk_speaker' => 'Colin Webb']);
        $this->assertSame(['Colin Webb'], $names());

        $plan->update(['needs_cover' => [RotaRole::ChildrensTalk->value]]);
        $this->assertSame([], $names(), 'needs cover');

        $plan->update(['needs_cover' => [], 'has_childrens_talk' => false]);
        $this->assertSame([], $names(), 'no children’s talk that morning');
        $plan->update(['has_childrens_talk' => true]);
        $this->assertSame(['Colin Webb'], $names());

        $plan->update(['needs_cover' => [], 'not_held_here' => true]);
        $this->assertSame([], $names(), 'not held here');

        $plan->update(['not_held_here' => false]);
        $service->update(['service' => 'other']);
        $this->assertSame([], $names(), 'other service');

        $service->update(['service' => 'morning']);
        $this->assertSame(['Colin Webb'], $names());
        $section->update(['metadata' => ['talk_type' => ['reviewed' => ['value' => 'testimony']]]]);
        $this->assertSame([], $names(), 'no longer a children’s talk');
    }

    private function rule(): SpeakerNamingRule
    {
        return app(SpeakerNamingRule::class);
    }

    /**
     * @param  list<float>  $vector
     */
    private function libraryEntry(Preacher $preacher, array $vector, string $date, PreacherSource $source): Sermon
    {
        $sermon = Sermon::factory()->create([
            'date' => $date,
            'service' => 'morning',
            'preacher_id' => $preacher->id,
            'preacher' => $preacher->name,
            'preacher_source' => $source->value,
        ]);
        SpeakerEmbedding::factory()->create(['sermon_id' => $sermon->id, 'embedding' => $vector]);

        return $sermon;
    }

    private function embeddingOf(Sermon $sermon): SpeakerEmbedding
    {
        return SpeakerEmbedding::query()->where('sermon_id', $sermon->id)->firstOrFail();
    }

    /**
     * An unnamed recording with a voice embedding.
     *
     * @param  list<float>  $vector
     */
    private function subject(string $date, string $service, array $vector): Sermon
    {
        $sermon = Sermon::factory()->create([
            'date' => $date,
            'service' => $service,
            'preacher_id' => null,
            'preacher_source' => PreacherSource::Default->value,
        ]);
        SpeakerEmbedding::factory()->create(['sermon_id' => $sermon->id, 'embedding' => $vector]);

        return $sermon->fresh();
    }

    private function staleMention(string $date, string $service, string $spoken, ?int $storedPreacherId = null): void
    {
        SpeakerNameMention::factory()->create([
            'speaker_name_extraction_id' => SpeakerNameExtraction::factory()->create(['superseded_at' => null])->id,
            'target_date' => $date,
            'target_service' => $service,
            'role' => 'preaching',
            'spoken_name' => $spoken,
            'resolution' => $storedPreacherId === null ? 'unresolved' : 'full_name',
            'preacher_id' => $storedPreacherId,
            'candidate_preacher_ids' => $storedPreacherId === null ? null : [$storedPreacherId],
        ]);
    }

    /**
     * @param  list<int>  $preacherIds
     */
    private function mention(string $date, ?string $service, array $preacherIds, string $role = 'preaching', bool $superseded = false, ?string $spoken = null): void
    {
        $extraction = SpeakerNameExtraction::factory()->create([
            'superseded_at' => $superseded ? now() : null,
        ]);

        SpeakerNameMention::factory()->create([
            'speaker_name_extraction_id' => $extraction->id,
            'target_date' => $date,
            'target_service' => $service,
            'role' => $role,
            'spoken_name' => $spoken ?? (count($preacherIds) === 1 ? (string) Preacher::query()->whereKey($preacherIds[0])->value('name') : 'Andrew'),
            'resolution' => count($preacherIds) === 1 ? 'full_name' : 'ambiguous',
            'preacher_id' => count($preacherIds) === 1 ? $preacherIds[0] : null,
            'candidate_preacher_ids' => $preacherIds,
        ]);
    }
}
