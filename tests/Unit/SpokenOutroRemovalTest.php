<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SongEnds\VoiceLeftAtEnd;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\ChurchService\SongEndOutro;
use App\Services\ChurchService\SongTailLastLyric;
use App\Support\ServiceArtifactDisk;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\RecordedOutroRemoval;
use Tests\TestCase;

final class SpokenOutroRemovalTest extends TestCase
{
    #[Test]
    #[TestWith([0.9])]
    #[TestWith([1.1])]
    #[TestWith([1.595])]
    #[TestWith([3.0])]
    #[TestWith([3.1])]
    #[TestWith([5.0])]
    public function agreed_speech_is_removed_from_its_observed_return_across_both_old_limits(float $lag): void
    {
        [$decision, $result] = $this->replay('speech', $lag);
        self::assertSame(5.0, $result['voice_removal']['from']);
        self::assertSame($decision['time'], $result['time']);
        self::assertSame(7.0, $result['fade_out']);
        self::assertSame($decision['voice_removal']['instruments'], $result['voice_removal']['instruments']);
    }

    #[Test]
    #[TestWith(['no_stems', 'missing_stems'])]
    #[TestWith(['truncated', 'incomplete_stems'])]
    #[TestWith(['no_lyrics', 'missing_lyrics'])]
    #[TestWith(['continuous', 'unobserved_onset'])]
    #[TestWith(['choir', 'conflicting_classifier'])]
    #[TestWith(['singing', 'conflicting_classifier'])]
    #[TestWith(['late_speech', 'conflicting_classifier'])]
    #[TestWith(['incomplete', 'missing_classifier'])]
    #[TestWith(['lyric', 'aligned_lyric'])]
    #[TestWith(['protected', 'protected_start'])]
    #[TestWith(['removal_after', 'removal_after_cut'])]
    #[TestWith(['unremoved_faint', 'no_louder_than_a_breath'])]
    #[TestWith(['unremoved_after_without_words', 'no_louder_than_a_breath'])]
    #[TestWith(['unremoved_after_with_lyric', 'aligned_lyric'])]
    #[TestWith(['unremoved_silent', 'no_voice_before'])]
    #[TestWith(['unremoved_lyric', 'aligned_lyric'])]
    public function uncertain_or_sung_returns_are_left_for_review(string $case, string $reason): void
    {
        [$decision, $result, $assessment] = $this->replay($case, 3.1);
        self::assertSame($decision, $result);
        self::assertSame($reason, $assessment);
    }

    #[Test]
    public function a_loud_voice_still_gets_the_mix_and_breath_check(): void
    {
        [, $result] = $this->replay('breath', 3.1);
        self::assertArrayNotHasKey('voice_removal', $result);
        self::assertSame(4.0, $result['time']);
        self::assertSame(0.1, $result['fade_out']);
    }

    /** §216555: removal was scheduled exactly at the cut but the voice was already active. */
    #[Test]
    public function a_hold_preserves_the_existing_breath_correction_even_at_the_cut(): void
    {
        [, $result, $reason] = $this->replay('boundary_breath', 1.595);
        self::assertArrayNotHasKey('voice_removal', $result);
        self::assertSame(4.0, $result['time']);
        self::assertSame('conflicting_classifier', $reason);
    }

    #[Test]
    public function a_classifier_disagreement_cannot_undo_an_existing_removal(): void
    {
        [, $result, $reason] = $this->replay('choir', 1.595);
        self::assertSame(5.0, $result['voice_removal']['from']);
        self::assertSame('conflicting_classifier', $reason);
    }

    /**
     * Words written down over music are stretched over seconds, so the voice times the talking and the words do not have
     * to agree on it. Nor does anyone have to be speaking at the cut itself (28 December: 2751, 1310, 3251).
     */
    #[Test]
    #[TestWith(['no_removal'])]
    #[TestWith(['unremoved_after'])]
    #[TestWith(['unremoved_after_with_breath'])]
    #[TestWith(['unremoved_single'])]
    #[TestWith(['one_window'])]
    public function talking_before_the_cut_is_removed_from_where_the_voice_came_back(string $case): void
    {
        [, $result] = $this->replay($case, 1.595);
        self::assertSame(5.0, $result['voice_removal']['from']);
        self::assertSame(12.0, $result['time']);
        self::assertSame('tail.flac', $result['voice_removal']['instruments']['path']);
    }

    /** Where the talking is too loud to take out cleanly, the song ends before it. */
    #[Test]
    public function talking_too_loud_to_take_out_ends_the_song_before_it(): void
    {
        [$decision, $result] = $this->replay('unremoved_loud', 3.1);
        self::assertArrayNotHasKey('voice_removal', $result);
        self::assertLessThan($decision['time'], $result['time']);
        self::assertGreaterThan(3.0, $result['time'], 'The singing before the pause is kept.');
    }

    /** §2277, §3050: a decode stretches the last sung word across the rest and into "Let's pray". */
    #[Test]
    public function a_sung_word_stretched_into_the_talking_does_not_make_the_talking_singing(): void
    {
        $words = [['here', 1.0, 1.5], ['to', 1.5, 2.0], ['praise', 2.0, 5.6]];

        self::assertSame(5.0, $this->talkingFoundFrom([[0.0, 3.0, -20.0], [5.0, 12.0, -40.0]], ['singing', 'talking', 'talking'], [$words, $words]));
    }

    /** §336041: a whole notice was spoken over the outro, with pauses in it. */
    #[Test]
    public function talking_with_pauses_in_it_is_removed_from_its_first_words(): void
    {
        self::assertSame(5.0, $this->talkingFoundFrom([[0.0, 3.0, -20.0], [5.0, 6.5, -44.0], [7.5, 9.0, -48.0], [9.8, 11.8, -44.0]], ['singing', 'talking', 'talking']));
    }

    /**
     * §3153, §4616: the window the singing stops in reads as singing, though someone is already talking in it. A stretch
     * nearer in level to the talking after it than to the singing before it is talking.
     */
    #[Test]
    #[TestWith([-38.0, 8.6])]
    #[TestWith([-24.0, 10.0])]
    public function a_window_shared_by_singing_and_talking_is_settled_by_level(float $level, float $from): void
    {
        self::assertSame($from, $this->talkingFoundFrom([[0.0, 8.0, -20.0], [8.6, 9.6, $level], [10.0, 12.0, -40.0]], ['singing', 'singing', 'talking']));
    }

    /** §4750, §73036: the last window runs past the cut, so its talking may all come after a line that is still held. */
    #[Test]
    public function a_line_held_into_the_talkings_window_is_not_cut_at_a_dip_between_its_words(): void
    {
        $words = [['here', 2.0, 2.5], ['to', 2.5, 3.0], ['praise', 3.0, 3.6], ['his', 10.4, 10.8], ['name', 10.8, 11.4]];

        self::assertNull($this->talkingFoundFrom([[1.0, 9.0, -20.0], [9.0, 9.1, -50.0], [9.1, 13.0, -22.0]], ['singing', 'singing', 'talking'], [$words, $words]));
    }

    /** §2819: a held "rejoice" flickers, and two decodes stretch the talking after it back over its second half. */
    #[Test]
    public function a_sung_word_that_flickers_is_not_split_where_the_voice_returns(): void
    {
        $words = [['here', 4.0, 4.4], ['to', 4.4, 4.7], ['praise', 4.7, 5.3], ['please', 5.3, 6.5], ['sit', 6.5, 7.0]];

        self::assertNull($this->talkingFoundFrom([[1.0, 4.9, -30.0], [5.1, 12.0, -39.0]], ['singing', 'talking', 'talking'], [$words, $words]));
    }

    /** §3282: a long last note scores a little as speech and more as neither, which does not make its words talking. */
    #[Test]
    public function a_held_last_line_that_scores_a_little_speech_is_not_split(): void
    {
        $words = [['here', 2.0, 2.5], ['to', 2.5, 3.0], ['praise', 3.0, 3.6], ['his', 5.4, 5.8], ['name', 5.8, 6.4]];

        self::assertNull($this->talkingFoundFrom([[1.0, 4.9, -20.0], [4.9, 5.0, -50.0], [5.0, 9.0, -22.0]], ['singing', 'held', 'talking'], [$words, $words]));
    }

    /** §164710, §176126: faint voice left on the separated track through a wordless outro is not the start of the talking after it. */
    #[Test]
    public function an_outro_with_no_speech_in_it_is_not_joined_to_the_talking_after_it(): void
    {
        self::assertSame(10.4, $this->talkingFoundFrom([[0.0, 4.0, -20.0], [5.5, 9.0, -43.0], [10.4, 12.0, -40.0]], ['singing', 'nobody', 'talking']));
    }

    /** §3050, §336041: a quiet speaker is no louder than a breath, but two decodes agree on the words. */
    #[Test]
    #[TestWith([2, 5.0])]
    #[TestWith([1, null])]
    public function a_quiet_voice_is_talking_where_its_words_are_agreed(int $decodes, ?float $from): void
    {
        self::assertSame($from, $this->talkingFoundFrom([[0.0, 3.0, -20.0], [5.0, 11.5, -49.0]], ['singing', 'talking', 'talking'],
            array_fill(0, $decodes, [['We', 5.3, 5.5], ['may', 5.5, 5.7], ['stand', 5.7, 6.0]])));
    }

    /** §336041: once the talking is out, the eight silent seconds it was spoken over are not part of the song. */
    #[Test]
    public function the_song_ends_where_its_music_died_away_under_the_talking(): void
    {
        $ending = $this->ending([[0.0, 3.0, -20.0], [5.0, 12.0, -44.0]], ['singing', 'talking', 'talking'], music: 7.0);

        self::assertSame([7.3, 2.3, 5.0], [$ending['time'], $ending['fade_out'], $ending['voice_removal']['from']]);
    }

    /** §3962: one stretch of talking begins in the window the singing stops in. */
    #[Test]
    public function talking_that_begins_in_the_singings_window_is_removed_whole(): void
    {
        self::assertSame(9.0, $this->talkingFoundFrom([[0.0, 8.0, -20.0], [9.0, 12.0, -42.0]], ['singing', 'singing', 'talking']));
    }

    /** §1340, §939, §335851: the leader speaks while the last note is still held, so the voice never stops between them. */
    #[Test]
    #[TestWith([2, 5.3])]
    #[TestWith([1, null])]
    public function talking_with_no_rest_before_it_begins_where_the_voice_dips_before_its_agreed_words(int $decodes, ?float $from): void
    {
        $words = [['here', 2.0, 2.5], ['to', 2.5, 3.0], ['praise', 3.0, 4.6], ['Please', 5.7, 6.0], ['take', 6.0, 6.4], ['a', 6.4, 6.5], ['seat', 6.5, 7.0]];

        self::assertSame($from, $this->talkingFoundFrom([[1.0, 5.3, -20.0], [5.3, 5.4, -55.0], [5.4, 12.0, -40.0]], ['singing', 'talking', 'talking'], array_fill(0, $decodes, $words)));
    }

    /**
     * Where the talking in a song cut at 12 seconds is found to begin, whether the voice is taken out or the song ends before it.
     *
     * @param  list<array{float, float, float}>  $voice
     * @param  list<string>  $windows
     * @param  list<list<array{string, float, float}>>  $decodes
     */
    private function talkingFoundFrom(array $voice, array $windows, array $decodes = []): ?float
    {
        $ending = $this->ending($voice, $windows, $decodes);

        return $ending['voice_removal']['from'] ?? $ending['fade_speech']['talking'] ?? null;
    }

    /**
     * The end of a song cut at 12 seconds.
     *
     * @param  list<array{float, float, float}>  $voice  Stretches of voice: start, end and level
     * @param  list<string>  $windows  What the classifier heard in each five seconds
     * @param  list<list<array{string, float, float}>>  $decodes
     * @param  float  $music  When the instruments stop
     * @return array<string, mixed>
     */
    private function ending(array $voice, array $windows, array $decodes = [], float $music = 15.0, ?float $fade = null): array
    {
        $log = new MediaProcessingLog;
        $log->audio_timeline_path = 'temp/outro.json';
        Storage::fake(ServiceArtifactDisk::for($log->audio_timeline_path))->put($log->audio_timeline_path, json_encode([
            'model' => 'synthetic', 'model_revision' => '1', 'window_seconds' => 5, 'audio_seconds' => 15,
            'windows' => array_map(static fn (int $index, string $heard): array => ['start' => $index * 5, 'end' => $index * 5 + 5, 'music' => 0.8,
                'speech' => ['talking' => 0.7, 'singing' => 0.2, 'nobody' => 0.02, 'held' => 0.11][$heard], 'singing' => $heard === 'singing' ? 0.6 : 0.01, 'choir' => 0.01], array_keys($windows), $windows),
        ], JSON_THROW_ON_ERROR));
        $level = array_fill(0, 150, -85.0);
        foreach ($voice as [$start, $end, $db]) {
            array_splice($level, (int) round($start * 10), (int) round(($end - $start) * 10), array_fill(0, (int) round(($end - $start) * 10), $db));
        }
        $timings = $this->mock(OutputEdgeWordTimings::class);
        $timings->shouldReceive('cues')->andReturn([['start' => 5.0, 'end' => 12.0, 'text' => 'A notice.']]);
        $timings->shouldReceive('bankedWindows')->andReturn(array_map(static fn (int $index, array $words): array => ['start' => (float) $index, 'end' => 14.0 + $index,
            'words' => array_map(static fn (array $word): array => ['word' => $word[0], 'start' => $word[1], 'end' => $word[2]], $words)], array_keys($decodes), $decodes));

        return app(VoiceLeftAtEnd::class)->fromWhereItBegan(new OutputEdgeEvidence($log, sections: []), 0.0, 'We are here to praise you',
            ['time' => 12.0, 'fade_out' => $fade, 'reason' => 'song_end_silence'], ['start' => 0.0, 'frame_seconds' => 0.1, 'voice_db' => $level,
                'instruments_db' => array_map(static fn (int $index): float => $index < $music * 10 ? -35.0 : -80.0, range(0, 149)),
                'instruments' => ['disk' => 'local', 'path' => 'tail.flac']]);
    }

    /** §2763: the song was already fading when the talking began, and still fades where it now ends. */
    #[Test]
    public function a_song_that_was_fading_before_the_talking_still_fades_where_it_ends(): void
    {
        $ending = $this->ending([[0.0, 9.0, -20.0], [10.0, 12.0, -20.0]], ['singing', 'singing', 'talking'], fade: 4.0);

        self::assertSame([9.7, 1.7], [$ending['time'], $ending['fade_out']]);
    }

    /** The return 3.7 seconds before removal at §2814 is part of the accepted singing. */
    #[Test]
    public function the_accepted_ending_of_2814_keeps_its_entire_mix(): void
    {
        $path = base_path('tests/Fixtures/ChurchService/song-end-heard-tails.json.gz');
        $rows = json_decode((string) gzdecode((string) file_get_contents($path)), true, flags: JSON_THROW_ON_ERROR);
        $row = array_find($rows, static fn (array $row): bool => $row['key'] === '1228/2814');
        self::assertNotNull($row);
        $ownership = $row['ownership'];
        $log = new MediaProcessingLog;
        $log->audio_timeline_path = 'temp/2814.json';
        // The fixture only stores the tail. AudioTimeline requires a contiguous prefix from zero.
        $windows = [];
        for ($start = 0; $start < $ownership['timeline'][0]['start']; $start += 5) {
            $windows[] = ['start' => $start, 'end' => $start + 5, 'music' => 0.0, 'speech' => 0.0];
        }
        $windows = [...$windows, ...$ownership['timeline']];
        Storage::fake(ServiceArtifactDisk::for($log->audio_timeline_path))->put($log->audio_timeline_path, json_encode([
            'model' => 'capture', 'model_revision' => '1', 'window_seconds' => 5,
            'audio_seconds' => $windows[array_key_last($windows)]['end'], 'windows' => $windows,
        ], JSON_THROW_ON_ERROR));
        $timings = $this->mock(OutputEdgeWordTimings::class);
        $timings->shouldReceive('bankedWindows')->andReturn($ownership['decodes']);
        $timings->shouldReceive('cues')->andReturn($ownership['cues']);
        $candidate = app(RecordedOutroRemoval::class);
        $decision = [...$row['today'], 'speech_cue' => ['text' => $ownership['next_line']]];
        $result = $candidate->fromWhereItBegan(new OutputEdgeEvidence($log, sections: []), 0.0,
            $ownership['lyrics'], $decision, $row['stems']);

        self::assertSame($decision, $result);
        self::assertSame(1828.43, $candidate->assessments[0]['onset']);
        self::assertContains($candidate->assessments[0]['reason'], ['aligned_lyric', 'conflicting_classifier', 'no_speech']);
    }

    #[Test]
    #[TestWith([false, 8.1])]
    #[TestWith([true, 5.0])]
    public function the_shared_planner_can_remove_the_entire_confirmed_return(bool $enabled, float $from): void
    {
        $rule = $enabled ? app(VoiceLeftAtEnd::class) : new VoiceLeftAtEnd(new SongEndOutro, app(SongTailLastLyric::class));
        [, $result] = $this->replay('speech', 3.1, $rule);
        self::assertSame($from, $result['voice_removal']['from']);
        self::assertSame(12.0, $result['time']);
    }

    /**
     * §3222. The music pass moves a silence cut back over a direction with smeared word times. The voice drops out for a
     * tenth of a second inside it, which is no pause, so the whole direction goes; the words need not be decoded.
     */
    #[Test]
    #[TestWith(['corroborated'])]
    #[TestWith(['no_decode'])]
    #[TestWith(['no_stems'])]
    #[TestWith(['singing'])]
    #[TestWith(['no_speech'])]
    #[TestWith(['no_return'])]
    public function a_direction_over_the_last_note_uses_the_separation_at_the_replaced_cut(string $case): void
    {
        $log = new MediaProcessingLog;
        $log->audio_timeline_path = 'temp/3222.json';
        $windows = [];
        for ($start = 0; $start < 1375; $start += 5) {
            $windows[] = ['start' => $start, 'end' => $start + 5, 'music' => 0.4895,
                'speech' => $case === 'no_speech' ? 0.04 : 0.4679, 'singing' => 0.0017, 'choir' => $case === 'singing' ? 0.8 : 0.0025];
        }
        Storage::fake(ServiceArtifactDisk::for($log->audio_timeline_path))->put($log->audio_timeline_path, json_encode([
            'model' => 'test', 'model_revision' => '1', 'window_seconds' => 5, 'audio_seconds' => 1375, 'windows' => $windows,
        ], JSON_THROW_ON_ERROR));
        $timings = $this->mock(OutputEdgeWordTimings::class);
        $timings->shouldReceive('cues')->andReturn([
            ['start' => 1368.96, 'end' => 1373.02, 'text' => 'Please sit down.'],
            ['start' => 1373.02, 'end' => 1373.60, 'text' => 'Thank you.'],
        ]);
        $words = [
            ['word' => ' Please', 'start' => 1365.14, 'end' => 1369.49],
            ['word' => ' sit', 'start' => 1369.49, 'end' => 1371.73],
            ['word' => ' down', 'start' => 1371.73, 'end' => 1374.74],
        ];
        $timings->shouldReceive('bankedWindows')->andReturn($case === 'no_decode' ? [] : [
            ['start' => 1365.0, 'end' => 1377.0, 'words' => $words],
        ]);
        $stems = [
            'start' => 1342.0, 'frame_seconds' => 0.1,
            'voice_db' => $case === 'no_return' ? array_fill(0, 317, -40.0) : [...array_fill(0, 300, -80.0),
                -57.9, -65.8, -57.0, -43.8, -48.4, -58.1, -56.0, -57.0, -45.5, -49.3, -51.5, -62.9, -60.2, -58.4, -40.9, -43.1, -49.4],
            'instruments_db' => array_fill(0, 317, -40.0), 'instruments' => ['disk' => 'local', 'path' => 'tail.flac'],
        ];
        $decision = ['edge' => 'end', 'original_time' => 1375.0, 'time' => 1373.6, 'fade_out' => 0.3, 'reason' => 'song_end_no_music_left',
            'song_music_edge' => ['placed_time' => 1381.59, 'placed_reason' => 'song_end_silence', 'placed_fade_out' => null, 'music_time' => 1373.6]];
        $result = app(VoiceLeftAtEnd::class)->fromWhereItBegan(new OutputEdgeEvidence($log, sections: []), 1181.0,
            'We are here to praise you', $decision, $case === 'no_stems' ? null : $stems);
        if (! in_array($case, ['corroborated', 'no_decode'], true)) {
            self::assertSame($decision, $result);

            return;
        }

        self::assertArrayHasKey('voice_removal', $result);
        self::assertSame(1372.0, $result['voice_removal']['from']);
        self::assertSame(1373.6, $result['time']);
        self::assertSame('tail.flac', $result['voice_removal']['instruments']['path']);
    }

    /** @return array{array<string, mixed>, array<string, mixed>, string} */
    private function replay(string $case, float $lag, ?VoiceLeftAtEnd $candidate = null): array
    {
        $log = new MediaProcessingLog;
        $log->audio_timeline_path = 'temp/outro.json';
        $windows = [];
        foreach ([0, 5, 10] as $start) {
            $windows[] = ['start' => $start, 'end' => $start + 5, 'music' => 0.85, 'speech' => $case === 'late_speech' && $start === 5 ? 0.01 : 0.75,
                'singing' => $case === 'singing' ? 0.9 : 0.1, 'choir' => in_array($case, ['choir', 'boundary_breath'], true) ? 0.9 : 0.02];
        }
        if ($case === 'incomplete') {
            array_pop($windows);
        }
        Storage::fake(ServiceArtifactDisk::for($log->audio_timeline_path))->put($log->audio_timeline_path, json_encode([
            'model' => 'synthetic', 'model_revision' => '1', 'window_seconds' => 5, 'audio_seconds' => 15, 'windows' => $windows,
        ], JSON_THROW_ON_ERROR));
        $words = [['word' => 'please', 'start' => 5.1, 'end' => 5.4], ['word' => 'sit', 'start' => 5.4, 'end' => 5.7]];
        if (in_array($case, ['lyric', 'unremoved_lyric', 'unremoved_after_with_lyric'], true)) {
            $words = [['word' => 'here', 'start' => 5.0, 'end' => 5.1], ['word' => 'to', 'start' => 5.1, 'end' => 5.3], ['word' => 'praise', 'start' => 5.3, 'end' => 5.5]];
        }
        $decodes = [['start' => 0.0, 'end' => 14.0, 'words' => $words], ['start' => 1.0, 'end' => 15.0, 'words' => $words]];
        $timings = $this->mock(OutputEdgeWordTimings::class);
        $timings->shouldReceive('bankedWindows')->andReturn(in_array($case, ['one_window', 'unremoved_single', 'unremoved_faint'], true) ? [$decodes[0]] : $decodes);
        $timings->shouldReceive('cues')->andReturn(match ($case) {
            'unremoved_after_with_breath' => [['start' => 5.1, 'end' => 6.9, 'text' => 'You may be seated.']],
            'unremoved_after_with_lyric' => [['start' => 5.1, 'end' => 6.9, 'text' => 'Here to praise you.']],
            default => [],
        });
        $stems = [
            'start' => 0.0, 'frame_seconds' => 0.1,
            'voice_db' => [...array_fill(0, 30, -25.0), ...array_fill(0, 20, -85.0), ...array_fill(0, 100, -44.0)],
            'instruments_db' => array_fill(0, 150, -45.0), 'instruments' => ['disk' => 'local', 'path' => 'tail.flac'],
        ];
        $decision = ['time' => 12.0, 'fade_out' => 7.0 - $lag, 'speech_cue' => ['text' => 'Please sit down'],
            'voice_removal' => ['from' => 5.0 + $lag, 'instruments' => $stems['instruments'], 'instruments_start' => 0.0]];
        if ($case === 'continuous') {
            $stems['voice_db'] = array_fill(0, 150, -30.0);
        } elseif ($case === 'truncated') {
            $stems['voice_db'] = array_slice($stems['voice_db'], 0, 100);
        } elseif ($case === 'protected') {
            $decision['last_lyric'] = ['end' => 5.1];
        } elseif (in_array($case, ['breath', 'boundary_breath', 'unremoved_loud'], true)) {
            array_splice($stems['voice_db'], 40, 7, array_fill(0, 7, -53.0));
            array_splice($stems['voice_db'], 50, 100, array_fill(0, 100, -22.0));
        }
        if ($case === 'boundary_breath') {
            $decision['time'] = $decision['voice_removal']['from'];
        } elseif ($case === 'removal_after') {
            $decision['voice_removal']['from'] = $decision['time'] + 0.1;
        } elseif ($case === 'no_removal' || str_starts_with($case, 'unremoved_')) {
            unset($decision['voice_removal']);
            if (str_starts_with($case, 'unremoved_after')) {
                array_splice($stems['voice_db'], 70, 50, array_fill(0, 50, -85.0));
                if ($case !== 'unremoved_after') {
                    array_splice($stems['voice_db'], 95, 3, array_fill(0, 3, -54.0));
                }
            } elseif ($case === 'unremoved_faint') {
                array_splice($stems['voice_db'], 50, 100, array_fill(0, 100, -48.0));
            } elseif ($case === 'unremoved_silent') {
                $stems['voice_db'] = array_fill(0, 150, -85.0);
            }
        }
        $candidate ??= app(RecordedOutroRemoval::class);
        $result = $candidate->fromWhereItBegan(new OutputEdgeEvidence($log, sections: []), 0.0,
            $case === 'no_lyrics' ? null : 'We are here to praise you', $decision, $case === 'no_stems' ? null : $stems);

        return [$decision, $result, $candidate->assessments[0]['reason'] ?? ''];
    }
}
