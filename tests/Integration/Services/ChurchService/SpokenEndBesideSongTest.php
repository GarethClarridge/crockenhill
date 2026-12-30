<?php

declare(strict_types=1);

namespace Tests\Integration\Services\ChurchService;

use App\Data\ChurchServiceTranscript;
use App\Enums\ServiceSectionType;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EvidenceNeeds;
use App\Services\ChurchService\OutputEdges\EvidenceStage;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\OutputEdges\SpokenEnds\NextLine;
use App\Services\ChurchService\OutputEdges\SpokenEnds\SermonBesideSong;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\ChurchService\SermonSongIntroductionCheck;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Sermon\SermonExtractionPlanResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Chat\CreateResponse;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\AudioTimelineFixture;
use Tests\Support\BanksNoWordOutputEdges;
use Tests\TestCase;

/**
 * Canary 12 (operator, 2026-10-06): sermon ends beside a song landed mid-word or mid-sentence.
 * 1028 clipped half of "nine" ("Number 749."); the cut sits in the pause after the last word, not
 * on its decoded end. Where the sermon ends beside a song is register K16 (2026-10-16): at the
 * line the banked introduction answer names ({@see SermonSongIntroductionCheck}), which replaced
 * running on to wherever the singing starts (K8).
 */
class SpokenEndBesideSongTest extends TestCase
{
    use BanksNoWordOutputEdges;
    use DatabaseTransactions;

    #[Test]
    #[TestWith(["Well, we're going to close with a hymn."])]
    #[TestWith(["So we're going to sing a hymn that we haven't sung before."])]
    #[TestWith(["Let's stand, shall we, and sing our concluding carol."])]
    public function a_clear_hymn_handover_after_amen_can_precede_the_first_line_in_the_question(string $handover): void
    {
        $log = $this->service([
            ['start' => 98.0, 'end' => 100.0, 'text' => 'In Jesus’ name. Amen.'],
            ['start' => 101.0, 'end' => 102.0, 'text' => 'Amen. Amen.'],
            ['start' => 104.0, 'end' => 108.0, 'text' => $handover],
            ['start' => 115.0, 'end' => 120.0, 'text' => 'It is in the hymn book.'],
        ], [['sermon', 0.0, 185.0], ['song', 185.0, 320.0]]);
        $spans = [['start_time' => 0.0, 'end_time' => 185.0]];
        $check = app(SermonSongIntroductionCheck::class);
        $this->assertSame(100.0, $check->read($log, $spans)['end'] ?? null);
        $this->assertFalse($check->prepare($log, $spans)['asked']);
    }

    #[Test]
    public function a_reading_closed_by_thanks_before_an_instruction_to_sing_needs_no_vote(): void
    {
        $log = $this->service([
            ['start' => 95.0, 'end' => 100.0, 'text' => 'We thank God for the reading of his word.'],
            ['start' => 101.0, 'end' => 104.0, 'text' => "Let's stand, shall we, again, as we sing number 737."],
        ], [['bible_reading', 0.0, 100.0], ['song', 101.0, 200.0], ['sermon', 201.0, 400.0]]);
        $spans = [['start_time' => 0.0, 'end_time' => 100.0], ['start_time' => 201.0, 'end_time' => 400.0]];
        $this->assertSame(100.0, app(SermonSongIntroductionCheck::class)->read($log, $spans, 0)['end'] ?? null);
    }

    /** The K16 tail must not include the first syllable of the following line (10-28 review). */
    #[Test]
    #[TestWith([99.9, 100.0, true])]
    #[TestWith([99.9, 100.0, true, 'Amen.'])]
    #[TestWith([100.15, 100.0, true])]
    #[TestWith([99.9, 99.95, false])]
    public function the_sermon_end_never_crosses_the_next_lines_start(float $wordEnd, float $nextStart, bool $decoded, string $nextText = "Let's stand and sing."): void
    {
        $log = $this->service([
            ['start' => 98.0, 'end' => 100.0, 'text' => 'Amen.'],
            ['start' => $nextStart, 'end' => 102.0, 'text' => $nextText],
        ], [['sermon', 0.0, 100.0], ['song', 105.0, 200.0]]);
        $spans = [['start_time' => 0.0, 'end_time' => 100.0]];
        $this->introduction($log, $spans, [1, false, 1], [1, false, 1]);
        $this->bank($log, 100.0, $decoded ? [
            ['start' => 99.0, 'end' => $wordEnd, 'word' => ' Amen.'],
            ['start' => $nextStart, 'end' => $nextStart + 0.2, 'word' => $nextText === 'Amen.' ? ' Amen.' : " Let's"],
        ] : []);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, $spans, sermonEnd: true);

        $this->assertSame($nextStart, $plan['segments'][0]['end_time'], json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
        $this->assertSame($nextStart, collect($plan['cue_edge_widening'])->last()['next_line_starts_at']);
    }

    /**
     * Run 1216: K16 keeps the unpunctuated last phrase before the repeated hymn number, and only there.
     * The second case needs a real gap before the phrase: 1216's own line "us what we've" runs past the
     * window's opening, which is clipped speech, not a pause to end in (7049cd9e5).
     */
    #[Test]
    #[TestWith(['426', 4183.46, 4184.82])]
    #[TestWith(["Let's stand", 4182.5, 4183.23])]
    public function the_k16_last_line_is_kept_before_a_bare_hymn_number(string $nextCue, float $previousLineEnd, float $expected): void
    {
        $log = $this->service([
            ['start' => 4162.4, 'end' => 4164.22, 'text' => 'Amen'],
            ['start' => 4182.6, 'end' => $previousLineEnd, 'text' => "us what we've"],
            ['start' => 4183.46, 'end' => 4184.08, 'text' => 'just been'],
            ['start' => 4184.08, 'end' => 4184.84, 'text' => 'talking about'],
            ['start' => 4184.84, 'end' => 4186.52, 'text' => $nextCue],
            ['start' => 4186.52, 'end' => 4187.3, 'text' => 'how deep'],
        ], [['sermon', 1939.25, 4185.0], ['song', 4185.0, 4360.0]]);
        $spans = [['start_time' => 1939.25, 'end_time' => 4185.0]];
        $this->introduction($log, $spans, [4, true, 4], [4, true, 4]);
        $this->bank($log, 4184.84, [
            ['start' => 4183.23, 'end' => 4183.24, 'word' => ' We'],
            ['start' => 4183.24, 'end' => 4183.47, 'word' => "'ve"],
            ['start' => 4183.47, 'end' => 4183.82, 'word' => ' just'],
            ['start' => 4183.82, 'end' => 4184.08, 'word' => ' been'],
            ['start' => 4184.08, 'end' => 4184.52, 'word' => ' talking'],
            ['start' => 4184.52, 'end' => 4184.82, 'word' => ' about'],
            ['start' => 4184.82, 'end' => 4185.28, 'word' => ' 4'],
            ['start' => 4186.03, 'end' => 4186.2, 'word' => '26'],
            ['start' => 4186.2, 'end' => 4186.47, 'word' => ','],
            ['start' => 4186.55, 'end' => 4186.94, 'word' => ' how'],
            ['start' => 4186.94, 'end' => 4187.21, 'word' => ' deep'],
            ['start' => 4187.51, 'end' => 4187.51, 'word' => '...'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, $spans, sermonEnd: true);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['end_time'], 0.02, json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
    }

    /**
     * 1077 and 1023: a looped transcript repeats a line as zero-length cues at one instant. The
     * old spoken stretch stopped advancing on them and the edge job spun until it timed out; the
     * question numbers them as lines and the answer's end is read past them.
     */
    #[Test]
    public function zero_length_cues_before_the_song_do_not_stop_the_end_being_found(): void
    {
        $repeat = ['start' => 1935.66, 'end' => 1935.66, 'text' => 'because you died for me,'];
        $log = $this->service([
            ['start' => 1919.78, 'end' => 1920.08, 'text' => 'Amen.'],
            ['start' => 1934.42, 'end' => 1935.66, 'text' => 'Because you died for me,'],
            $repeat, $repeat, $repeat,
            ['start' => 1935.66, 'end' => 1938.26, 'text' => 'I will remember you, my Lord,'],
        ], [['sermon', 0.0, 1920.08], ['song', 1921.4, 1942.7]], timeline: [[1900, 1940, 0.01, 0.8]]);
        $this->introduction($log, [['start_time' => 0.0, 'end_time' => 1920.08]], [6, true, 6], [6, true, 6]);

        $this->assertWordsAskedAround([1938.26], $log, [['start_time' => 0.0, 'end_time' => 1920.08]]);
    }

    /** 1028: the edge falls inside "749"; the decode ends "49" early, so the cut keeps a tail. */
    #[Test]
    public function a_sermon_end_beside_a_song_keeps_a_tail_after_its_last_word(): void
    {
        $log = $this->service([
            ['start' => 4111.56, 'end' => 4113.60, 'text' => 'Oh, how the grace of God amazes me.'],
            ['start' => 4113.66, 'end' => 4115.72, 'text' => 'Number 749.'],
            ['start' => 4130.92, 'end' => 4137.10, 'text' => 'The grace of God'],
        ], [['sermon', 1965.95, 4115.0], ['song', 4115.0, 4303.18]], timeline: [[4100, 4120, 0.01, 0.75], [4120, 4300, 0.66, 0.02]]);
        $this->introduction($log, [['start_time' => 1965.95, 'end_time' => 4115.0]], [2, true, 2], [2, true, 2]);
        $this->bank($log, 4115.72, [
            ['start' => 4112.78, 'end' => 4113.60, 'word' => ' amazes me.'],
            ['start' => 4113.66, 'end' => 4113.80, 'word' => ' Number'],
            ['start' => 4113.80, 'end' => 4114.43, 'word' => ' 7'],
            ['start' => 4114.45, 'end' => 4115.78, 'word' => '49.'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, [['start_time' => 1965.95, 'end_time' => 4115.0]], sermonEnd: true);

        $this->assertGreaterThanOrEqual(4115.98, $plan['segments'][0]['end_time']);
        $this->assertLessThanOrEqual(4116.72, $plan['segments'][0]['end_time']);
        $this->assertSame([], CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']), 'the answer says where it ends');
    }

    /**
     * 1193: whole-second cues end the kept line at 889.00 and start the next there, but its "do that" is decoded
     * 889.04–889.35: the next cue's start is drifted and cannot cut the kept line's last words off (defect-fix plan F6).
     */
    #[Test]
    public function a_kept_lines_last_word_decoded_after_the_next_cues_start_is_kept(): void
    {
        $log = $this->service([
            ['start' => 880.99, 'end' => 886.0, 'text' => 'the seed of his word, here at Crockenhill Baptist Church.'],
            ['start' => 887.0, 'end' => 889.0, 'text' => 'May God help us tonight, as we seek to do that.'],
            ['start' => 889.0, 'end' => 891.0, 'text' => "Let's stand and sing a song."],
            ['start' => 905.0, 'end' => 911.0, 'text' => 'How great thou art'],
        ], [['sermon', 51.0, 891.01], ['song', 891.01, 1100.0]], timeline: [[870, 891, 0.01, 0.8], [891, 1100, 0.7, 0.02]]);
        $this->introduction($log, [['start_time' => 51.0, 'end_time' => 891.01]], [2, false, 2], [2, false, 2]);
        $this->bank($log, 889.0, [
            ['start' => 887.94, 'end' => 888.08, 'word' => ' as'], ['start' => 888.09, 'end' => 888.27, 'word' => ' we'],
            ['start' => 888.70, 'end' => 888.92, 'word' => ' seek'], ['start' => 888.92, 'end' => 889.01, 'word' => ' to'],
            ['start' => 889.04, 'end' => 889.14, 'word' => ' do'], ['start' => 889.14, 'end' => 889.35, 'word' => ' that.'],
            ['start' => 889.52, 'end' => 889.63, 'word' => " Let's"], ['start' => 889.63, 'end' => 889.90, 'word' => ' stand'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, [['start_time' => 51.0, 'end_time' => 891.01]], sermonEnd: true);

        $this->assertGreaterThanOrEqual(889.35, $plan['segments'][0]['end_time']);
        $this->assertLessThan(889.52, $plan['segments'][0]['end_time']);
    }

    /**
     * 1191 and 952 after the 12-01 re-ask: the kept line closes the sermon's sentence and then runs on into the
     * start of the next ("…faithful to the Lord Jesus. Well, we'll pray and then we'll"). The sermon ends at the
     * sentence the line closed, the shorter whole-sentence end K16 prefers, not after "we'll". A tied answer's line
     * runs on into the introduction it keeps, so it is not stepped back.
     */
    #[Test]
    #[TestWith(['faithful to the Lord Jesus. Well, we\'ll pray and then we\'ll', ' Jesus.'])]
    #[TestWith(['this in his name amen now it may be that', ' Amen.'])]
    #[TestWith(['faithful to the Lord Jesus. Well, we\'ll pray and then we\'ll', ' Jesus.', true])]
    public function a_kept_line_running_on_past_its_sentence_ends_at_that_sentence(string $line, string $closingWord, bool $tied = false): void
    {
        $log = $this->service([
            ['start' => 1072.0, 'end' => 1075.5, 'text' => 'be encouraged, whatever comes your way, whatever trials or'],
            ['start' => 1075.5, 'end' => 1078.3, 'text' => 'challenges you might face to remain'],
            ['start' => 1078.3, 'end' => 1085.9, 'text' => $line],
            ['start' => 1085.9, 'end' => 1090.1, 'text' => 'move into a time of communion.'],
            ['start' => 1096.0, 'end' => 1100.0, 'text' => 'How great thou art'],
        ], [['sermon', 0.0, 1085.9], ['song', 1092.0, 1300.0]], timeline: [[1060, 1092, 0.01, 0.8], [1092, 1300, 0.7, 0.02]]);
        $spans = [['start_time' => 0.0, 'end_time' => 1085.9]];
        $kept = collect(app(SermonSongIntroductionCheck::class)->question($log, $spans)['lines'])
            ->first(fn (array $candidate): bool => str_ends_with($candidate['text'], $line))['n'];
        $this->introduction($log, $spans, [$kept, $tied, $kept], [$kept, $tied, $kept]);
        $this->bank($log, 1085.9, [
            ['start' => 1078.4, 'end' => 1079.0, 'word' => ' faithful'], ['start' => 1079.0, 'end' => 1079.6, 'word' => ' to the Lord'],
            ['start' => 1080.6, 'end' => 1081.2, 'word' => $closingWord], ['start' => 1082.0, 'end' => 1082.3, 'word' => ' Well,'],
            ['start' => 1082.4, 'end' => 1082.7, 'word' => " we'll"], ['start' => 1082.8, 'end' => 1083.2, 'word' => ' pray'],
            ['start' => 1083.3, 'end' => 1083.8, 'word' => ' and then'], ['start' => 1085.3, 'end' => 1085.8, 'word' => " we'll"],
            ['start' => 1086.0, 'end' => 1086.4, 'word' => ' move'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, $spans, sermonEnd: true);

        if ($tied) {
            $this->assertGreaterThanOrEqual(1085.8, $plan['segments'][0]['end_time'], 'a tied line runs on into the introduction K16 keeps');

            return;
        }
        $this->assertGreaterThanOrEqual(1081.2, $plan['segments'][0]['end_time'], json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
        $this->assertLessThan(1082.0, $plan['segments'][0]['end_time'], json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
    }

    /** 1273: the kept line ends "…in Jesus name Amen"; the "Amen." decoded 1.34 s into the next cue is the answer. */
    #[Test]
    public function an_amen_said_again_after_the_next_cues_start_is_not_the_kept_lines(): void
    {
        $log = $this->service([
            ['start' => 4026.12, 'end' => 4027.86, 'text' => 'pray these things in Jesus name'],
            ['start' => 4027.86, 'end' => 4029.06, 'text' => 'Amen'],
            ['start' => 4029.06, 'end' => 4032.90, 'text' => "Let's sing"],
            ['start' => 4034.30, 'end' => 4036.76, 'text' => 'When peace like a river'],
        ], [['sermon', 2088.46, 4033.0], ['song', 4033.0, 4294.3]], timeline: [[4010, 4033, 0.01, 0.8], [4033, 4290, 0.7, 0.02]]);
        $this->introduction($log, [['start_time' => 2088.46, 'end_time' => 4033.0]], [2, false, 2], [2, false, 2]);
        $this->bank($log, 4029.06, [
            ['start' => 4026.99, 'end' => 4027.38, 'word' => " Jesus'"], ['start' => 4027.38, 'end' => 4027.86, 'word' => ' name.'],
            ['start' => 4027.86, 'end' => 4029.06, 'word' => ' Amen.'], ['start' => 4030.40, 'end' => 4030.88, 'word' => ' Amen.'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, [['start_time' => 2088.46, 'end_time' => 4033.0]], sermonEnd: true);

        $this->assertLessThan(4030.40, $plan['segments'][0]['end_time'], json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
    }

    /**
     * 1304 under K16: the section ends mid-way through the preacher quoting the hymn, which ties
     * it to the sermon. The quotation goes in whole; "Let's stand and sing." on its own does not.
     */
    #[Test]
    public function a_tied_introduction_ends_before_the_call_to_stand_and_sing(): void
    {
        $log = $this->service([
            ['start' => 3697.06, 'end' => 3699.66, 'text' => 'Climb the steeps and cross the waves.'],
            ['start' => 3699.76, 'end' => 3702.58, 'text' => "Onward, tis our Lord's command."],
            ['start' => 3702.84, 'end' => 3704.54, 'text' => 'Jesus saves.'],
            ['start' => 3704.54, 'end' => 3705.48, 'text' => "Let's stand and sing."],
            ['start' => 3706.74, 'end' => 3708.74, 'text' => 'Amen.'],
            ['start' => 3736.74, 'end' => 3740.08, 'text' => 'Every man by the saints'],
        ], [['sermon', 1871.36, 3702.58], ['song', 3706.01, 3897.92]], timeline: [[3690, 3705, 0.01, 0.77], [3705, 3710, 0.59, 0.49], [3710, 3900, 0.8, 0.01]]);
        $spans = [['start_time' => 1871.36, 'end_time' => 3702.58]];
        $this->introduction($log, $spans, [3, true, 3], [3, true, 3]);
        $this->assertWordsAskedAround([3704.54], $log, $spans, 'the edge step decodes the window the answer\'s end reads');
        $this->bank($log, 3704.54, [
            ['start' => 3702.90, 'end' => 3703.10, 'word' => ' Jesus'],
            ['start' => 3703.20, 'end' => 3704.02, 'word' => ' saves.'],
            ['start' => 3704.64, 'end' => 3704.87, 'word' => " Let's"],
            ['start' => 3705.10, 'end' => 3705.66, 'word' => ' stand'],
        ]);

        $plans = app(CueSafeExtractionPlan::class);
        $plan = $plans->forSpans($log, $spans, sermonEnd: true);

        $this->assertGreaterThanOrEqual(3704.02, $plan['segments'][0]['end_time']);
        $this->assertLessThanOrEqual(3704.64, $plan['segments'][0]['end_time']);
        $this->assertSame([], CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
    }

    /**
     * 1219: the merged transcript carries the closing passage twice, on whole-second cues ~11 s early
     * and again on true times. K16 kept "and in no one else." at its early cue (3834.9–3836.9), where
     * the decode heard "Jesus said, I am the way and the truth": the end fell inside the quotation. The
     * line ends where a later copy of it is heard, before the call to stand.
     */
    #[Test]
    public function a_kept_line_not_heard_at_its_cue_ends_where_a_later_copy_of_it_is_heard(): void
    {
        [$log, $spans] = $this->closingPassageTwice();
        $plans = app(CueSafeExtractionPlan::class);
        $this->assertWordsAskedAround([3836.9], $log, $spans, 'the copies wait for the cut\'s own decode');
        $this->bank($log, 3836.9, $this->wordsHeardAtTheEarlyCue());
        $this->assertWordsAskedAround([3836.9, 3854.94], $log, $spans, 'the edge step decodes the later copy');
        $this->bank($log, 3854.94, [
            ['start' => 3852.60, 'end' => 3852.80, 'word' => ' and'],
            ['start' => 3852.90, 'end' => 3853.05, 'word' => ' in'],
            ['start' => 3853.20, 'end' => 3853.45, 'word' => ' no'],
            ['start' => 3853.50, 'end' => 3853.80, 'word' => ' one'],
            ['start' => 3853.90, 'end' => 3854.60, 'word' => ' else.'],
            ['start' => 3855.52, 'end' => 3855.80, 'word' => " Let's"],
        ]);

        $plan = $plans->forSpans($log, $spans, sermonEnd: true);

        $this->assertGreaterThanOrEqual(3854.6, $plan['segments'][0]['end_time']);
        $this->assertLessThanOrEqual(3855.48, $plan['segments'][0]['end_time']);
        $this->assertSame([], CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
    }

    /** As 1219, but no decode heard the line at either copy: which one was said is left to the operator. */
    #[Test]
    public function a_kept_line_heard_at_none_of_its_copies_is_left_to_the_operator(): void
    {
        [$log, $spans] = $this->closingPassageTwice();
        $this->bank($log, 3836.9, $this->wordsHeardAtTheEarlyCue());
        $this->bank($log, 3854.94, [['start' => 3852.60, 'end' => 3854.60, 'word' => ' Thank you.']]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, $spans, sermonEnd: true);

        $this->assertNotSame([], CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
    }

    /** The congregation's later "Amen." copies the kept line's text, but the preacher's was heard at its cue: it stands. */
    #[Test]
    public function a_kept_line_heard_at_its_cue_stands_despite_a_later_copy(): void
    {
        [$log, $spans] = $this->closingPassageTwice();
        $this->bank($log, 3836.9, [
            ['start' => 3835.00, 'end' => 3835.20, 'word' => ' and'],
            ['start' => 3835.30, 'end' => 3835.45, 'word' => ' in'],
            ['start' => 3835.50, 'end' => 3835.75, 'word' => ' no'],
            ['start' => 3835.80, 'end' => 3836.10, 'word' => ' one'],
            ['start' => 3836.15, 'end' => 3836.60, 'word' => ' else.'],
            ['start' => 3837.00, 'end' => 3837.25, 'word' => " Let's"],
        ]);
        $plans = app(CueSafeExtractionPlan::class);

        $plan = $plans->forSpans($log, $spans, sermonEnd: true);

        $this->assertWordsAskedAround([3836.9], $log, $spans);
        $this->assertGreaterThanOrEqual(3836.6, $plan['segments'][0]['end_time']);
        $this->assertLessThanOrEqual(3837.0, $plan['segments'][0]['end_time']);
    }

    /** A song's recorded start is no boundary: a line past it that the answer keeps goes in whole. */
    #[Test]
    public function a_thought_continuing_past_the_songs_recorded_start_goes_in_whole(): void
    {
        $log = $this->service($this->unfinishedThought(), [['sermon', 1871.36, 3702.58], ['song', 3706.01, 3897.92]],
            timeline: [[3600, 3710, 0.05, 0.8], [3710, 3900, 0.8, 0.02]]);
        $spans = [['start_time' => 1871.36, 'end_time' => 3702.58]];
        $this->introduction($log, $spans, [4, true, 4], [4, true, 4]);
        $plans = app(CueSafeExtractionPlan::class);
        $this->assertWordsAskedAround([3707.2], $log, $spans);
        $this->bank($log, 3707.2, [
            ['start' => 3706.15, 'end' => 3706.40, 'word' => ' sing'],
            ['start' => 3706.40, 'end' => 3706.55, 'word' => ' our'],
            ['start' => 3706.55, 'end' => 3706.80, 'word' => ' final'],
            ['start' => 3706.80, 'end' => 3707.15, 'word' => ' hymn.'],
        ]);

        $plan = $plans->forSpans($log, $spans, sermonEnd: true);

        $this->assertGreaterThanOrEqual(3707.15, $plan['segments'][0]['end_time']);
        $this->assertSame([], CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
    }

    /**
     * 1112 under K16 ("Let's stand to sing, I am trusting you, Lord Jesus." was ruled right under
     * K7): a bare call to sing and the song's title are no conclusion. The sermon ends at its own
     * last line, inside its section.
     */
    #[Test]
    public function a_bare_call_to_sing_is_left_out_of_the_sermon(): void
    {
        $log = $this->service([
            ['start' => 3741.20, 'end' => 3745.90, 'text' => 'trusting him to make us holy by his blood.'],
            ['start' => 3746.42, 'end' => 3747.32, 'text' => "Let's stand to sing,"],
            ['start' => 3747.80, 'end' => 3749.92, 'text' => 'I am trusting you, Lord Jesus.'],
            ['start' => 3758.86, 'end' => 3764.78, 'text' => 'I am trusting you, Lord Jesus,'],
        ], [['sermon', 2051.20, 3755.0], ['song', 3755.0, 3885.0]], timeline: [[3740, 3750, 0.01, 0.7], [3750, 3900, 0.65, 0.02]]);
        $spans = [['start_time' => 2051.20, 'end_time' => 3755.0]];
        $this->introduction($log, $spans, [1, false, 1], [1, false, 1]);
        $this->bank($log, 3745.90, [
            ['start' => 3744.20, 'end' => 3744.40, 'word' => ' holy'],
            ['start' => 3744.45, 'end' => 3744.85, 'word' => ' by'],
            ['start' => 3744.90, 'end' => 3745.30, 'word' => ' his'],
            ['start' => 3745.30, 'end' => 3745.85, 'word' => ' blood.'],
            ['start' => 3746.50, 'end' => 3746.80, 'word' => " Let's"],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, $spans, sermonEnd: true);

        $this->assertGreaterThanOrEqual(3745.85, $plan['segments'][0]['end_time']);
        $this->assertLessThanOrEqual(3746.50, $plan['segments'][0]['end_time']);
        $this->assertSame([], CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
    }

    /**
     * 1111: the introduction is a section of its own. The sermon runs on through it to the line
     * the answer keeps, across the boundary the old rule stopped at.
     */
    #[Test]
    public function a_sermon_conclusion_in_a_section_of_its_own_joins_the_sermon(): void
    {
        $log = $this->service($this->quotationAcrossTheSongStart(), [['sermon', 1871.36, 3702.58], ['other', 3702.70, 3709.0], ['song', 3710.0, 3897.92]],
            timeline: [[3690, 3710, 0.01, 0.78], [3710, 3900, 0.8, 0.01]]);
        $spans = [['start_time' => 1871.36, 'end_time' => 3702.58]];
        $this->introduction($log, $spans, [3, true, 3], [3, true, 3]);
        $this->bank($log, 3706.0, [
            ['start' => 3704.70, 'end' => 3705.10, 'word' => ' tidings'],
            ['start' => 3705.10, 'end' => 3705.40, 'word' => ' all'],
            ['start' => 3705.40, 'end' => 3705.95, 'word' => ' around.'],
            ['start' => 3706.20, 'end' => 3706.60, 'word' => " Let's"],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, $spans, sermonEnd: true);

        $this->assertGreaterThanOrEqual(3705.95, $plan['segments'][0]['end_time']);
        $this->assertLessThanOrEqual(3706.20, $plan['segments'][0]['end_time']);
    }

    /**
     * 962 (K16 reword, 2026-10-31): the sermon output takes in the Lord's Prayer as a part of its own,
     * and the answer ends the sermon at its own last line, before that part starts (operator 10-29:
     * either 3757.1 or through the prayer). The video ends there; the part the end falls before is
     * dropped, not cut back to a span that ends before it starts.
     */
    #[Test]
    public function an_end_before_a_trailing_part_drops_that_part(): void
    {
        $log = $this->service([
            ['start' => 3750.0, 'end' => 3754.0, 'text' => 'This is the hope we have in Christ.'],
            ['start' => 3754.0, 'end' => 3757.1, 'text' => "Let's pray together."],
            ['start' => 3758.5, 'end' => 3762.0, 'text' => 'Our Father, who art in heaven,'],
            ['start' => 3795.0, 'end' => 3801.5, 'text' => 'for ever and ever. Amen.'],
            ['start' => 3803.0, 'end' => 3806.0, 'text' => 'Lord, teach us how to pray aright'],
        ], [['sermon', 1956.64, 3757.86], ['prayer', 3757.86, 3802.0], ['song', 3802.41, 4030.64]],
            timeline: [[3700, 3802, 0.01, 0.8], [3802, 4030, 0.8, 0.02]]);
        $spans = [['start_time' => 1956.64, 'end_time' => 3757.86], ['start_time' => 3757.86, 'end_time' => 3802.0]];
        $this->introduction($log, $spans, [2, false, 2], [2, false, 2]);
        $this->bank($log, 3757.1, [
            ['start' => 3755.2, 'end' => 3755.9, 'word' => ' pray'],
            ['start' => 3756.0, 'end' => 3757.05, 'word' => ' together.'],
            ['start' => 3758.5, 'end' => 3758.8, 'word' => ' Our'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, $spans, sermonEnd: true);

        $this->assertCount(1, $plan['segments']);
        $this->assertSame(1956.64, $plan['segments'][0]['start_time']);
        $this->assertGreaterThanOrEqual(3757.05, $plan['segments'][0]['end_time']);
        $this->assertLessThan(3758.5, $plan['segments'][0]['end_time']);
    }

    /**
     * 962 and 1150 (item 5, 2026-11-04): the plan dropped the trailing prayer the K16 end falls
     * before, and the publication check then held the run because a selected section was not cut.
     * A dropped prayer is acceptable (operator 10-29), so the plan stands without review.
     */
    #[Test]
    public function a_trailing_prayer_the_end_falls_before_does_not_hold_the_sermon(): void
    {
        $log = $this->sermonWithTrailingPart('prayer');

        $plan = app(SermonExtractionPlanResolver::class)->resolve($log);

        $this->assertSame([], $plan['metadata']['plan_violations']);
        $this->assertCount(1, $plan['metadata']['ended_before_section_ids']);
        $this->assertFalse($plan['metadata']['requires_review']);
        $this->assertCount(1, $plan['segments']);
        $this->assertLessThan(3758.5, $plan['segments'][0]['end_time']);
    }

    /** A part of the sermon itself that the end falls before is sermon content dropped: still asked. */
    #[Test]
    public function a_trailing_sermon_part_the_end_falls_before_is_still_asked(): void
    {
        $log = $this->sermonWithTrailingPart('other');
        $sermon = $log->serviceSections()->where('section_type', ServiceSectionType::Sermon)->sole();
        $log->serviceSections()->where('section_type', ServiceSectionType::Other)->sole()
            ->update(['metadata' => ['sermon_continuation' => ['of_section_id' => $sermon->id, 'evidence' => 'Same sermon continues', 'source' => 'review']]]);

        $plan = app(SermonExtractionPlanResolver::class)->resolve($log->fresh());

        $this->assertContains('selected_section_not_cut', array_column($plan['metadata']['plan_violations'], 'kind'));
        $this->assertTrue($plan['metadata']['requires_review']);
    }

    /**
     * Never asked is evidence not yet gathered, as undecoded words are: the plan waits for the
     * edge step, which asks before it decodes. A re-cut route that plans first (`sermons:re-extract`)
     * therefore goes on to the edge step instead of refusing the run.
     */
    #[Test]
    public function an_end_beside_a_song_never_asked_about_waits_for_the_edge_step(): void
    {
        $log = $this->service($this->quotationAcrossTheSongStart(), [['sermon', 1871.36, 3702.58], ['song', 3702.70, 3897.92]],
            timeline: [[3690, 3710, 0.01, 0.78], [3710, 3900, 0.8, 0.01]]);
        $this->bank($log, 3702.58, [
            ['start' => 3701.70, 'end' => 3702.31, 'word' => ' command.'],
        ]);

        $this->expectException(OutputEdgeTimingsMissing::class);

        app(CueSafeExtractionPlan::class)->forSpans($log, [['start_time' => 1871.36, 'end_time' => 3702.58]], sermonEnd: true);
    }

    /** Asked, with no answer naming a line (content uncertainty): the end is the operator's. */
    #[Test]
    public function an_end_beside_a_song_with_no_answer_is_asked(): void
    {
        $log = $this->service($this->quotationAcrossTheSongStart(), [['sermon', 1871.36, 3702.58], ['song', 3702.70, 3897.92]],
            timeline: [[3690, 3710, 0.01, 0.78], [3710, 3900, 0.8, 0.01]]);
        $spans = [['start_time' => 1871.36, 'end_time' => 3702.58]];
        OpenAI::fake([CreateResponse::fake(['choices' => [['message' => ['content' => '{}']]]]), CreateResponse::fake(['choices' => [['message' => ['content' => '{}']]]])]);
        app(SermonSongIntroductionCheck::class)->prepare($log, $spans);
        $this->bank($log->fresh(), 3702.58, [
            ['start' => 3701.70, 'end' => 3702.31, 'word' => ' command.'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), $spans, sermonEnd: true);

        $this->assertCount(1, CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
        $this->assertSame(EdgeReason::SpokenEndUnresolved->value, collect($plan['cue_edge_widening'])->last()['reason']);
    }

    /** @return list<array{start: float, end: float, text: string}> */
    private function quotationAcrossTheSongStart(): array
    {
        return [
            ['start' => 3699.76, 'end' => 3702.58, 'text' => "Onward, tis our Lord's command."],
            ['start' => 3702.84, 'end' => 3704.54, 'text' => 'Jesus saves.'],
            ['start' => 3704.60, 'end' => 3706.00, 'text' => 'Spread the tidings all around.'],
            ['start' => 3706.10, 'end' => 3708.00, 'text' => "Let's stand and sing."],
            ['start' => 3736.74, 'end' => 3740.08, 'text' => 'Every man by the saints'],
        ];
    }

    /** @return list<array{start: float, end: float, text: string}> */
    private function unfinishedThought(): array
    {
        return [
            ['start' => 3699.76, 'end' => 3702.58, 'text' => "Onward, tis our Lord's command."],
            ['start' => 3702.84, 'end' => 3704.54, 'text' => 'Jesus saves.'],
            ['start' => 3704.54, 'end' => 3705.90, 'text' => "Let's stand and"],
            ['start' => 3706.10, 'end' => 3707.20, 'text' => 'sing our final hymn.'],
            ['start' => 3736.74, 'end' => 3740.08, 'text' => 'Every man by the saints'],
        ];
    }

    /**
     * Canary 11 (F07 after a reading, 6/6): the speech before a song is rightly left out of a
     * reading, and a reading inside the sermon's composition is not its end.
     */
    #[Test]
    public function only_the_sermon_outputs_end_runs_on_to_the_song(): void
    {
        $log = $this->service([
            ['start' => 3699.76, 'end' => 3702.58, 'text' => "Onward, tis our Lord's command."],
            ['start' => 3702.84, 'end' => 3704.54, 'text' => 'Jesus saves.'],
        ], [['bible_reading', 3600.0, 3702.0], ['song', 3706.01, 3897.92], ['sermon', 3900.0, 5000.0]]);

        $this->bank($log, 3702.0, []);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, [['start_time' => 3600.0, 'end_time' => 3702.0]]);

        // Its line's end, 3702.58, and tail room of half the pause before the next line (register E8).
        $this->assertEqualsWithDelta(3702.71, $plan['segments'][0]['end_time'], 0.001, 'the cut line stays whole; the next is not taken');
    }

    /** Only a song's start pulls the end on: the next item spoken keeps its own boundary. */
    #[Test]
    public function a_sermon_end_beside_a_spoken_item_is_not_extended(): void
    {
        $log = $this->service([
            ['start' => 3699.76, 'end' => 3702.58, 'text' => 'and that is the end of my sermon.'],
            ['start' => 3702.84, 'end' => 3704.54, 'text' => 'Let us pray.'],
        ], [['sermon', 1871.36, 3702.58], ['prayer', 3702.84, 3760.0]]);

        $this->assertWordsAskedAround([], $log, [['start_time' => 1871.36, 'end_time' => 3702.58]]);
    }

    /**
     * 1117: the sermon's cut (3980.15) sits in a 0.6 s gap between "Amen." and "Well, let's stand
     * and sing", touching no cue, so no words were decoded and the cut was never checked; canary 11
     * heard the "Amen" lost. A wordless edge in a short gap between two lines is decoded, and the
     * cut goes in the pause nearest it.
     */
    #[Test]
    public function an_edge_in_a_short_gap_between_two_lines_is_decoded_and_placed_in_the_nearest_pause(): void
    {
        $amen = ['start' => 3979.52, 'end' => 3980.00, 'text' => 'Amen.'];
        $next = ['start' => 3980.58, 'end' => 3982.52, 'text' => "Well, let's stand and sing."];
        $log = $this->service([
            ['start' => 3974.44, 'end' => 3977.80, 'text' => "Hear our prayer. We ask it in Jesus' name. Amen."],
            $amen,
            $next,
        ], [['sermon', 2157.84, 3980.15], ['other', 3980.57, 4005.0], ['song', 4013.12, 4175.0]]);
        $evidence = app(OutputEdgeWordTimings::class);

        $window = $evidence->window($evidence->cues($log), 3980.15, $log->duration, $log);

        $this->assertNotNull($window);
        $this->assertSame(['start' => 3978.52, 'end' => 3983.52], ['start' => $window['start'], 'end' => $window['end']]);
        $this->bank($log, 3980.15, [
            ['start' => 3976.90, 'end' => 3977.40, 'word' => ' name.'],
            ['start' => 3979.70, 'end' => 3980.38, 'word' => ' Amen.'],
            ['start' => 3980.66, 'end' => 3980.95, 'word' => ' Well,'],
            ['start' => 3981.00, 'end' => 3981.30, 'word' => " let's"],
            ['start' => 3981.30, 'end' => 3981.70, 'word' => ' stand'],
            ['start' => 3981.70, 'end' => 3981.90, 'word' => ' and'],
            ['start' => 3981.90, 'end' => 3982.40, 'word' => ' sing.'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, [['start_time' => 2157.84, 'end_time' => 3980.15]]);

        $this->assertGreaterThanOrEqual(3980.38, $plan['segments'][0]['end_time']);
        $this->assertLessThanOrEqual(3980.66, $plan['segments'][0]['end_time']);
    }

    /** A long gap between lines is no edge inside speech: it keeps the whole-cue rule, unread. */
    #[Test]
    public function an_edge_in_a_long_gap_is_not_decoded(): void
    {
        $log = $this->service([
            ['start' => 3747.80, 'end' => 3749.92, 'text' => 'I am trusting you, Lord Jesus.'],
            ['start' => 3758.86, 'end' => 3764.78, 'text' => 'I am trusting you, Lord Jesus,'],
        ], [['sermon', 2051.20, 3755.0]]);
        $evidence = app(OutputEdgeWordTimings::class);

        $this->assertNull($evidence->window($evidence->cues($log), 3755.0, $log->duration, $log));
    }

    /**
     * Canary 128 (11-21): the reading's "Amen." is cued 1509.8–1510.4, the next cue starts early (1510.0), and
     * the edge decode puts the next line's first word, "Well,", at 1509.94, inside the Amen. The decoded onset is no pause, so it never bounds the end (it
     * fell at 1510.31, the Amen's loudest point). The Amen's sound is gone by 1510.6 and "Well," rises at 1511.3:
     * the end goes in the quiet between them.
     */
    #[Test]
    public function an_end_beside_a_song_goes_in_the_quiet_after_a_word_the_decode_overlaps(): void
    {
        $log = $this->service([
            ['start' => 1500.0, 'end' => 1509.8, 'text' => 'who is doing his work.'],
            ['start' => 1509.8, 'end' => 1510.4, 'text' => 'Amen.'],
            ['start' => 1510.0, 'end' => 1516.0, 'text' => "Well, we're going to look at that passage in just a few moments."],
        ], [['sermon', 0.0, 1510.4], ['song', 1530.0, 1700.0]]);
        $this->withLevels($log, [[1510.65, 1511.25, -75.0], [1510.55, 1510.65, -52.0]]);
        $spans = [['start_time' => 0.0, 'end_time' => 1510.4]];
        $this->introduction($log, $spans, [2, false, 2], [2, false, 2]);
        $this->bank($log, 1510.4, [
            ['start' => 1508.9, 'end' => 1509.7, 'word' => ' work.'],
            ['start' => 1509.8, 'end' => 1509.94, 'word' => ' Amen.'],
            ['start' => 1509.94, 'end' => 1510.01, 'word' => ' Well,'],
            ['start' => 1511.3, 'end' => 1511.5, 'word' => ' we'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, $spans, sermonEnd: true);

        $this->assertGreaterThan(1510.54, $plan['segments'][0]['end_time'], json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
        $this->assertLessThan(1511.3, $plan['segments'][0]['end_time']);
    }

    #[Test]
    #[TestWith([98.5, 100.0, 100.0])]
    #[TestWith([100.3, 99.5, 99.9])]
    public function continuous_speech_cannot_be_settled_by_a_pause_inside_the_next_line(float $start, float $cut, float $expected): void
    {
        $word = ['start' => 99.2, 'end' => 99.9, 'word' => ' Amen.', 'window_start' => 96.0];
        $cues = [
            ['start' => 95.0, 'end' => 100.0, 'text' => 'Amen.'],
            ['start' => $start, 'end' => 115.0, 'text' => 'Please stand and we will sing our next hymn together.'],
        ];
        $samples = [];
        for ($i = 950; $i < 1150; $i++) {
            $samples[] = ['time' => $i / 10, 'rms' => $i >= 1069 && $i < 1072 ? -80.0 : -25.0];
        }

        $end = app(NextLine::class)->before(
            ['time' => $cut, 'word_before' => $word], $cues,
            ['end' => 100.0, 'ties_to_sermon' => null, 'line' => 'Amen.'], [$word], new SoundLevels($samples, -50.0),
        );

        self::assertSame($expected, $end['time']);
        self::assertTrue($end['end_by_sound']['continuous_sound']);
    }

    #[Test]
    public function a_quiet_after_the_entire_next_cue_cannot_finish_an_overlapping_word(): void
    {
        $cues = [
            ['start' => 98.0, 'end' => 100.0, 'text' => 'Amen.'],
            ['start' => 98.5, 'end' => 101.0, 'text' => 'Please stand.'],
        ];
        $word = ['start' => 99.2, 'end' => 99.9, 'word' => ' Amen.', 'window_start' => 96.0];
        $levels = new SoundLevels([
            ['time' => 99.9, 'rms' => -25.0],
            ['time' => 100.0, 'rms' => -25.0],
            ['time' => 101.0, 'rms' => -25.0],
            ['time' => 101.1, 'rms' => -80.0],
            ['time' => 101.3, 'rms' => -25.0],
        ], -50.0);
        $end = app(NextLine::class)->before(
            ['time' => 100.0, 'word_before' => $word], $cues,
            ['end' => 100.0, 'ties_to_sermon' => null, 'line' => 'Amen.'], [$word], $levels,
        );

        self::assertSame(100.0, $end['time']);
        self::assertTrue($end['end_by_sound']['continuous_sound']);
    }

    /**
     * A next cue that starts well before the kept word ("Amen." decoded 99.2–99.9, the next cue at 98.5) no longer
     * cuts into it. With the sound up through the whole stretch after the word there is no quiet to end in, so the end is
     * the operator's to place.
     */
    #[Test]
    public function an_end_raised_out_of_a_word_into_continuous_sound_is_left_to_the_operator(): void
    {
        $log = $this->service([
            ['start' => 98.0, 'end' => 100.0, 'text' => 'Amen.'],
            ['start' => 98.5, 'end' => 102.0, 'text' => "Let's stand and sing."],
        ], [['sermon', 0.0, 100.0], ['song', 105.0, 200.0]]);
        $this->withLevels($log, [], 50.0);
        $spans = [['start_time' => 0.0, 'end_time' => 100.0]];
        $this->introduction($log, $spans, [1, false, 1], [1, false, 1]);
        $this->bank($log, 100.0, [
            ['start' => 99.2, 'end' => 99.9, 'word' => ' Amen.'],
            ['start' => 100.4, 'end' => 100.6, 'word' => " Let's"],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log, $spans, sermonEnd: true);

        $this->assertNotSame([], CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']), json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
        $this->assertGreaterThanOrEqual(99.9, $plan['segments'][0]['end_time']);
        $this->assertLessThanOrEqual(100.4, $plan['segments'][0]['end_time']);
    }

    /**
     * The run's level log: speech at −25 dB every 0.02 s across the cues, each stretch at its level
     * (later over earlier), and the threshold pinned at −50 dB.
     *
     * @param  list<array{0: float, 1: float, 2: float}>  $stretches
     * @param  float  $from  Where the 400 s of levels begin
     */
    private function withLevels(MediaProcessingLog $log, array $stretches, float $from = 1400.0): void
    {
        config(['media-processing.segmentation.adaptive_thresholds.enabled' => false, 'media-processing.segmentation.rms_threshold' => -50.0]);
        $lines = [];
        for ($step = 0; $step < 20000; $step++) {
            $time = $from + $step * 0.02;
            $level = -25.0;
            foreach ($stretches as [$stretchFrom, $stretchTo, $stretchLevel]) {
                if ($time >= $stretchFrom - 0.0001 && $time < $stretchTo - 0.0001) {
                    $level = $stretchLevel;
                }
            }
            $lines[] = sprintf('frame:%d pts:%d pts_time:%.2f', $step, $step * 960, $time);
            $lines[] = 'lavfi.astats.Overall.RMS_level='.sprintf('%.1f', $level);
        }
        $log->forceFill(['rms_log_path' => 'service-transcripts/spoken-end.rms.log'])->save();
        Storage::disk('local')->put('service-transcripts/spoken-end.rms.log', implode("\n", $lines)."\n");
    }

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{0: string, 1: float, 2: float}>  $sections
     * @param  list<array{0: float|int, 1: float|int, 2: float, 3: float}>|null  $timeline
     */
    private function service(array $cues, array $sections, ?array $timeline = null): MediaProcessingLog
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000,
            'audio_timeline_path' => $timeline !== null ? 'service-transcripts/spoken-end.classes.json' : null]);
        if ($timeline !== null) {
            Storage::disk('local')->put('service-transcripts/spoken-end.classes.json', AudioTimelineFixture::json($timeline, 5000.0));
        }
        $log->putServiceTranscriptPath('temp/spoken-end.json');
        Storage::disk('local')->put('temp/spoken-end.json', json_encode(ChurchServiceTranscript::fromCues($cues, 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));

        foreach ($sections as [$type, $start, $end]) {
            ServiceSection::factory()->create([
                'media_processing_log_id' => $log->id,
                'section_type' => ServiceSectionType::from($type),
                'start_time' => $start,
                'end_time' => $end,
            ]);
        }

        return $log->fresh();
    }

    /**
     * 1219's closing passage (2023-07-16 morning), cued twice; K16 keeps the first "Our trust must be in
     * him, and in no one else.", one line since its two cues close a sentence (item 6, 11-04).
     *
     * @return array{0: MediaProcessingLog, 1: list<array{start_time: float, end_time: float}>}
     */
    private function closingPassageTwice(): array
    {
        $log = $this->service([
            ['start' => 3820.9, 'end' => 3822.9, 'text' => 'great things he has done.'],
            ['start' => 3824.9, 'end' => 3826.9, 'text' => 'Jesus said,'],
            ['start' => 3826.9, 'end' => 3827.9, 'text' => 'I am the way,'],
            ['start' => 3833.9, 'end' => 3834.9, 'text' => 'Our trust must be in him,'],
            ['start' => 3834.9, 'end' => 3836.9, 'text' => 'and in no one else.'],
            ['start' => 3836.9, 'end' => 3837.9, 'text' => "Let's stand, shall we?"],
            ['start' => 3849.28, 'end' => 3851.62, 'text' => 'Our trust must be in him,'],
            ['start' => 3852.52, 'end' => 3854.94, 'text' => 'and in no one else.'],
            ['start' => 3855.48, 'end' => 3856.52, 'text' => "Let's stand shall we,"],
        ], [['sermon', 2112.56, 3858.0], ['song', 3862.0, 4040.0]]);
        $spans = [['start_time' => 2112.56, 'end_time' => 3858.0]];
        $line = collect(app(SermonSongIntroductionCheck::class)->question($log, $spans)['lines'])
            ->firstWhere('text', 'Our trust must be in him, and in no one else.')['n'];
        $this->introduction($log, $spans, [$line, false, $line], [$line, false, $line]);

        return [$log, $spans];
    }

    /** @return list<array{start: float, end: float, word: string}> */
    private function wordsHeardAtTheEarlyCue(): array
    {
        return [
            ['start' => 3834.05, 'end' => 3834.60, 'word' => ' has done.'],
            ['start' => 3835.70, 'end' => 3836.10, 'word' => ' Jesus'],
            ['start' => 3836.10, 'end' => 3836.45, 'word' => ' said,'],
            ['start' => 3836.60, 'end' => 3836.70, 'word' => ' I'],
            ['start' => 3836.70, 'end' => 3836.85, 'word' => ' am'],
            ['start' => 3836.85, 'end' => 3836.95, 'word' => ' the'],
            ['start' => 3837.30, 'end' => 3837.55, 'word' => ' way'],
            ['start' => 3837.60, 'end' => 3838.20, 'word' => ' and the truth.'],
        ];
    }

    /**
     * 962's shape: a sermon, a part after it of the given type, then the closing song; K16 ends
     * the sermon at its own last line, before that part starts.
     */
    private function sermonWithTrailingPart(string $type): MediaProcessingLog
    {
        $log = $this->service([
            ['start' => 1957.0, 'end' => 1960.0, 'text' => 'Please turn to Matthew 6.'],
            ['start' => 3750.0, 'end' => 3754.0, 'text' => 'This is the hope we have in Christ.'],
            ['start' => 3754.0, 'end' => 3757.1, 'text' => "Let's pray together."],
            ['start' => 3758.5, 'end' => 3762.0, 'text' => 'Our Father, who art in heaven,'],
            ['start' => 3795.0, 'end' => 3801.5, 'text' => 'for ever and ever. Amen.'],
            ['start' => 3803.0, 'end' => 3806.0, 'text' => 'Lord, teach us how to pray aright'],
        ], [['sermon', 1956.64, 3757.86], [$type, 3757.86, 3802.0], ['song', 3802.41, 4030.64]],
            timeline: [[1950, 3802, 0.01, 0.8], [3802, 4030, 0.8, 0.02]]);
        $this->bankNoWordOutputEdges($log);
        $spans = [['start_time' => 1956.64, 'end_time' => 3757.86], ['start_time' => 3757.86, 'end_time' => 3802.0]];
        $this->introduction($log, $spans, [3, false, 3], [3, false, 3]);
        $this->bank($log, 3757.1, [
            ['start' => 3755.2, 'end' => 3755.9, 'word' => ' pray'],
            ['start' => 3756.0, 'end' => 3757.05, 'word' => ' together.'],
            ['start' => 3758.5, 'end' => 3758.8, 'word' => ' Our'],
        ]);

        return $log->fresh();
    }

    /** @param list<array{start: float, end: float, word: string}> $words */
    private function bank(MediaProcessingLog $log, float $edge, array $words): void
    {
        $evidence = app(OutputEdgeWordTimings::class);
        foreach ([$evidence->timingWindow($evidence->cues($log), $edge, $log->duration), $evidence->window($evidence->cues($log), $edge, $log->duration, $log)] as $window) {
            $this->assertNotNull($window);
            app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($evidence->identity($log, $window)), [
                'identity' => $evidence->identity($log, $window), 'words' => $words, 'compute_seconds' => 1.0,
            ]);
        }
        $log->refresh();
    }

    /**
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  array{0: int, 1: bool, 2: int}  ...$answers  sermon_last_line, ties_to_sermon, video_last_line
     */
    private function introduction(MediaProcessingLog $log, array $spans, array ...$answers): void
    {
        OpenAI::fake(array_map(static fn (array $answer): CreateResponse => CreateResponse::fake(['choices' => [['message' => ['content' => json_encode([
            'sermon_last_line' => $answer[0], 'ties_to_sermon' => $answer[1], 'video_last_line' => $answer[2], 'reason' => 'test',
        ], JSON_THROW_ON_ERROR)]]]]), $answers));
        app(SermonSongIntroductionCheck::class)->prepare($log, $spans);
        $log->refresh();
    }

    /**
     * The sermon's end beside a song asks for the words around these ends, and no others, that are not decoded yet.
     *
     * @param  list<float>  $ends
     * @param  list<array{start_time: float, end_time: float}>  $spans
     */
    private function assertWordsAskedAround(array $ends, MediaProcessingLog $log, array $spans, string $message = ''): void
    {
        $asked = new EvidenceNeeds;
        $evidence = new OutputEdgeEvidence($log->fresh(), needs: $asked);
        try {
            app(SermonBesideSong::class)->read($evidence, $evidence->cues(), $spans);
        } catch (OutputEdgeTimingsMissing) {
            // Noted as it was asked for.
        }
        $expected = new EvidenceNeeds;
        $around = new OutputEdgeEvidence($log->fresh(), needs: $expected);
        foreach ($ends as $end) {
            $around->askAround($around->cues(), $end);
        }

        $this->assertSame([], $ends === [] ? [] : $asked->of(EvidenceStage::SermonEnd), 'the answer is banked');
        $this->assertEqualsCanonicalizing(array_keys($expected->windowsAt(EvidenceStage::Words)), array_keys($asked->windowsAt(EvidenceStage::Words)), $message);
    }
}
