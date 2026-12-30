<?php

declare(strict_types=1);

namespace Tests\Integration\Services\ChurchService;

use App\Models\MediaProcessingLog;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SentenceStart;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\OutputEdges\WordEdges\SmearedStart;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\Media\Audio\EdgeWindowWords;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Support\ServiceArtifactDisk;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\RuledEndingsTestCase;

/**
 * J2 (audio-only plan §14.5b, causes C2 and C3): a spoken start begins at the first word of a sentence,
 * found from the words. Each case is a start the operator heard cut into speech at a join (11-21), on the
 * captured run that made it, with the lead-in decode the edge step now banks
 * ({@see OutputEdgeWordTimings::leadInWindow()}) captured from the staging media with the pipeline's own
 * edge-window request (host whisper.cpp, large-v3-turbo).
 */
class JoinStartPlacementTest extends RuledEndingsTestCase
{
    /** cada0690 (run 1245): the cue opens mid-sentence, so the start sat inside "particular text," at 2360.96. */
    #[Test]
    public function a_start_inside_a_sentence_moves_back_to_the_sentence_after_the_last_stop(): void
    {
        $start = $this->sermonStart('cada0690');

        $this->assertGreaterThanOrEqual(2356.5, $start['time'], json_encode($start, JSON_THROW_ON_ERROR));
        $this->assertLessThan(2357.1, $start['time'], 'before "It\'s customary", not on its onset');
        $this->assertSame(EdgeReason::SpokenStartSentence->value, $start['reason']);
        $this->assertSame('sentence_stop', $start['sentence_start']);
    }

    /**
     * af851a4b (run 1247): a start in a transcript gap, mid-sentence ("promised | and how God promised"). The sentence
     * begins 4.7 s earlier, over the end of the song before it, whose sound the start is held to
     * ({@see CueSafeExtractionPlan} after-song rule), so it is not carried back there: it asks.
     */
    #[Test]
    public function a_start_in_a_sentence_that_began_over_the_song_before_it_is_asked_about(): void
    {
        $plan = $this->planWithLeadIn('af851a4b');
        $entries = $this->startEntries($plan);

        $this->assertSame([EdgeReason::SpokenStartUnresolved->value], array_values(array_unique(array_column($entries, 'reason'))), json_encode($entries, JSON_THROW_ON_ERROR));
        $this->assertGreaterThanOrEqual(1995.7, $plan['segments'][1]['start_time']);
    }

    /**
     * 4a35cf41 (run 1016): the start fell inside "was right." after "Maybe Tyndale". The decode smears "Maybe" over 5 s
     * of silence; it was said just before "Ty", so the start sits there, not 4.5 s of dead air before it (J3).
     */
    #[Test]
    public function a_start_never_cuts_the_end_of_a_sentence_off_its_beginning(): void
    {
        $start = $this->sermonStart('4a35cf41');

        $this->assertGreaterThanOrEqual(2526.0, $start['time'], json_encode($start, JSON_THROW_ON_ERROR));
        $this->assertLessThanOrEqual(2526.63, $start['time'], 'before "Maybe", the sentence\'s first word');
    }

    /** 69a30297 (run 1106): "recently, | but if you go for a job interview"; the sentence opens "I don't know whether" (smeared). */
    #[Test]
    public function a_start_at_a_comma_is_not_a_sentence_start(): void
    {
        $start = $this->sermonStart('69a30297');

        $this->assertGreaterThanOrEqual(2286.0, $start['time'], json_encode($start, JSON_THROW_ON_ERROR));
        $this->assertLessThanOrEqual(2287.23, $start['time'], 'before "I", the sentence\'s first word');
    }

    /**
     * 928c74c8 (run 1293): the pause rule had carried the start 20.7 s on, to "every", in the decode's last
     * word. The sentence "I think we would all agree" begins 1.8 s before it (its "I" smeared back over 4 s), after the hymn's last word.
     */
    #[Test]
    public function a_start_carried_into_a_sentence_from_the_end_of_the_decode_returns_to_that_sentences_first_word(): void
    {
        $start = $this->sermonStart('928c74c8');

        $this->assertEqualsWithDelta(1518.84, $start['time'], 0.3, json_encode($start, JSON_THROW_ON_ERROR));
    }

    /**
     * 68c88f92 (run 948): the decode smears "Do" over 17 s of the song's outro, which survived into the sermon. "Do"
     * was said just before "have": the start is the first heard word (J3), 10 s on.
     */
    #[Test]
    public function a_start_over_a_smeared_first_word_begins_at_the_word_not_the_smear(): void
    {
        $plan = $this->planWithLeadIn('68c88f92');
        $entries = $this->startEntries($plan);

        $this->assertSame([EdgeReason::SpokenStartFirstWord->value], array_values(array_unique(array_column($entries, 'reason'))), json_encode($entries, JSON_THROW_ON_ERROR));
        // In the quiet before the breath, no longer on its onset: 1233 lost "Our" that way (#1548).
        $this->assertEqualsWithDelta(2199.91, $plan['segments'][1]['start_time'], 0.1);
        $this->assertSame([], CueSafeExtractionPlan::unresolvedEdges($plan['metadata']['cue_edge_widening']));
    }

    /**
     * A smeared word was said just before the next word heard at speaking pace, in the same sound: the start goes to where
     * that sound began, not a set word's length before the next word (#1548).
     *
     * @param  list<array{0: float, 1: float, 2: float}>  $sounds  From, to and level, over a quiet of -70 dB
     */
    #[Test]
    #[TestWith([[[9.7, 15.0, -20.0]], 9.2], 'said in 0.3 s')]
    #[TestWith([[[9.4, 15.0, -45.0]], 8.9], 'said slowly, and quietly')]
    #[TestWith([[[11.6, 15.0, -20.0]], 11.1], 'the next word timed early, over silence (988)')]
    #[TestWith([[[1.0, 1.02, -45.0], [9.7, 15.0, -20.0]], 9.2], 'a click long before')]
    #[TestWith([[], null], 'nothing heard at all')]
    public function a_smeared_word_opens_where_the_sound_of_the_next_word_begins(array $sounds, ?float $expected): void
    {
        $start = app(SmearedStart::class)->beforeTheWord(new OutputEdgeEvidence(new MediaProcessingLog), $this->levelsOf($sounds), 0.5, 10.0);

        $expected === null ? $this->assertNull($start) : $this->assertEqualsWithDelta($expected, $start ?? 0.0, 0.03);
    }

    /** 960's lead-in puts “At Christmas we give and receive” before the silence where it was actually said. */
    #[Test]
    public function a_smeared_word_does_not_trim_an_audible_opening_phrase(): void
    {
        $plan = $this->planWithLeadIn('960');

        // "At" is first heard at 2432.86, after a quiet.
        $this->assertEqualsWithDelta(2432.36, $plan['segments'][1]['start_time'], 0.03);
    }

    /** 929 still opens with its first words after a long lead-in of quiet service audio. */
    #[Test]
    public function a_loud_frame_does_not_restore_a_whole_lead_in(): void
    {
        $plan = $this->planWithLeadIn('929');

        // The breath before "If" is kept whole, from the quiet before it (#1548).
        $this->assertEqualsWithDelta(2019.3, $plan['segments'][1]['start_time'], 0.03);
    }

    /**
     * Quiet opening words run up to the first loud one, so the start goes back to where that sound began, however long
     * they last, and not a set time before the loud word (#1548). An earlier sound parted from it by a quiet may be a
     * quiet opening word too, where the classifier hears one stretch of speech.
     *
     * @param  list<array{0: float, 1: float, 2: float}>  $sounds  From, to and level, over a quiet of -70 dB
     * @param  float|null  $speechFrom  Where the classifier's speech begins, or null with no classifier
     */
    #[Test]
    #[TestWith([[[10.0, 15.0, -20.0]], 9.5], 'loud from the first word')]
    #[TestWith([[[7.0, 10.0, -45.0], [10.0, 15.0, -20.0]], 6.5], 'three seconds of quieter words first')]
    #[TestWith([[[7.0, 8.0, -45.0], [8.05, 10.0, -45.0], [10.0, 15.0, -20.0]], 6.5], 'a gap inside a word is no pause')]
    #[TestWith([[[9.1, 9.36, -45.0], [10.0, 15.0, -20.0]], 8.6, 5.0], 'a quiet word, a pause, then louder speech')]
    #[TestWith([[[6.0, 6.3, -45.0], [10.0, 15.0, -20.0]], 5.5, 5.0], 'a long pause after the quiet word')]
    #[TestWith([[[9.1, 9.36, -45.0], [10.0, 15.0, -20.0]], 8.6], 'no classifier to say it was not speech')]
    #[TestWith([[[3.0, 4.0, -45.0], [10.0, 15.0, -20.0]], 9.5, 5.0], 'an earlier sound outside the speech')]
    #[TestWith([[[9.1, 9.14, -45.0], [10.0, 15.0, -20.0]], 9.5, 5.0], 'a click')]
    #[TestWith([[[0.0, 1.4, -45.0], [10.0, 15.0, -20.0]], 9.5, 0.0], 'the end of what was being said before')]
    #[TestWith([[[0.0, 1.04, -45.0], [1.08, 1.4, -45.0], [10.0, 15.0, -20.0]], 9.5, 0.0], 'the end of a song dipping as it dies away (1244)')]
    #[TestWith([[[9.2, 9.7, -45.0], [10.0, 15.0, -20.0]], 8.7, 10.0], 'a breath the lead would open inside: the quiet before it (1233)')]
    #[TestWith([[[0.0, 6.0, -42.0], [6.0, 6.2, -48.0], [6.2, 10.0, -42.0], [10.0, 15.0, -20.0]], 6.0], 'a noisy room, never quiet (1119)')]
    public function a_start_bounded_by_sound_opens_where_that_sound_began(array $sounds, float $expected, ?float $speechFrom = null): void
    {
        $log = new MediaProcessingLog;
        if ($speechFrom !== null) {
            $log->audio_timeline_path = 'temp/smeared-start.json';
            Storage::fake(ServiceArtifactDisk::for($log->audio_timeline_path))->put($log->audio_timeline_path, json_encode([
                'model' => 'test', 'model_revision' => '1', 'window_seconds' => 5.0, 'audio_seconds' => 15.0,
                'windows' => array_map(static fn (int $window): array => ['start' => $window * 5.0, 'end' => $window * 5.0 + 5.0, 'music' => 0.0, 'speech' => $window * 5.0 >= $speechFrom ? 0.9 : 0.1], range(0, 2)),
            ], JSON_THROW_ON_ERROR));
        }
        $start = app(SmearedStart::class)->boundBySound(new OutputEdgeEvidence($log), $this->levelsOf($sounds), 1.0, 14.0);

        $this->assertEqualsWithDelta($expected, $start, 0.03);
    }

    /**
     * The operator heard 1091 start correctly at 16.05, after the background noise at the beginning of the recording,
     * and on 2026-12-29 accepted 15.29, where the sound of its first word begins (#1548).
     */
    #[Test]
    public function a_smeared_word_can_still_trim_the_approved_lead_in(): void
    {
        $plan = $this->planWithLeadIn('1091');

        $this->assertEqualsWithDelta(15.29, $plan['segments'][0]['start_time'], 0.02);
    }

    /**
     * What makes a start a sentence start is the transcript opening a sentence there and the sound going quiet before
     * it, however long the pause (#1548). 1040's "Last Sunday morning, Gareth | was preaching" was timed 1.4 s early.
     */
    #[Test]
    #[TestWith([0.6], 'a pause for breath')]
    #[TestWith([2.99], 'just under the three seconds once asked for')]
    #[TestWith([3.01], 'just over it')]
    #[TestWith([20.0], 'a long wait')]
    public function a_start_where_the_transcript_opens_a_sentence_after_a_quiet_is_kept(float $gap): void
    {
        $resume = 2.0 + $gap;
        $words = [['start' => 0.0, 'end' => 0.4, 'word' => 'Amen.'], ['start' => 1.0, 'end' => 1.5, 'word' => 'Last'], ['start' => 1.5, 'end' => 2.0, 'word' => 'Sunday'],
            ['start' => $resume, 'end' => $resume + 0.4, 'word' => 'morning']];
        $time = $resume - 0.1;
        $cues = [['start' => 0.0, 'end' => 0.4, 'text' => 'Amen.'], ['start' => $resume - 0.05, 'end' => $resume + 3.0, 'text' => 'Last Sunday morning Gareth was preaching']];
        $place = static fn (array $lines, SoundLevels $levels): string => SentenceStart::sentenceStartFor($words, $time, 0.0, false, $lines, $levels)['kind'];
        $quiet = $this->levelsQuietBetween(2.1, $resume);

        $this->assertSame('kept', $place($cues, $quiet));
        $this->assertSame('moved', $place($cues, $this->levelsQuietBetween(0.0, 0.0)), 'speech runs on into the start');
        $words[2]['end'] = $time;
        $this->assertSame('kept', SentenceStart::sentenceStartFor($words, $time, 0.0, false, $cues, $this->levelsQuietBetween(1.4, $resume))['kind'], 'a word drawn out over silence was not said there');
        $this->assertSame('moved', SentenceStart::sentenceStartFor($words, $time, 0.0, false, $cues, $this->levelsQuietBetween(1.8, $resume))['kind'], 'a word heard there was');
        $this->assertSame('moved', $place([$cues[0], [...$cues[1], 'text' => '...grace, seasoned with salt']], $quiet), 'the transcript says its line carries on (1308)');
        $this->assertSame('moved', $place([['start' => 0.0, 'end' => 0.4, 'text' => 'and'], [...$cues[1], 'text' => 'morning Gareth was preaching']], $quiet), 'no sentence opens there');
        $this->assertSame('moved', $place([['start' => 1.0, 'end' => $resume + 3.0, 'text' => 'Last Sunday morning']], $quiet), 'the line was already being said');
    }

    /**
     * Smear: a word opening a run decoded over 1 s, or any word over 3 s, was said at the end, before the next word by
     * the time its letters take at the pace of the words said after it. (This pinned a flat 0.33 s a word until #1548.)
     */
    #[Test]
    public function smeared_words_are_put_where_they_were_said(): void
    {
        $words = [
            ['start' => 0.0, 'end' => 4.0, 'word' => 'Maybe'], ['start' => 4.0, 'end' => 4.2, 'word' => 'Ty'],
            ['start' => 4.2, 'end' => 4.9, 'word' => 'was'], ['start' => 4.9, 'end' => 6.1, 'word' => 'recently,'],
            ['start' => 6.1, 'end' => 20.0, 'word' => 'do'], ['start' => 20.0, 'end' => 20.4, 'word' => 'have'],
        ];

        $retimed = DecodedWords::withoutSmear($words, array_map(static fn (array $word): array => $word, $words));

        // "Ty was have" take 1.3 s over nine letters.
        $this->assertEqualsWithDelta(4.0 - 5 * 1.3 / 9, $retimed[0]['start'], 0.001);
        $this->assertEqualsWithDelta(4.0, $retimed[0]['end'], 0.001);
        $this->assertTrue($retimed[0]['smeared']);
        $this->assertSame(4.9, $retimed[3]['start'], 'a slow word inside a run is not a smear');
        $this->assertFalse($retimed[3]['smeared']);
        $this->assertEqualsWithDelta(19.8, $retimed[4]['start'], 0.001, '"have" is said at a tenth of a second a letter');
        $this->assertEqualsWithDelta(20.0, $retimed[4]['end'], 0.001);
    }

    /** An estimated position cannot show that a start falls inside a word (32790 §504723, 1045). */
    #[Test]
    public function a_start_inside_where_a_drawn_out_word_was_put_is_not_inside_a_word(): void
    {
        $words = [['start' => 5.0, 'end' => 5.5, 'word' => 'Amen'], ['start' => 9.6, 'end' => 10.4, 'word' => 'Gareth'], ['start' => 10.4, 'end' => 10.9, 'word' => 'well']];
        $estimated = $words;
        $estimated[1]['smeared'] = true;

        $this->assertSame('moved', SentenceStart::sentenceStartFor($words, 10.0, 0.0)['kind']);
        $this->assertSame('kept', SentenceStart::sentenceStartFor($estimated, 10.0, 0.0)['kind']);
    }

    /** A smeared word with no word at speaking pace after it is left as decoded. */
    #[Test]
    public function a_smeared_word_with_nothing_after_it_is_left_as_decoded(): void
    {
        $words = [['start' => 0.0, 'end' => 5.0, 'word' => 'every']];

        $this->assertSame(0.0, DecodedWords::withoutSmear($words, $words)[0]['start']);
    }

    /** A start the lead-in decode puts at a sentence's first word is left where the earlier rules placed it. */
    #[Test]
    public function a_start_after_a_stop_is_kept(): void
    {
        $words = [['start' => 10.0, 'end' => 10.4, 'word' => 'Amen.'], ['start' => 11.0, 'end' => 11.3, 'word' => 'Now'], ['start' => 11.3, 'end' => 11.6, 'word' => 'then']];

        $result = SentenceStart::sentenceStartFor($words, 10.7, 0.0);

        $this->assertSame('kept', $result['kind']);
        $this->assertSame(10.7, $result['time']);
    }

    #[Test]
    public function a_pause_cannot_split_a_phrase_confirmed_by_the_transcript(): void
    {
        foreach ([2.99, 3.0, 3.01, 6.0] as $gap) {
            $resume = 2.0 + $gap;
            $words = [
                ['start' => 0.0, 'end' => 0.4, 'word' => 'Earlier.'],
                ['start' => 1.0, 'end' => 1.3, 'word' => 'Maybe'],
                ['start' => 1.3, 'end' => 1.6, 'word' => 'it'],
                ['start' => 1.6, 'end' => 2.0, 'word' => 'was'],
                ['start' => $resume, 'end' => $resume + 0.4, 'word' => 'right.'],
            ];
            $cues = [['start' => 1.0, 'end' => $resume + 0.4, 'text' => 'Maybe it was right.']];

            $result = SentenceStart::sentenceStartFor($words, $resume - 0.2, 0.0, false, $cues, $this->levelsQuietBetween(2.1, $resume));

            $this->assertSame('moved', $result['kind'], "Pause of {$gap} seconds");
            $this->assertSame('sentence_stop', $result['rule']);
            $this->assertLessThan(1.0, $result['time']);
        }
    }

    /** A pause alone does not make a start a sentence start ("was | right."): only a stop does. */
    #[Test]
    public function a_pause_inside_a_sentence_is_not_a_start_where_a_stop_is_in_reach(): void
    {
        $words = [['start' => 1.0, 'end' => 1.3, 'word' => 'Maybe'], ['start' => 1.3, 'end' => 1.6, 'word' => 'it'], ['start' => 1.6, 'end' => 1.9, 'word' => 'was'],
            ['start' => 3.0, 'end' => 3.3, 'word' => 'right.'], ['start' => 4.0, 'end' => 4.3, 'word' => 'Next']];
        $before = [['start' => 0.0, 'end' => 0.4, 'word' => 'Earlier.'], ...$words];

        $result = SentenceStart::sentenceStartFor($before, 3.0, 0.0);

        $this->assertSame('moved', $result['kind']);
        $this->assertSame('sentence_stop', $result['rule']);
        $this->assertLessThan(1.0, $result['time']);
    }

    /**
     * 939 (operator 12-01: "should have jumped the other way"): the start sat after "…look forward to." but inside that
     * word's stop, which the decode stretched over the silence after it, so J2 carried it back to "But we as believers".
     * A start inside a sentence's last word belongs to the sentence after it.
     */
    #[Test]
    public function a_start_inside_a_sentences_last_word_moves_on_to_the_next_sentence(): void
    {
        $words = [['start' => 1486.91, 'end' => 1487.62, 'word' => 'world?'], ['start' => 1488.32, 'end' => 1488.32, 'word' => 'But'],
            ['start' => 1491.82, 'end' => 1492.0, 'word' => 'wonderful'], ['start' => 1492.0, 'end' => 1492.26, 'word' => 'to'],
            ['start' => 1492.26, 'end' => 1492.59, 'word' => 'look'], ['start' => 1493.13, 'end' => 1493.62, 'word' => 'forward'],
            ['start' => 1493.7, 'end' => 1494.36, 'word' => 'to.'], ['start' => 1495.5, 'end' => 1495.5, 'word' => "We're"],
            ['start' => 1495.5, 'end' => 1495.5, 'word' => 'going']];

        $result = SentenceStart::sentenceStartFor($words, 1494.13, 1480.0);

        $this->assertSame('moved', $result['kind'], json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertSame('after_stop', $result['rule']);
        $this->assertEqualsWithDelta(1495.0, $result['time'], 0.001, 'before "We\'re", the next sentence\'s first word');
    }

    /**
     * 964 (operator 12-06: "It starts at 'rayer', clipping that sentence and word"): the de-smeared "prayer." sat
     * 2041.17–2041.50 s with "Father," straight after it. With no gap to cut in, the start was put halfway through
     * "prayer.". A word decoded at speaking length is not a stretched stop: the start never goes inside it.
     */
    #[Test]
    public function a_start_after_a_stop_at_speaking_length_is_never_cut_inside_that_word(): void
    {
        $words = [['start' => 2040.84, 'end' => 2041.17, 'word' => 'brief'], ['start' => 2041.17, 'end' => 2041.5, 'word' => 'prayer.'],
            ['start' => 2041.5, 'end' => 2042.42, 'word' => 'Father,'], ['start' => 2042.42, 'end' => 2042.66, 'word' => 'as']];

        $result = SentenceStart::sentenceStartFor($words, 2041.91, 2027.76, false);

        $this->assertSame('sentence_stop', $result['rule'] ?? null, json_encode($result, JSON_THROW_ON_ERROR));
        $this->assertGreaterThanOrEqual(2041.5, $result['time'], 'after "prayer." ends');
    }

    /**
     * The move on needs the transcript to agree the sentence is ending there: 939's line "…look forward to." ends 0.21 s
     * after its start. 1198's start sits 0.2 s into "everyone" of "Good evening everyone.", a line with 1.2 s to run,
     * and its start was ruled right back at "Good evening".
     */
    #[Test]
    public function only_a_start_the_transcript_puts_at_a_sentences_end_moves_on(): void
    {
        $this->assertTrue(SentenceStart::transcriptSentenceEndsAt([
            ['start' => 1492.76, 'end' => 1494.34, 'text' => 'forward to.'], ['start' => 1495.0, 'end' => 1498.9, 'text' => "We're going to turn in God's Word now to 2 Peter."],
        ], 1494.13), '939');
        $this->assertFalse(SentenceStart::transcriptSentenceEndsAt([
            ['start' => 88.6, 'end' => 89.14, 'text' => 'Thank you, Adrian.'], ['start' => 89.7, 'end' => 96.7, 'text' => 'Good evening everyone.'],
        ], 95.52), '1198');
    }

    /**
     * 1268, 1229 and 1060 (operator 12-01): a lead-in decoded without punctuation ("…sake Amen Amen We're going to have")
     * shows no sentence start, so J2 went back to a half-second pause: the congregation's Amen, 11 s into a prayer, or
     * "this | morning". The transcript's own punctuation says these starts sit between sentences. 1036's start sat
     * inside the line "we're going to have Mark's reading now", where J2's move was heard right.
     */
    #[Test]
    public function a_start_between_transcript_sentences_is_a_sentence_start(): void
    {
        $this->assertTrue(SentenceStart::transcriptSentenceGapAt([
            ['start' => 786.6, 'end' => 787.0, 'text' => 'Amen.'], ['start' => 788.26, 'end' => 788.86, 'text' => 'Amen.'],
            ['start' => 789.28, 'end' => 790.66, 'text' => "We're going to have our Bible reading now."],
        ], 789.28), '1268');
        $this->assertTrue(SentenceStart::transcriptSentenceGapAt([
            ['start' => 1737.14, 'end' => 1737.36, 'text' => 'Amen.'], ['start' => 1738.44, 'end' => 1741.05, 'text' => "I'll ask John, if you will, to come and do our Bible"],
        ], 1737.59), '1229');
        $this->assertTrue(SentenceStart::transcriptSentenceGapAt([
            ['start' => 1635.46, 'end' => 1636.0, 'text' => 'Thank you, Deborah.'], ['start' => 1643.6, 'end' => 1648.82, 'text' => 'The reading is taken from Luke chapter 23, verses 1 to 25.'],
        ], 1636.0), '1060');
        $this->assertFalse(SentenceStart::transcriptSentenceGapAt([
            ['start' => 1729.96, 'end' => 1731.46, 'text' => 'with all the verses'], ['start' => 1731.46, 'end' => 1734.2, 'text' => "we're going to have Mark's reading now"],
        ], 1732.42), '1036 sits inside a line');
        $this->assertFalse(SentenceStart::transcriptSentenceGapAt([
            ['start' => 1729.96, 'end' => 1731.46, 'text' => 'with all the verses'], ['start' => 1731.46, 'end' => 1734.2, 'text' => "We're going to have Mark's reading now"],
        ], 1731.46), 'a line that closes no sentence is no sentence end');
    }

    /**
     * 1233, 1328 and 967 (operator 12-01): the decode smeared the first word and stacked every word after it at one
     * instant, so J3 put the start before the next sentence ("and I've asked him"). Such a decode has no timing to
     * place a start by. 1256's and 1287's smeared first words, followed by words at speaking pace, were heard right.
     */
    #[Test]
    public function a_smeared_first_word_followed_by_stacked_words_places_no_start(): void
    {
        $stacked = [['start' => 1425.2, 'end' => 1425.53, 'word' => 'Our', 'smeared' => true],
            ...array_map(static fn (string $word): array => ['start' => 1425.53, 'end' => 1425.53, 'word' => $word], ['preacher', 'for', 'this', 'morning', 'is'])];
        $paced = [['start' => 1501.12, 'end' => 1501.45, 'word' => 'We', 'smeared' => true], ['start' => 1501.45, 'end' => 1501.78, 'word' => 'turn', 'smeared' => true],
            ['start' => 1501.78, 'end' => 1502.11, 'word' => 'in', 'smeared' => true], ['start' => 1502.11, 'end' => 1502.44, 'word' => 'our', 'smeared' => true],
            ['start' => 1502.44, 'end' => 1502.77, 'word' => 'Bibles', 'smeared' => true], ['start' => 1502.77, 'end' => 1503.43, 'word' => 'this']];

        $this->assertTrue(DecodedWords::stackedAfter($stacked, $stacked[0]['start']), '1233');
        $this->assertFalse(DecodedWords::stackedAfter($paced, $paced[0]['start']), '1256');
    }

    /** The search never goes before the floor, the previous part's end. */
    #[Test]
    public function a_start_is_never_moved_before_the_previous_parts_end(): void
    {
        $words = [['start' => 1.0, 'end' => 1.3, 'word' => 'Earlier.'], ['start' => 2.0, 'end' => 2.3, 'word' => 'and'], ['start' => 2.3, 'end' => 2.6, 'word' => 'so']];

        $result = SentenceStart::sentenceStartFor($words, 2.3, 1.9);

        $this->assertSame('moved', $result['kind']);
        $this->assertGreaterThanOrEqual(1.9, $result['time']);
        $this->assertLessThanOrEqual(2.0, $result['time']);
    }

    /**
     * 1164 (service 570, 2026-12-10): the sermon's lead-in decode heard only "Thank you." smeared over a window that holds
     * "…shows that it is just… Justice consists in the superior ruling over". Read as words, the silence before "Thank"
     * carried the start back to 1800.68, inside the sentence the sound resumes in after a dropout (operator 12-10, against
     * the 1101 ruling). A decode with no word at speaking pace heard no speech, so it is no evidence of where a sentence
     * begins and the start stays at "Justice consists".
     */
    #[Test]
    public function a_lead_in_decode_with_no_word_at_speaking_pace_moves_no_start(): void
    {
        $plan = $this->planWithLeadIn('1164');

        $this->assertSame([], $this->startEntries($plan), json_encode($this->startEntries($plan), JSON_THROW_ON_ERROR));
        $this->assertGreaterThanOrEqual(1808.0, $plan['segments'][1]['start_time'], 'at "Justice consists", not inside the resumed sentence');
    }

    /** Levels every 0.05 s for 30 s, sounding except between two times. */
    /** @param  list<array{0: float, 1: float, 2: float}>  $sounds  From, to and level, over a quiet of -70 dB */
    private function levelsOf(array $sounds): SoundLevels
    {
        return new SoundLevels(array_map(static function (int $step) use ($sounds): array {
            $time = $step * 0.02;
            $sound = array_find($sounds, static fn (array $sound): bool => $time >= $sound[0] - 0.001 && $time < $sound[1] - 0.001);

            return ['time' => $time, 'rms' => $sound[2] ?? -70.0];
        }, range(0, 750)), -50.0);
    }

    private function levelsQuietBetween(float $from, float $to): SoundLevels
    {
        return new SoundLevels(array_map(static fn (int $step): array => ['time' => $step * 0.05, 'rms' => $step * 0.05 >= $from && $step * 0.05 < $to ? -70.0 : -20.0], range(0, 600)), -50.0);
    }

    /** @return array<string, mixed> */
    private function sermonStart(string $case): array
    {
        $entries = $this->startEntries($this->planWithLeadIn($case));
        $this->assertNotSame([], $entries, $case.': no start entry');

        return $entries[array_key_last($entries)];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<array<string, mixed>>
     */
    private function startEntries(array $plan): array
    {
        return array_values(array_filter($plan['metadata']['cue_edge_widening'],
            static fn (array $entry): bool => $entry['edge'] === 'start' && in_array($entry['reason'] ?? null, [EdgeReason::SpokenStartSentence->value, EdgeReason::SpokenStartUnresolved->value, EdgeReason::SpokenStartFirstWord->value], true)));
    }

    /** @return array<string, mixed> */
    private function planWithLeadIn(string $case): array
    {
        $captured = json_decode((string) file_get_contents(base_path('tests/Fixtures/JoinStarts/lead-ins.json')), true, flags: JSON_THROW_ON_ERROR)[$case];
        $fixture = json_decode((string) gzdecode((string) file_get_contents(base_path("tests/Fixtures/RuledEndings/{$captured['run']}.json.gz"))), true, flags: JSON_THROW_ON_ERROR);
        if (isset($captured['rms_samples'])) {
            array_push($fixture['rms']['samples'], ...$captured['rms_samples']);
            usort($fixture['rms']['samples'], static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        }
        $log = $this->rebuild($fixture);
        $evidence = app(OutputEdgeWordTimings::class);
        $window = $evidence->leadInWindow($evidence->cues($log), $captured['section_start'], $log->duration);
        $words = array_map(static fn (array $word): array => [...$word, 'start' => $word['start'] + $captured['clip_start'], 'end' => $word['end'] + $captured['clip_start']],
            EdgeWindowWords::refitted($captured['words']));
        $identity = $evidence->identity($log, $window);
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity),
            ['identity' => $identity, 'words' => $words, 'compute_seconds' => 0.0, 'recorded_at' => now()->toIso8601String()], ['model' => $identity['model']]);

        return app(SermonExtractionPlanResolver::class)->resolve($log->fresh());
    }
}
