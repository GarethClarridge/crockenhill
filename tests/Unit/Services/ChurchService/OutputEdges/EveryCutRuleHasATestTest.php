<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\OutputEdges\OutputPasses\AfterSongSound;
use App\Services\ChurchService\OutputEdges\OutputPasses\AnsweredEdges;
use App\Services\ChurchService\OutputEdges\OutputPasses\AnswerIdentity;
use App\Services\ChurchService\OutputEdges\OutputPasses\AudibleCueOpenings;
use App\Services\ChurchService\OutputEdges\OutputPasses\DeadFeedOpeningCheck;
use App\Services\ChurchService\OutputEdges\OutputPasses\DependentOpening;
use App\Services\ChurchService\OutputEdges\OutputPasses\OpeningQuiet;
use App\Services\ChurchService\OutputEdges\OutputPasses\OperatorEdges;
use App\Services\ChurchService\OutputEdges\OutputPasses\OutOfDeadFeed;
use App\Services\ChurchService\OutputEdges\OutputPasses\PastTheSongsLastNote;
use App\Services\ChurchService\OutputEdges\OutputPasses\RecordingEnd;
use App\Services\ChurchService\OutputEdges\OutputPasses\SentenceStarts;
use App\Services\ChurchService\OutputEdges\OutputPasses\SentenceTheRecordingJoins;
use App\Services\ChurchService\OutputEdges\OutputPasses\SongChangeDip;
use App\Services\ChurchService\OutputEdges\OutputPasses\SongsMusic;
use App\Services\ChurchService\OutputEdges\OutputPasses\SpokenOpening;
use App\Services\ChurchService\OutputEdges\OutputPasses\UnresolvedIntervals;
use App\Services\ChurchService\OutputEdges\SongEnds\AgreedSpeech;
use App\Services\ChurchService\OutputEdges\SongEnds\LastNote;
use App\Services\ChurchService\OutputEdges\SongEnds\PlannedSongEvidence;
use App\Services\ChurchService\OutputEdges\SongEnds\SilenceOrSpeech;
use App\Services\ChurchService\OutputEdges\SongEnds\SongCutBefore;
use App\Services\ChurchService\OutputEdges\SongEnds\SongEnd;
use App\Services\ChurchService\OutputEdges\SongEnds\SongEnding;
use App\Services\ChurchService\OutputEdges\SongEnds\SongFade;
use App\Services\ChurchService\OutputEdges\SongEnds\SoundDiesAway;
use App\Services\ChurchService\OutputEdges\SongEnds\SpeechAfterSong;
use App\Services\ChurchService\OutputEdges\SongEnds\SpeechOverMusic;
use App\Services\ChurchService\OutputEdges\SongEnds\SpokenOutroRemoval;
use App\Services\ChurchService\OutputEdges\SongEnds\SpokenOutroSearch;
use App\Services\ChurchService\OutputEdges\SongEnds\SungWords;
use App\Services\ChurchService\OutputEdges\SongEnds\TailSpeech;
use App\Services\ChurchService\OutputEdges\SongEnds\VoiceLeftAtEnd;
use App\Services\ChurchService\OutputEdges\SpokenEnds\ClosingSongAnnouncement;
use App\Services\ChurchService\OutputEdges\SpokenEnds\KeptLine;
use App\Services\ChurchService\OutputEdges\SpokenEnds\LastLineSounds;
use App\Services\ChurchService\OutputEdges\SpokenEnds\LastWordSounds;
use App\Services\ChurchService\OutputEdges\SpokenEnds\NextLine;
use App\Services\ChurchService\OutputEdges\SpokenEnds\NextWordSound;
use App\Services\ChurchService\OutputEdges\SpokenEnds\SentenceStop;
use App\Services\ChurchService\OutputEdges\SpokenEnds\SermonBesideSong;
use App\Services\ChurchService\OutputEdges\SpokenEnds\SpokenEndTail;
use App\Services\ChurchService\OutputEdges\SpokenEnds\WordHeardElsewhere;
use App\Services\ChurchService\OutputEdges\WordEdges\ClosingAmen;
use App\Services\ChurchService\OutputEdges\WordEdges\DroppedSentence;
use App\Services\ChurchService\OutputEdges\WordEdges\DroppedWords;
use App\Services\ChurchService\OutputEdges\WordEdges\HeardOpening;
use App\Services\ChurchService\OutputEdges\WordEdges\HeardStart;
use App\Services\ChurchService\OutputEdges\WordEdges\OpeningInvitation;
use App\Services\ChurchService\OutputEdges\WordEdges\OpeningSentenceTail;
use App\Services\ChurchService\OutputEdges\WordEdges\ReadingHandover;
use App\Services\ChurchService\OutputEdges\WordEdges\SentenceCheckedEdge;
use App\Services\ChurchService\OutputEdges\WordEdges\SmearedStart;
use App\Services\ChurchService\OutputEdges\WordEdges\SongOpeningSentence;
use App\Services\ChurchService\OutputEdges\WordEdges\SongStartSentence;
use App\Services\ChurchService\OutputEdges\WordEdges\SplitJoin;
use App\Services\ChurchService\OutputEdges\WordEdges\WholeLines;
use App\Services\ChurchService\OutputEdges\WordEdges\WordPause;
use App\Services\ChurchService\OutputEdges\WordEdges\WordPlacedEdge;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Integration\Services\ChurchService\EdgeAnswerBindingTest;
use Tests\Integration\Services\ChurchService\JoinSplitPlanTest;
use Tests\Integration\Services\ChurchService\JoinStartPlacementTest;
use Tests\Integration\Services\ChurchService\OperatorOutputEdgeTest;
use Tests\Integration\Services\ChurchService\RuledEndingsRegressionTest;
use Tests\Integration\Services\ChurchService\SermonSongIntroductionCheckTest;
use Tests\Integration\Services\ChurchService\SongEndEdgesCandidateTest;
use Tests\Integration\Services\ChurchService\SongEndEdgesTest;
use Tests\Integration\Services\ChurchService\SpokenEdgeSentenceCheckTest;
use Tests\Integration\Services\ChurchService\SpokenEndBesideSongTest;
use Tests\Integration\Services\ChurchService\UnresolvedIntervalInBothOutputsTest;
use Tests\Integration\Services\ChurchService\WideOutputEdgeWindowsTest;
use Tests\Integration\Services\ChurchService\WordTimedOutputEdgesTest;
use Tests\Unit\Services\ChurchService\PrepareOutputEdgeEvidenceTest;
use Tests\Unit\Services\ChurchService\SongEndFadeSpeechTest;
use Tests\Unit\SpokenOutroRemovalTest;
use Tests\Unit\SpokenOutroSearchTest;

/**
 * Every rule of the cut planner is guarded by a test that fails when the rule does nothing.
 *
 * Each pair was found by switching the rule off and running the planner's tests (24 December 2026). This test cannot
 * repeat that. It keeps the list whole: a new rule must name its guard, and a guard may not be renamed or removed unnoticed.
 * To check a pair again, make the rule return what it was given and run its guard.
 */
class EveryCutRuleHasATestTest extends TestCase
{
    /** @var array<class-string, array{class-string<TestCase>, string}> */
    private const array GUARDS = [
        AfterSongSound::class => [SongEndEdgesTest::class, 'a_spoken_part_after_a_song_starts_once_the_songs_sound_stops'],
        AnswerIdentity::class => [EdgeAnswerBindingTest::class, 'changed_transcript_with_unchanged_timestamps_invalidates_an_answer'],
        AnsweredEdges::class => [EdgeAnswerBindingTest::class, 'unchanged_evidence_reuses_its_answer'],
        AudibleCueOpenings::class => [WordTimedOutputEdgesTest::class, 'an_early_spoken_cue_keeps_its_audible_opening'],
        DeadFeedOpeningCheck::class => [RuledEndingsRegressionTest::class, 'an_opening_mic_check_can_be_removed_without_losing_the_sermon_introduction'],
        DependentOpening::class => [WordTimedOutputEdgesTest::class, 'a_song_drops_only_a_matching_non_looping_linking_announcement'],
        OpeningQuiet::class => [WordTimedOutputEdgesTest::class, 'a_talk_that_opens_on_a_long_silence_starts_just_ahead_of_the_voice'],
        OperatorEdges::class => [OperatorOutputEdgeTest::class, 'an_end_set_by_ear_is_not_moved_by_word_timings'],
        OutOfDeadFeed::class => [SongEndEdgesCandidateTest::class, 'only_a_verified_zero_prefix_moves_the_song_start'],
        PastTheSongsLastNote::class => [WordTimedOutputEdgesTest::class, 'a_spoken_start_waits_for_the_songs_last_note_to_die_away'],
        SpokenOpening::class => [WordTimedOutputEdgesTest::class, 'a_detached_opening_uses_verified_denoised_speech_when_the_first_line_is_stretched'],
        RecordingEnd::class => [SongEndEdgesTest::class, 'a_section_ending_just_past_the_source_is_planned_to_the_source_end'],
        SentenceStarts::class => [WordTimedOutputEdgesTest::class, 'a_spoken_start_does_not_open_on_the_item_before_it'],
        SentenceTheRecordingJoins::class => [RuledEndingsRegressionTest::class, 'a_start_at_the_recordings_opening_is_not_moved_into_the_sentence_it_joins'],
        SongChangeDip::class => [RuledEndingsRegressionTest::class, 'the_next_song_starts_at_the_previous_songs_change_dip'],
        SongsMusic::class => [SongEndEdgesTest::class, 'a_song_opens_on_the_introduction_its_start_left_out'],
        UnresolvedIntervals::class => [UnresolvedIntervalInBothOutputsTest::class, 'an_interval_recovery_left_without_words_is_in_the_neighbouring_output_but_not_the_song'],
        AgreedSpeech::class => [SongEndEdgesTest::class, 'a_song_whose_outro_runs_under_the_talking_ends_when_the_outro_dies_with_the_talking_taken_out'],
        LastNote::class => [SongEndEdgesTest::class, 'a_song_keeps_its_last_note_up_to_the_talking'],
        PlannedSongEvidence::class => [PrepareOutputEdgeEvidenceTest::class, 'song_end_cuts_include_a_tail_ends_replaced_cut'],
        SilenceOrSpeech::class => [SongEndEdgesTest::class, 'speech_already_begun_keeps_the_earlier_end_even_with_tail_stems'],
        SongCutBefore::class => [SongEndEdgesTest::class, 'a_spoken_part_after_a_song_starts_once_the_songs_sound_stops'],
        SongEnd::class => [SongEndFadeSpeechTest::class, 'missing_stems_keep_the_existing_planner_decision'],
        SongEnding::class => [SongEndingTest::class, 'a_song_whose_sound_died_away_is_still_cut_where_the_next_item_starts'],
        SongFade::class => [SongEndEdgesTest::class, 'a_song_runs_on_through_its_outro_until_someone_starts_talking'],
        SoundDiesAway::class => [SongEndEdgesTest::class, 'a_song_ends_once_its_sound_has_died_away_before_the_cut'],
        SpeechAfterSong::class => [RuledEndingsRegressionTest::class, 'a_reading_after_a_song_does_not_use_its_last_lyric_as_the_speech_onset'],
        SpeechOverMusic::class => [RuledEndingsRegressionTest::class, 'song_ends_distinguish_held_words_from_the_following_speech'],
        SpokenOutroRemoval::class => [SpokenOutroRemovalTest::class, 'the_shared_planner_can_remove_the_entire_confirmed_return'],
        SpokenOutroSearch::class => [SpokenOutroSearchTest::class, 'the_shared_planner_can_follow_the_agreed_phrase_to_the_measured_return'],
        SungWords::class => [RuledEndingsRegressionTest::class, 'a_next_song_keeps_its_start_when_the_previous_song_ended_at_speech'],
        TailSpeech::class => [SongEndEdgesTest::class, 'without_lyrics_or_a_second_decode_the_tail_cut_stands'],
        VoiceLeftAtEnd::class => [SongEndEdgesTest::class, 'voice_left_before_a_silence_cut_is_taken_out_without_moving_the_cut'],
        ClosingSongAnnouncement::class => [WordTimedOutputEdgesTest::class, 'a_talk_ends_before_a_bare_song_announcement'],
        KeptLine::class => [SpokenEndBesideSongTest::class, 'a_kept_line_not_heard_at_its_cue_ends_where_a_later_copy_of_it_is_heard'],
        LastLineSounds::class => [WordTimedOutputEdgesTest::class, 'a_spoken_end_no_decode_places_leaves_tail_room_after_its_line'],
        LastWordSounds::class => [WordTimedOutputEdgesTest::class, 'a_spoken_end_keeps_its_last_word_whole'],
        NextLine::class => [SpokenEndBesideSongTest::class, 'the_sermon_end_never_crosses_the_next_lines_start'],
        NextWordSound::class => [RuledEndingsRegressionTest::class, 'an_end_on_the_next_words_onset_moves_into_the_quiet_before_its_sound'],
        SentenceStop::class => [WideOutputEdgeWindowsTest::class, 'a_spoken_end_inside_a_sentence_goes_on_to_the_stop_the_wide_decode_heard'],
        SermonBesideSong::class => [SermonSongIntroductionCheckTest::class, 'a_recording_end_join_requires_a_banked_answer_before_planning'],
        SpokenEndTail::class => [SpokenEndBesideSongTest::class, 'a_sermon_end_beside_a_song_keeps_a_tail_after_its_last_word'],
        WordHeardElsewhere::class => [RuledEndingsRegressionTest::class, 'a_dropout_inside_a_word_is_not_a_pause_to_end_in'],
        ClosingAmen::class => [WordTimedOutputEdgesTest::class, 'a_spoken_start_does_not_open_on_the_closing_amen_before_it'],
        DroppedSentence::class => [WordTimedOutputEdgesTest::class, 'a_spoken_start_goes_past_a_sentence_only_the_wide_decode_heard'],
        DroppedWords::class => [WordTimedOutputEdgesTest::class, 'a_spoken_start_waits_for_the_dropped_word_before_it_to_stop_sounding'],
        HeardOpening::class => [SongEndEdgesTest::class, 'a_song_ends_at_the_silence_before_the_first_heard_word_not_at_a_later_longer_pause'],
        HeardStart::class => [WordTimedOutputEdgesTest::class, 'a_song_start_is_not_moved_later_across_its_musical_opening'],
        OpeningInvitation::class => [WordTimedOutputEdgesTest::class, 'a_start_moved_inward_keeps_an_opening_invitation_and_never_opens_inside_a_sentence'],
        OpeningSentenceTail::class => [WordTimedOutputEdgesTest::class, 'a_fragment_the_recording_opens_on_is_not_recovered'],
        SentenceCheckedEdge::class => [SpokenEdgeSentenceCheckTest::class, 'an_agreed_move_keeps_a_split_thought_whole'],
        ReadingHandover::class => [WordTimedOutputEdgesTest::class, 'a_reading_can_leave_the_handover_with_the_previous_item'],
        SmearedStart::class => [JoinStartPlacementTest::class, 'a_start_over_a_smeared_first_word_begins_at_the_word_not_the_smear'],
        SongOpeningSentence::class => [RuledEndingsRegressionTest::class, 'a_song_start_inside_an_announcement_moves_after_its_sentence'],
        SongStartSentence::class => [RuledEndingsRegressionTest::class, 'a_song_start_inside_an_announcement_moves_after_its_sentence'],
        SplitJoin::class => [JoinSplitPlanTest::class, 'an_audio_join_with_dead_air_has_both_edges_placed_by_words'],
        WholeLines::class => [WordTimedOutputEdgesTest::class, 'no_words_preserves_whole_cue_and_records_the_reason'],
        WordPause::class => [WordTimedOutputEdgesTest::class, 'output_edges_use_the_largest_adjacent_pause'],
        WordPlacedEdge::class => [WordTimedOutputEdgesTest::class, 'output_edges_use_the_largest_adjacent_pause'],
    ];

    #[Test]
    public function every_rule_names_a_test_that_exists(): void
    {
        $rules = [];
        foreach (['OutputPasses', 'SongEnds', 'SpokenEnds', 'WordEdges'] as $folder) {
            foreach (glob(dirname(__DIR__, 5)."/app/Services/ChurchService/OutputEdges/{$folder}/*.php") ?: [] as $file) {
                $rules[] = "App\\Services\\ChurchService\\OutputEdges\\{$folder}\\".basename($file, '.php');
            }
        }

        self::assertEqualsCanonicalizing($rules, array_keys(self::GUARDS), 'Name the test that fails when a new rule is switched off.');
        foreach (self::GUARDS as $rule => [$test, $method]) {
            self::assertTrue(method_exists($test, $method), "{$rule} is guarded by {$test}::{$method}(), which does not exist.");
            self::assertNotEmpty((new ReflectionMethod($test, $method))->getAttributes(Test::class), "{$test}::{$method}() is not a test.");
        }
    }
}
