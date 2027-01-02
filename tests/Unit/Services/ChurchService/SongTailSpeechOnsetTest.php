<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\SongTailSpeechOnset;
use App\Services\Media\Audio\AudioTimeline;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\AudioTimelineFixture;

/**
 * RA3 fix (b), measured 11-07 on 41 listening rulings and 74 sung tails (video plan §4.1d): where
 * speech starts inside a song section's tail, the transcript line opens 8–34 s early over music,
 * so the song ends 1.5 s before the first words that overlapping decodes agree on, in a window the
 * classifier hears as speech without music. Each shape below is taken from a ruled tail.
 */
class SongTailSpeechOnsetTest extends TestCase
{
    private const END = 1000.0;

    #[Test]
    public function the_tail_is_decoded_in_seven_overlapping_windows_and_one_wide_one(): void
    {
        $windows = (new SongTailSpeechOnset)->windows(self::END, 5000.0);

        $this->assertSame([978.0, 990.0], [$windows['slide-22']['start'], $windows['slide-22']['end']]);
        $this->assertSame([996.0, 1008.0], [$windows['slide-4']['start'], $windows['slide-4']['end']]);
        $this->assertCount(7, array_filter(array_keys($windows), static fn (string $name): bool => str_starts_with($name, 'slide-')));
        $this->assertSame([978.0, 1006.0], [$windows['before']['start'], $windows['before']['end']]);
        // Whisper splits audio over 30 s in two and drops or snaps words at the join.
        $this->assertTrue(array_all($windows, static fn (array $window): bool => $window['end'] - $window['start'] <= 28.0
            && $window['window_rule'] === SongTailSpeechOnset::RULE));
    }

    /**
     * 1244 §3038 (heard 11-26): moving the cut off "And he is especially worthy of our praise" put it
     * inside the spoken line before, which also is no lyric. The rule holds for where it moves to.
     */
    #[Test]
    #[TestWith(['Jesus is worthy of our praise', 414.94, 'Jesus is worthy of our praise'])]
    #[TestWith(['Jesus reigns for evermore', 417.92, 'And he is especially worthy of our praise'])]
    public function a_cut_moved_off_a_spoken_line_does_not_split_the_line_before_it(string $earlier, float $expected, string $line): void
    {
        $words = [
            'a' => [['start' => 415.24, 'end' => 415.6, 'word' => ' Jesus']],
            'b' => [['start' => 415.43, 'end' => 415.92, 'word' => ' Jesus'], ['start' => 418.37, 'end' => 418.95, 'word' => ' and']],
            'c' => [['start' => 418.22, 'end' => 419.0, 'word' => ' and']],
        ];
        $windows = ['a' => ['start' => 407.0, 'end' => 419.0], 'b' => ['start' => 410.0, 'end' => 422.0], 'c' => ['start' => 413.0, 'end' => 425.0]];
        $cues = [
            ['start' => 412.22, 'end' => 418.22, 'text' => $earlier],
            ['start' => 418.22, 'end' => 422.22, 'text' => 'And he is especially worthy of our praise'],
        ];

        $split = (new SongTailSpeechOnset)->beforeSplitLineFrom($words, $windows, 418.84, $cues, "All hail King Jesus\nJesus reigns for evermore", 373.0);

        $this->assertNotNull($split);
        $this->assertEqualsWithDelta($expected, $split['time'], 0.001);
        $this->assertSame($line, $split['line']);
        $this->assertSame(418.84, $split['from']);
    }

    /** 1299 §214775: "Praise God" is heard before the cut only as two words with no length. */
    #[Test]
    #[TestWith([0.0, 417.92])]
    #[TestWith([0.4, 414.94])]
    public function a_further_move_needs_a_decode_that_timed_the_word(float $length, float $expected): void
    {
        $words = [
            'a' => [['start' => 415.24, 'end' => 415.24 + $length, 'word' => ' Jesus']],
            'b' => [['start' => 415.43, 'end' => 415.43, 'word' => ' Jesus'], ['start' => 418.37, 'end' => 418.95, 'word' => ' and']],
            'c' => [['start' => 418.22, 'end' => 419.0, 'word' => ' and']],
        ];
        $windows = ['a' => ['start' => 407.0, 'end' => 419.0], 'b' => ['start' => 410.0, 'end' => 422.0], 'c' => ['start' => 413.0, 'end' => 425.0]];
        $cues = [
            ['start' => 412.22, 'end' => 418.22, 'text' => 'Jesus is worthy of our praise'],
            ['start' => 418.22, 'end' => 422.22, 'text' => 'And he is especially worthy of our praise'],
        ];

        $split = (new SongTailSpeechOnset)->beforeSplitLineFrom($words, $windows, 418.84, $cues, 'All hail King Jesus', 373.0);

        $this->assertEqualsWithDelta($expected, $split['time'] ?? null, 0.001);
    }

    #[Test]
    public function windows_stay_inside_the_recording(): void
    {
        $windows = (new SongTailSpeechOnset)->windows(10.0, 14.0);

        $this->assertTrue(array_all($windows, static fn (array $window): bool => $window['start'] >= 0.0 && $window['end'] <= 14.0 && $window['end'] > $window['start']));
    }

    /** 1274 §3430: "…to God in prayer again. But let me mention a few things" at −4.2, found only by agreement. */
    #[Test]
    public function a_song_ends_before_the_speech_its_overlapping_decodes_agree_on(): void
    {
        $timeline = $this->timeline([[970, 990, 0.75, 0.01], [990, 1010, 0.01, 0.8]]);
        $speech = $this->spoken(995.8, ['to', 'God', 'in', 'prayer', 'again.', 'But', 'let', 'me', 'mention']);
        $words = $this->decodes([...$this->sung(982.0, 6), ...$speech]);

        $cut = (new SongTailSpeechOnset)->cutFrom($words, self::END, 988.0, $timeline);

        $this->assertEqualsWithDelta(995.8 - 1.5, $cut, 0.001);
    }

    /** 1092 §2819: "O Church of Christ, rejoice" sits in a window reading speech 0.54 and music 0.55. */
    #[Test]
    public function a_sung_line_the_classifier_hears_as_speech_and_music_does_not_end_the_song(): void
    {
        $timeline = $this->timeline([[970, 995, 0.47, 0.05], [995, 1000, 0.55, 0.54], [1000, 1010, 0.22, 0.62]]);
        $words = $this->decodes($this->spoken(995.2, ['O', 'Church', 'of', 'Christ', 'rejoice']));

        $this->assertNull((new SongTailSpeechOnset)->cutFrom($words, self::END, 999.3, $timeline));
    }

    /** Each window pins a lead-in word to its own start; those copies never agree. */
    #[Test]
    public function words_pinned_to_a_windows_start_are_not_speech(): void
    {
        $timeline = $this->timeline([[970, 1010, 0.01, 0.8]]);
        $words = $this->decodes([]);
        foreach (array_keys($words) as $name) {
            $start = (new SongTailSpeechOnset)->windows(self::END, 5000.0)[$name]['start'];
            $words[$name] = [['start' => $start, 'end' => $start + 0.2, 'word' => ' Thank'], ['start' => $start + 0.2, 'end' => $start + 0.4, 'word' => ' you'],
                ['start' => $start + 0.4, 'end' => $start + 0.6, 'word' => ' Lord.']];
        }

        $this->assertNull((new SongTailSpeechOnset)->cutFrom($words, self::END, 999.0, $timeline));
    }

    /** 945 §669: no decode agrees, but the wide decode hears "Let's pray together" over the outro. */
    #[Test]
    public function without_agreement_the_wide_decode_places_the_speech(): void
    {
        $timeline = $this->timeline([[970, 995, 0.69, 0.02], [995, 1000, 0.47, 0.65], [1000, 1010, 0.02, 0.06]]);
        $words = $this->decodes([]);
        $words['before'] = $this->spoken(996.5, ["Let's", 'pray', 'together.']);

        $cut = (new SongTailSpeechOnset)->cutFrom($words, self::END, 1002.2, $timeline);

        $this->assertEqualsWithDelta(996.0, $cut, 0.001);
    }

    /** 1297 §3795: a spoken "Amen" 1.4 s before the doxology belongs to the speech. */
    #[Test]
    public function the_wide_decode_takes_in_the_words_just_before_the_speech_the_classifier_hears(): void
    {
        $timeline = $this->timeline([[970, 985, 0.7, 0.02], [985, 990, 0.53, 0.69], [990, 1010, 0.01, 0.88]]);
        $words = $this->decodes([]);
        $words['before'] = [['start' => 987.0, 'end' => 987.3, 'word' => ' Amen.'],
            ...$this->spoken(988.7, ['Praise', 'and', 'glory', 'and', 'wisdom'])];

        $cut = (new SongTailSpeechOnset)->cutFrom($words, self::END, 1000.3, $timeline);

        $this->assertEqualsWithDelta(986.5, $cut, 0.001);
    }

    /** 1119 §1986: the tail is all speech, so the earlier planned cut stands. */
    #[Test]
    public function a_cut_is_never_moved_later_through_speech_alone(): void
    {
        $timeline = $this->timeline([[970, 985, 0.6, 0.03], [985, 1010, 0.01, 0.87]]);
        $words = $this->decodes($this->spoken(991.8, ["There's", 'a', 'picture', 'and', 'the', 'picture']));

        $this->assertNull((new SongTailSpeechOnset)->cutFrom($words, self::END, 987.4, $timeline));
    }

    /** 1032 §1435: the planned cut fell 4 s before the speech, inside the singing. */
    #[Test]
    public function a_cut_moves_later_to_keep_singing_before_the_speech(): void
    {
        $timeline = $this->timeline([[970, 995, 0.7, 0.02], [995, 1010, 0.01, 0.77]]);
        $words = $this->decodes([...$this->sung(985.0, 5), ...$this->spoken(1000.0, ['Now', 'are', 'there', 'any', 'little', 'ones'])]);

        $cut = (new SongTailSpeechOnset)->cutFrom($words, self::END, 994.0, $timeline);

        $this->assertEqualsWithDelta(998.5, $cut, 0.001);
    }

    #[Test]
    public function speech_starting_after_the_songs_end_is_not_this_rules(): void
    {
        $timeline = $this->timeline([[970, 1000, 0.7, 0.02], [1000, 1010, 0.01, 0.8]]);
        $words = $this->decodes($this->spoken(1001.0, ["Let's", 'pray', 'together']));

        $this->assertNull((new SongTailSpeechOnset)->cutFrom($words, self::END, 1000.0, $timeline));
    }

    #[Test]
    public function a_tail_search_can_still_find_speech_inside_a_short_song(): void
    {
        $timeline = $this->timeline([[970, 990, 0.01, 0.8], [990, 995, 0.8, 0.01], [995, 1010, 0.01, 0.8]]);
        $words = $this->decodes([...$this->spoken(982.0, ['Let', 'us', 'sing']), ...$this->spoken(996.0, ['Now', 'let', 'us', 'pray'])]);

        $this->assertEqualsWithDelta(994.5, (new SongTailSpeechOnset)->cutFrom($words, self::END, 1000.0, $timeline, start: 990.0), 0.001);
    }

    #[Test]
    public function a_tail_speech_margin_cannot_reach_before_the_songs_start(): void
    {
        $timeline = $this->timeline([[970, 1010, 0.01, 0.8]]);
        $words = $this->decodes($this->spoken(990.5, ['Now', 'let', 'us', 'pray']));

        $this->assertNull((new SongTailSpeechOnset)->cutFrom($words, self::END, 1000.0, $timeline, start: 990.0));
    }

    /** #1546: decodes that disagree, and any pause before the speech, leave the whole song in and the speech out. */
    #[Test]
    public function a_song_keeps_its_last_line_as_the_decodes_drift_and_the_pause_varies(): void
    {
        $prayer = ['to', 'God', 'in', 'prayer', 'again.', 'But', 'let', 'me', 'mention'];
        $timeline = $this->timeline([[970, 990, 0.75, 0.01], [990, 1010, 0.01, 0.8]]);
        foreach ([0.1, 0.2, 0.3, 0.39, 0.41, 0.6, 1.0] as $drift) {
            $index = 0;
            $words = array_map(static function (array $decode) use ($drift, &$index): array {
                $by = $index++ % 2 === 0 ? 0.0 : $drift;

                return array_map(static fn (array $word): array => [...$word, 'start' => $word['start'] + $by, 'end' => $word['end'] + $by], $decode);
            }, $this->decodes([...$this->sung(982.0, 6), ...$this->spoken(995.8, $prayer)]));
            $cut = (new SongTailSpeechOnset)->cutFrom($words, self::END, 988.0, $timeline) ?? 988.0;
            $this->assertTrue($cut >= 987.6 && $cut <= 995.8, "every other decode {$drift} s late: {$cut}");
        }

        $timeline = $this->timeline([[970, 995, 0.75, 0.01], [995, 1010, 0.01, 0.8]]);
        foreach ([0.5, 1.0, 1.4, 1.6, 2.0, 3.0] as $pause) {
            $words = $this->decodes([...$this->sung(988.0, 6), ...$this->spoken(993.6 + $pause, ['Now', 'let', 'us', 'pray', 'together'])]);
            $cut = (new SongTailSpeechOnset)->cutFrom($words, self::END, 994.0, $timeline) ?? 994.0;
            $this->assertTrue($cut >= 993.6 && $cut <= 993.6 + $pause + 0.001, "{$pause} s before the speech: {$cut}");
        }

        // The same words at the same times, sung: they are the song's, and the end does not move before them.
        $sung = $this->decodes([...$this->sung(982.0, 6), ...$this->spoken(995.8, $prayer)]);
        $this->assertNull((new SongTailSpeechOnset)->cutFrom($sung, self::END, 999.0, $this->timeline([[970, 1010, 0.75, 0.3, 0.4]])));
    }

    /**
     * Every window's decode of the words it covers, as a decoder that hears them cleanly would give.
     *
     * @param  list<array{start: float, end: float, word: string}>  $heard
     * @return array<string, list<array{start: float, end: float, word: string}>>
     */
    private function decodes(array $heard): array
    {
        $decodes = [];
        foreach ((new SongTailSpeechOnset)->windows(self::END, 5000.0) as $name => $window) {
            $decodes[$name] = array_values(array_filter($heard, static fn (array $word): bool => $word['start'] >= $window['start'] && $word['end'] <= $window['end']));
        }

        return $decodes;
    }

    /**
     * 1275 §3447 (heard 12-04): "Do you please sit down" is said over the closing bars, 5 s before
     * the next item's speech. Four banked decodes agree on "please sit down" within 0.1 s, in a
     * window the classifier hears as speech mixed with music and no singing, so the spoken words open
     * there, not at the next item.
     */
    #[Test]
    public function spoken_words_over_the_outro_open_where_the_decodes_agree(): void
    {
        $onset = (new SongTailSpeechOnset)->spokenOverOutro($this->outroDecodes(), 1630.0, 1651.76,
            $this->timeline([[1600, 1645, 0.8, 0.01], [1645, 1650, 0.57, 0.46], [1650, 1660, 0.01, 0.8]]), self::LYRICS);

        $this->assertNotNull($onset);
        $this->assertEqualsWithDelta(1646.41, $onset, 0.001);
    }

    /** 1299 §4750 and 1269 §3364 (heard 12-04): words that start under the fade are not heard. */
    #[Test]
    public function spoken_words_that_start_after_the_audible_end_are_left_to_the_fade(): void
    {
        $onset = (new SongTailSpeechOnset)->spokenOverOutro($this->outroDecodes(), 1630.0, 1646.2,
            $this->timeline([[1600, 1645, 0.8, 0.01], [1645, 1650, 0.57, 0.46], [1650, 1660, 0.01, 0.8]]), self::LYRICS);

        $this->assertNull($onset);
    }

    /** The song's own line, decoded alike in each window, is sung, not said. */
    #[Test]
    public function the_songs_own_words_are_not_spoken_words(): void
    {
        $onset = (new SongTailSpeechOnset)->spokenOverOutro($this->outroDecodes(), 1630.0, 1651.76,
            $this->timeline([[1600, 1645, 0.8, 0.01], [1645, 1650, 0.57, 0.46], [1650, 1660, 0.01, 0.8]]), "All I once held dear\nPlease sit down and rest");

        $this->assertNull($onset);
    }

    /** Words with singing after them are inside the song: a spoken bridge or an introduction to a verse. */
    #[Test]
    #[TestWith([[1645, 1650, 0.57, 0.46, 0.0], [1650, 1655, 0.6, 0.1, 0.4]])]
    #[TestWith([[1645, 1650, 0.57, 0.46, 0.3], [1650, 1655, 0.01, 0.8, 0.0]])]
    public function words_with_singing_at_or_after_them_are_left_in_the_song(array $at, array $after): void
    {
        $onset = (new SongTailSpeechOnset)->spokenOverOutro($this->outroDecodes(), 1630.0, 1651.76,
            $this->timeline([[1600, 1645, 0.8, 0.01], $at, $after]), self::LYRICS);

        $this->assertNull($onset);
    }

    /** Words heard where the classifier hears little speech, or by a single decode, or with no lyrics to tell sung from said. */
    #[Test]
    public function spoken_words_need_speech_heard_two_decodes_and_the_songs_lyrics(): void
    {
        $onset = new SongTailSpeechOnset;
        $timeline = [[1600, 1645, 0.8, 0.01], [1645, 1650, 0.57, 0.46], [1650, 1660, 0.01, 0.8]];

        $this->assertNull($onset->spokenOverOutro($this->outroDecodes(), 1630.0, 1651.76,
            $this->timeline([[1600, 1650, 0.8, 0.2], [1650, 1660, 0.01, 0.8]]), self::LYRICS));
        $this->assertNull($onset->spokenOverOutro(array_slice($this->outroDecodes(), 0, 1), 1630.0, 1651.76, $this->timeline($timeline), self::LYRICS));
        $this->assertNull($onset->spokenOverOutro($this->outroDecodes(), 1630.0, 1651.76, $this->timeline($timeline), null));
    }

    /** Words before the song's own start belong to whatever came before it. */
    #[Test]
    public function spoken_words_before_the_from_time_are_not_the_tails(): void
    {
        $onset = (new SongTailSpeechOnset)->spokenOverOutro($this->outroDecodes(), 1647.0, 1651.76,
            $this->timeline([[1600, 1645, 0.8, 0.01], [1645, 1650, 0.57, 0.46], [1650, 1660, 0.01, 0.8]]), self::LYRICS);

        $this->assertNull($onset);
    }

    /**
     * 1033 §1440 and 1102 §1859 (heard 12-04, "B clips the song"): the words open as the singing
     * stops, so the margin before them would cut into the last sung line. The cut stops at the end of
     * the classifier's last window that hears singing or choir.
     */
    #[Test]
    #[TestWith([[[300, 345, 0.73, 0.02, 0.21], [345, 350, 0.48, 0.41], [350, 360, 0.01, 0.83]], 345.0])]
    #[TestWith([[[300, 340, 0.73, 0.02, 0.0], [340, 345, 0.7, 0.02, 0.0], [345, 350, 0.48, 0.41], [350, 360, 0.01, 0.83]], 344.0])]
    public function a_cut_before_spoken_words_does_not_reach_back_into_singing(array $spans, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, (new SongTailSpeechOnset)->outroCut(345.5, $this->timeline($spans)), 0.001);
    }

    private const LYRICS = "All I once held dear, built my life upon\nAll this world reveres and wars to own";

    /**
     * 1275 §3447's banked decodes over "Do you please sit down", as stored.
     *
     * @return list<array{start: float, end: float, words: list<array{start: float, end: float, word: string}>}>
     */
    private function outroDecodes(): array
    {
        $word = static fn (float $start, float $end, string $text): array => ['start' => $start, 'end' => $end, 'word' => " {$text}"];

        return [
            ['start' => 1636.36, 'end' => 1648.36, 'words' => [$word(1646.33, 1646.51, 'you'), $word(1646.51, 1646.8, 'please'), $word(1646.8, 1646.95, 'sit'), $word(1646.95, 1647.3, 'down.')]],
            ['start' => 1642.41, 'end' => 1654.41, 'words' => [$word(1642.57, 1646.4, 'Do'), $word(1646.4, 1646.77, 'please'), $word(1646.77, 1646.95, 'sit'), $word(1646.95, 1647.3, 'down.')]],
            ['start' => 1644.41, 'end' => 1656.41, 'words' => [$word(1644.56, 1646.41, 'Do'), $word(1646.41, 1646.78, 'please'), $word(1646.78, 1646.96, 'sit'), $word(1646.96, 1647.3, 'down.')]],
            ['start' => 1645.36, 'end' => 1657.36, 'words' => [$word(1645.51, 1645.53, 'Do'), $word(1645.53, 1645.79, 'you'), $word(1645.79, 1646.31, 'please'), $word(1646.31, 1646.57, 'sit'), $word(1646.57, 1646.9, 'down.')]],
        ];
    }

    /**
     * Spoken words: short, close together.
     *
     * @param  list<string>  $text
     * @return list<array{start: float, end: float, word: string}>
     */
    private function spoken(float $from, array $text): array
    {
        return array_map(static fn (int $index, string $word): array => ['start' => round($from + $index * 0.35, 3), 'end' => round($from + $index * 0.35 + 0.25, 3), 'word' => " {$word}"],
            array_keys($text), $text);
    }

    /**
     * Sung words: held, with breaths between.
     *
     * @return list<array{start: float, end: float, word: string}>
     */
    private function sung(float $from, int $count): array
    {
        return array_map(static fn (int $index): array => ['start' => $from + $index * 1.0, 'end' => $from + $index * 1.0 + 0.6, 'word' => ' Lord'], range(0, $count - 1));
    }

    /** @param list<array{0: float|int, 1: float|int, 2: float, 3: float, 4?: float}> $spans */
    private function timeline(array $spans): AudioTimeline
    {
        return AudioTimeline::fromJson(AudioTimelineFixture::json($spans, 5000.0));
    }
}
