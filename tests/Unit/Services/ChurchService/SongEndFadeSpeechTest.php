<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SongEnds\SongEnd;
use App\Services\ChurchService\OutputEdges\SongEnds\SongEnding;
use App\Services\ChurchService\OutputEdges\SongEnds\TailSpeech;
use App\Services\ChurchService\OutputEdges\SongEnds\VoiceLeftAtEnd;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\ChurchService\SongEndOutro;
use App\Services\ChurchService\SongEndSpokenWords;
use App\Services\ChurchService\SongEndStems;
use App\Services\ChurchService\SongTailLastLyric;
use App\Services\Media\Audio\AudioTimeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** Saved C1 inputs heard on 14 November: real planner path, without database or media access. */
class SongEndFadeSpeechTest extends TestCase
{
    /** Section 2794, heard 25 December: the removal began partway through "Gents, are we having…", so half of it was left. */
    #[Test]
    #[TestWith(['spoken', 418.3])]
    #[TestWith(['loud', 418.3])]
    #[TestWith(['breath', 418.3])]
    #[TestWith(['sung', 420.0])]
    #[TestWith(['no_lyrics', 420.0])]
    #[TestWith(['long_before', 420.0])]
    #[TestWith(['last_lyric_later', 420.0])]
    #[TestWith(['missing_stems', 420.0])]
    public function talking_is_taken_out_from_where_it_began(string $case, float $from): void
    {
        $quietUntil = $case === 'long_before' ? 63 : 83;
        $stems = [
            'start' => 410.0, 'frame_seconds' => 0.1,
            'voice_db' => [...array_fill(0, 40, -25.0), ...array_fill(0, $quietUntil - 40, -85.0), ...array_fill(0, 140 - $quietUntil, in_array($case, ['loud', 'breath'], true) ? -22.0 : -48.0)],
            'instruments_db' => array_fill(0, 140, -45.0), 'instruments' => ['disk' => 'local', 'path' => 'tail.flac'],
        ];
        if ($case === 'breath') {
            array_splice($stems['voice_db'], 73, 7, array_fill(0, 7, -53.0));
        }
        $lyrics = $this->mock(SongTailLastLyric::class);
        $lyrics->shouldReceive('heardSinging')->andReturn($case === 'sung');
        $lyrics->shouldReceive('lastHeardSinging')->andReturn($case === 'sung' ? 420.0 : null);
        $lyrics->shouldReceive('agreedWords')->andReturn([]);
        $decision = ['time' => 422.3, 'reason' => EdgeReason::SongEndTailSpeechOnset->value, 'fade_out' => 2.3,
            'voice_removal' => ['from' => 420.0, 'instruments' => $stems['instruments'], 'instruments_start' => 410.0],
            ...($case === 'last_lyric_later' ? ['last_lyric' => ['end' => 419.0]] : [])];

        $result = app(VoiceLeftAtEnd::class)->fromWhereItBegan(new OutputEdgeEvidence(new MediaProcessingLog, sections: []), 300.0,
            $case === 'no_lyrics' ? null : 'We are here to praise you', $decision, $case === 'missing_stems' ? null : $stems);

        if ($from === 420.0) {
            $this->assertSame($decision, $result);

            return;
        }
        if ($case === 'spoken') {
            $this->assertEqualsWithDelta($from, $result['voice_removal']['from'], 0.001);
            $this->assertEqualsWithDelta(422.3 - $from, $result['fade_out'], 0.001, 'The fade starts with the talking.');
            $this->assertSame(422.3, $result['time']);

            return;
        }
        // Section 216555: a trace of loud talking would be heard at once, so the song stops before it and the speaker's breath.
        $this->assertArrayNotHasKey('voice_removal', $result);
        $this->assertEqualsWithDelta($case === 'breath' ? 417.3 : 418.0, $result['time'], 0.001);
        $this->assertSame(422.3, (float) SongEnding::cutBeforeTheMove($result)['time']);
    }

    /** Section 3265: the speaker starts before the timed line the cut already avoids. */
    #[Test]
    #[TestWith(['speech'])]
    #[TestWith(['quiet_speech'])]
    #[TestWith(['earlier_singing'])]
    #[TestWith(['one_window'])]
    #[TestWith(['sung'])]
    #[TestWith(['no_lyrics'])]
    #[TestWith(['no_pause'])]
    #[TestWith(['missing_stems'])]
    public function a_tail_cut_keeps_its_music_but_removes_corroborated_earlier_speech(string $case): void
    {
        $log = new MediaProcessingLog;
        $stems = [
            'start' => 410.0, 'frame_seconds' => 0.1,
            'voice_db' => [...array_fill(0, 110, -25.0), ...array_fill(0, 12, $case === 'no_pause' ? -33.0 : -80.0), ...array_fill(0, 80, -41.0)],
            'instruments_db' => [...array_fill(0, 110, -25.0), ...array_fill(0, 92, -48.0)],
            'instruments' => ['disk' => 'local', 'path' => 'tail.flac'],
        ];
        $words = [['start' => 422.4, 'end' => 422.6, 'word' => 'please']];
        $windows = [['start' => 415.0, 'end' => 430.0, 'words' => $words]];
        if ($case !== 'one_window') {
            $windows[] = ['start' => 416.0, 'end' => 431.0, 'words' => $words];
        }
        $this->mock(OutputEdgeWordTimings::class)->shouldReceive('bankedWindows')->andReturn($windows);
        $lyrics = $this->mock(SongTailLastLyric::class);
        $lyrics->shouldReceive('singsBetween')->andReturn($case === 'sung');
        $lyrics->shouldReceive('protect')->andReturnNull();
        $decision = ['time' => 424.0, 'reason' => EdgeReason::SongEndTailSpeechOnset->value, 'fade_out' => 1.5,
            'split_line' => ['time' => 424.0], 'replaced' => ['time' => 424.71]];
        if ($case === 'quiet_speech' || $case === 'earlier_singing') {
            $decision['speech_onset'] = $case === 'quiet_speech' ? 421.2 : 420.0;
        }
        $result = app(VoiceLeftAtEnd::class)->without(
            new OutputEdgeEvidence($log, sections: []), 426.3, 339.64, $case === 'no_lyrics' ? null : 'Throughout eternity', null, $decision, $case === 'missing_stems' ? null : $stems,
        );

        if (! in_array($case, ['speech', 'quiet_speech'], true)) {
            $this->assertSame($decision, $result);

            return;
        }
        $this->assertSame($case === 'quiet_speech' ? 421.2 : 421.9, $result['voice_removal']['from'] ?? null);
        $this->assertSame($decision, array_diff_key($result, ['voice_removal' => true]));
    }

    #[Test]
    #[TestWith(['1064/1674'])]
    #[TestWith(['1146/2187'])]
    #[TestWith(['1168/2303'])]
    #[TestWith(['1210/2587'])]
    #[TestWith(['1219/2698'])]
    #[TestWith(['1290/3628'])]
    #[TestWith(['1295/166091'])]
    #[TestWith(['1299/214775'])]
    public function the_song_ends_before_corroborated_talking_inside_its_fade(string $key): void
    {
        $row = $this->fixture($key);
        $ending = $this->ending($row);

        $this->assertNotNull($ending);
        $this->assertSame((float) $row['expected'], $ending['time']);
        $this->assertSame(SongEnding::cutBeforeTheMove($row['before'])['time'], SongEnding::cutBeforeTheMove($ending)['time']);
        $this->assertSame($row['fade'], $ending['fade_out']);
        $this->assertArrayNotHasKey('voice_removal', $ending);
    }

    /**
     * 1042's fade cut fell inside the leader's line "We're going to sing the new song…", so since
     * `18c94eca2` the line guard ends the song before it, not the fade-speech move. Ruled 12-01
     * (song-end-line-listening-20261201): 1480.16 or the earlier 1480.6, either.
     */
    #[Test]
    public function a_spoken_line_the_fade_cut_falls_inside_ends_the_song_first(): void
    {
        $row = $this->fixture('1042/1521');
        $ending = $this->ending($row);

        $this->assertNotNull($ending);
        $this->assertSame((float) $row['expected'], $ending['time']);
        $this->assertSame((float) $row['fade'], $ending['fade_out']);
        $this->assertArrayNotHasKey('voice_removal', $ending);
    }

    #[Test]
    #[TestWith(['1242/3009'])]
    #[TestWith(['1278/3483'])]
    #[TestWith(['1282/3535'])]
    public function unused_stems_do_not_reopen_a_cut_after_the_music_has_stopped(string $key): void
    {
        $row = $this->fixture($key);
        $ending = $this->ending($row);

        $this->assertSame((float) $row['expected'], $ending['time']);
        $this->assertSame((float) $row['fade'], $ending['fade_out']);
        $this->assertArrayNotHasKey('fade_speech', $ending);
    }

    #[Test]
    public function missing_stems_keep_the_existing_planner_decision(): void
    {
        $row = $this->fixture('1042/1521');
        $this->mock(SongEndStems::class)->shouldReceive('read')->andReturnNull();

        $this->assertSame($this->ending($row, 'songEndBeforeFadeSpeech'), $this->ending($row));
    }

    #[Test]
    #[TestWith(['one_window'])]
    #[TestWith(['duplicate_window'])]
    #[TestWith(['lyric'])]
    #[TestWith(['zero_length'])]
    #[TestWith(['stacked'])]
    #[TestWith(['smeared'])]
    #[TestWith(['window_edge'])]
    public function a_voice_return_requires_independent_short_non_lyric_words(string $missing): void
    {
        $words = [['start' => 100.2, 'end' => 100.4, 'word' => 'please'],
            ['start' => 100.5, 'end' => 100.8, 'word' => 'stand']];
        $decodes = [['start' => 90.0, 'end' => 110.0, 'words' => $words],
            ['start' => 92.0, 'end' => 112.0, 'words' => $words]];
        $reader = new SongEndSpokenWords;
        $this->assertTrue($reader->nearTalking($decodes, 100.0, null));
        $lyrics = null;
        if ($missing === 'one_window') {
            array_pop($decodes);
        } elseif ($missing === 'duplicate_window') {
            $decodes[1] = $decodes[0];
        } elseif ($missing === 'lyric') {
            $lyrics = 'please stand';
        } else {
            foreach ($decodes as &$decode) {
                if ($missing === 'window_edge') {
                    $decode['end'] = 101.0;
                } elseif ($missing === 'stacked') {
                    $decode['words'] = array_fill(0, 3, $words[0]);
                } else {
                    $decode['words'] = [array_replace($words[0], ['end' => $missing === 'zero_length' ? 100.2 : 102.0])];
                }
            }
            unset($decode);
        }

        $this->assertFalse($reader->nearTalking($decodes, 100.0, $lyrics));
    }

    #[Test]
    #[TestWith(['standing'])]
    #[TestWith(['lyric'])]
    #[TestWith(['no_pause'])]
    #[TestWith(['no_cue'])]
    #[TestWith(['different_words'])]
    #[TestWith(['late_removal'])]
    public function spoken_directions_before_the_fade_need_a_cue_words_and_voice_return(string $case): void
    {
        $stems = ['start' => 98.0, 'frame_seconds' => 0.1,
            'voice_db' => [...array_fill(0, 20, $case === 'no_pause' ? -30.0 : -80.0), ...array_fill(0, 50, -40.0)]];
        $words = [['start' => 100.2, 'end' => 100.4, 'word' => $case === 'different_words' ? 'still' : 'remain'],
            ['start' => 100.5, 'end' => 100.8, 'word' => 'standing.']];
        $decodes = [['start' => 95.0, 'end' => 106.0, 'words' => $words]];
        $cues = $case === 'no_cue' ? [] : [['start' => 99.8, 'end' => 104.0, 'text' => "Let's remain standing as we sing."]];
        $decision = ['time' => 104.0, 'fade_out' => 1.5, 'last_sound' => 104.0];
        if ($case === 'late_removal') {
            $decision['voice_removal'] = ['from' => 101.0];
        }
        $lyrics = $case === 'lyric' ? 'We remain standing together' : 'One heart, one voice';
        $ending = (new SongEndOutro)->beforeFadeSpeech($stems, $decision, $decodes, $lyrics, $cues);
        if (! in_array($case, ['standing', 'late_removal'], true)) {
            $this->assertNull($ending);

            return;
        }
        $this->assertNotNull($ending);
        $this->assertSame(99.7, $ending['time']);
        $this->assertArrayNotHasKey('voice_removal', $ending);
        $this->assertSame(104.0, SongEnding::cutBeforeTheMove($ending)['time']);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function a_prayer_invitation_keeps_existing_separation_or_fades_the_instruments(bool $alreadySeparated): void
    {
        $stems = ['start' => 98.0, 'frame_seconds' => 0.1,
            'voice_db' => [...array_fill(0, 20, -80.0), ...array_fill(0, 50, -40.0)],
            'instruments' => ['disk' => 'local', 'path' => 'tail.flac']];
        $words = [['start' => 99.2, 'end' => 99.4, 'word' => "Let's"],
            ['start' => 99.5, 'end' => 99.8, 'word' => 'pray.']];
        $decodes = [['start' => 95.0, 'end' => 106.0, 'words' => $words]];
        $cues = [['start' => 96.0, 'end' => 106.0, 'text' => 'Heavenly Father, thank you.']];
        $decision = ['time' => 102.0, 'fade_out' => 0.1];
        if ($alreadySeparated) {
            $decision['voice_removal'] = ['from' => 98.5, 'instruments' => $stems['instruments'], 'instruments_start' => 98.0];
        }
        $ending = (new SongEndOutro)->beforeFadeSpeech($stems, $decision, $decodes, 'Lord of all', $cues);
        $this->assertNotNull($ending);
        $this->assertSame($alreadySeparated ? 98.5 : 99.7, $ending['voice_removal']['from']);
        $this->assertSame($alreadySeparated ? 99.7 : 100.5, $ending['time']);
        $this->assertSame($alreadySeparated ? 0.1 : 0.8, $ending['fade_out']);
    }

    #[Test]
    #[TestWith(['return'])]
    #[TestWith(['continuous_voice'])]
    #[TestWith(['music_returns'])]
    #[TestWith(['short_gap'])]
    #[TestWith(['no_speech'])]
    public function a_long_word_pause_can_hide_an_isolated_voice_over_dying_music(string $case): void
    {
        $stems = ['start' => 98.0, 'frame_seconds' => 0.1,
            'voice_db' => [...array_fill(0, 20, $case === 'continuous_voice' ? -30.0 : -80.0),
                ...array_fill(0, 12, -44.0), ...array_fill(0, 48, -80.0)],
            'instruments_db' => [...array_fill(0, 20, -35.0), ...array_fill(0, 60, $case === 'music_returns' ? -20.0 : -46.0)],
            'instruments' => ['disk' => 'local', 'path' => 'tail.flac']];
        $decision = ['reason' => 'song_end_fade', 'time' => 105.0, 'fade_out' => 4.0,
            'chosen_pause' => ['start' => $case === 'short_gap' ? 104.0 : 100.0, 'end' => 105.1],
            'speech_cue' => $case === 'no_speech' ? null : ['start' => 106.0, 'end' => 109.0, 'text' => 'Before we go any further']];
        $ending = (new SongEndOutro)->beforeFadeSpeech($stems, $decision, [], 'Hallelujah');
        if ($case !== 'return') {
            $this->assertNull($ending);

            return;
        }
        $this->assertNotNull($ending);
        $this->assertSame(99.7, $ending['time']);
        $this->assertSame(0.8, $ending['fade_out']);
        $this->assertArrayNotHasKey('voice_removal', $ending);
        $this->assertSame(105.0, SongEnding::cutBeforeTheMove($ending)['time']);
    }

    #[Test]
    public function the_cut_cannot_precede_the_last_sung_sound(): void
    {
        $stems = ['start' => 90.0, 'frame_seconds' => 0.1,
            'voice_db' => [...array_fill(0, 90, -25.0), ...array_fill(0, 10, -90.0), ...array_fill(0, 50, -30.0)]];
        $words = [['start' => 100.2, 'end' => 100.4, 'word' => 'please']];
        $decodes = [['start' => 90.0, 'end' => 110.0, 'words' => $words], ['start' => 92.0, 'end' => 112.0, 'words' => $words]];
        $decision = ['time' => 101.0, 'fade_out' => 3.0, 'last_sound' => 100.1];
        $ending = (new SongEndOutro)->beforeFadeSpeech($stems, $decision, $decodes, null);

        $this->assertSame(100.1, $ending['time']);
        $this->assertNull((new SongEndOutro)->beforeFadeSpeech($stems, $decision, [], null));
        $this->assertSame(0.1, $ending['fade_out']);
        $this->assertNull((new SongEndOutro)->beforeFadeSpeech($stems, [...$decision, 'last_sound' => 101.0], $decodes, null));
    }

    /** @return array<string, mixed> */
    private function fixture(string $key): array
    {
        $path = dirname(__DIR__, 3).'/Fixtures/ChurchService/song-end-fade-speech.json.gz';
        $fixture = json_decode(gzdecode(file_get_contents($path)), true, flags: JSON_THROW_ON_ERROR);
        config($fixture['config']);

        return array_find($fixture['rows'], static fn (array $row): bool => $row['key'] === $key);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function ending(array $row, string $method = 'songEnd'): ?array
    {
        DB::shouldReceive('connection')->never();
        $log = new MediaProcessingLog;
        $log->setRawAttributes($row['attributes']);
        $sections = array_map(static fn (array $attributes): ServiceSection => (new ServiceSection)->setRawAttributes($attributes), $row['sections']);
        usort($sections, static fn (ServiceSection $a, ServiceSection $b): int => $a->start_time <=> $b->start_time);
        foreach ($row['files'] as $disk => $files) {
            $reader = Mockery::mock();
            foreach ($files as $path => $content) {
                $reader->shouldReceive('get')->with($path)->andReturn($content);
            }
            Storage::shouldReceive('disk')->with($disk)->andReturn($reader);
        }
        $args = $this->timingFloats($row['args']);
        $args[3] = $args[3] === null ? null : new SoundLevels($args[3]['samples'], $args[3]['threshold']);
        $args[4] = AudioTimeline::fromArray($args[4]);

        $evidence = new OutputEdgeEvidence($log, sections: $sections);

        return $method === 'songEnd' ? app(SongEnd::class)->place($evidence, ...$args) : app(TailSpeech::class)->before($evidence, ...$args);
    }

    /** Restore whole-second timing floats, which JSON otherwise reads as integers. */
    private function timingFloats(mixed $value): mixed
    {
        return is_array($value) ? array_map($this->timingFloats(...), $value) : (is_int($value) ? (float) $value : $value);
    }
}
