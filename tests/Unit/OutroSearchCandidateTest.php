<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ChurchService\SongEndOutro;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\OutroSearchCandidate;
use Tests\TestCase;

final class OutroSearchCandidateTest extends TestCase
{
    #[Test]
    #[TestWith([-1.1])]
    #[TestWith([-0.9])]
    #[TestWith([0.9])]
    #[TestWith([1.1])]
    #[TestWith([1.595])]
    #[TestWith([3.1])]
    #[TestWith([5.0])]
    public function the_agreed_phrase_and_observed_voice_return_hold_the_mix_fixed_as_the_estimate_moves(float $lag): void
    {
        [$stems, $ownership] = $this->evidence();
        $planner = new OutroSearchCandidate;
        $reference = (new SongEndOutro)->ending($stems, 5.0, 4.8, $ownership);
        $actual = $planner->ending($stems, 5.0 + $lag, 4.8, $ownership);
        self::assertSame(5.0, $actual['speech']);
        self::assertSame(3.0, $actual['last_sung']);
        self::assertSame(10.5, $actual['time']);
        self::assertSame($reference, $actual);
    }

    #[Test]
    #[TestWith(['choir', 'conflicting_classifier'])]
    #[TestWith(['singing', 'conflicting_classifier'])]
    #[TestWith(['gap', 'missing_classifier'])]
    #[TestWith(['one_decode', 'unconfirmed_speech'])]
    #[TestWith(['lyric', 'unconfirmed_speech'])]
    #[TestWith(['continuous', 'unobserved_onset'])]
    #[TestWith(['no_lyrics', 'missing_ending_or_ownership'])]
    #[TestWith(['intervening', 'unconfirmed_speech'])]
    public function conflicts_preserve_the_complete_existing_mix(string $case, string $reason): void
    {
        [$stems, $ownership] = $this->evidence();
        $estimate = 8.1;
        if ($case === 'choir' || $case === 'singing') {
            $ownership['timeline'][1][$case] = 0.9;
        } elseif ($case === 'gap') {
            unset($ownership['timeline'][1]);
        } elseif ($case === 'one_decode') {
            array_pop($ownership['decodes']);
        } elseif ($case === 'lyric') {
            $ownership['lyrics'] = 'Please sit down';
        } elseif ($case === 'continuous') {
            $stems['voice_db'] = array_fill(0, 150, -43.0);
        } elseif ($case === 'no_lyrics') {
            $ownership['lyrics'] = '';
        } elseif ($case === 'intervening') {
            $estimate = 3.5;
            array_splice($stems['voice_db'], 46, 3, array_fill(0, 3, -43.0));
            $ownership['timeline'][0]['speech'] = 0.95;
        }
        $planner = new OutroSearchCandidate;
        $expected = (new SongEndOutro)->ending($stems, $estimate, 4.8, $ownership);
        self::assertSame($expected, $planner->ending($stems, $estimate, 4.8, $ownership));
        self::assertSame($reason, $planner->assessments[0]['reason']);
    }

    #[Test]
    #[TestWith(['1228/2814'])]
    #[TestWith(['1300/4642'])]
    #[TestWith(['1298/3811'])]
    #[TestWith(['1308/3919'])]
    #[TestWith(['971/1089'])]
    #[TestWith(['969/936'])]
    public function the_recorded_mix_survives_the_initial_search(string $key): void
    {
        $path = base_path('tests/Fixtures/ChurchService/song-end-heard-tails.json.gz');
        $rows = json_decode((string) gzdecode((string) file_get_contents($path)), true, flags: JSON_THROW_ON_ERROR);
        $row = array_find($rows, static fn (array $row): bool => $row['key'] === $key);
        self::assertNotNull($row);
        $actual = (new OutroSearchCandidate)->ending($row['stems'], $row['onset'], $row['stems']['cut'], $row['ownership']);
        $expected = (new SongEndOutro)->ending($row['stems'], $row['onset'], $row['stems']['cut'], $row['ownership']);
        self::assertSame($expected, $actual);
    }

    #[Test]
    #[TestWith([false, 6.595])]
    #[TestWith([true, 5.0])]
    public function the_shared_planner_can_follow_the_agreed_phrase_to_the_measured_return(bool $enabled, float $speech): void
    {
        config(['media-processing.evidence_song_edges' => $enabled]);
        [$stems, $ownership] = $this->evidence();
        $ending = app(SongEndOutro::class)->ending($stems, 6.595, 4.8, $ownership);
        self::assertSame($speech, $ending['speech']);
    }

    /** @return array{array<string, mixed>, array<string, mixed>} */
    private function evidence(): array
    {
        $words = [['word' => 'please', 'start' => 5.1, 'end' => 5.4], ['word' => 'sit', 'start' => 5.4, 'end' => 5.7]];
        $decodes = [['start' => 0.0, 'end' => 14.0, 'words' => $words], ['start' => 1.0, 'end' => 15.0, 'words' => $words]];
        $stems = [
            'start' => 0.0, 'frame_seconds' => 0.1,
            'voice_db' => [...array_fill(0, 30, -25.0), ...array_fill(0, 20, -85.0), ...array_fill(0, 100, -43.0)],
            'instruments_db' => [...array_fill(0, 110, -35.0), ...array_fill(0, 40, -80.0)],
            'instruments' => ['disk' => 'local', 'path' => 'tail.flac'],
        ];
        $ownership = [
            'lyrics' => 'We are here to praise you', 'next_line' => 'Please sit down', 'decodes' => $decodes, 'cues' => [],
            'timeline' => [
                ['start' => 0.0, 'end' => 5.0, 'music' => 0.8, 'singing' => 0.8, 'choir' => 0.7, 'speech' => 0.1],
                ['start' => 5.0, 'end' => 10.0, 'music' => 0.8, 'singing' => 0.1, 'choir' => 0.1, 'speech' => 0.8],
                ['start' => 10.0, 'end' => 15.0, 'music' => 0.3, 'singing' => 0.1, 'choir' => 0.1, 'speech' => 0.9],
            ],
        ];

        return [$stems, $ownership];
    }
}
