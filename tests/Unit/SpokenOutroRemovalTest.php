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
        $timings->shouldReceive('bankedWindows')->andReturn(in_array($case, ['one_window', 'unremoved_single'], true) ? [$decodes[0]] : $decodes);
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
