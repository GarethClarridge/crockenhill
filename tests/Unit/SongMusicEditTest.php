<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\SongMusicEdit;
use App\Services\ChurchService\SongOwnership;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\SustainedNotesTrack;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SongMusicEditTest extends TestCase
{
    private const array TRACE = ['status' => 'observed', 'start_status' => 'observed', 'end_status' => 'observed',
        'first' => 12.0, 'last' => 99.5, 'attack' => 11.9, 'decay' => 100.0, 'safe_from' => 11.8, 'safe_until' => 100.1];

    #[Test]
    #[TestWith([100.5])]
    #[TestWith([106.4])]
    #[TestWith([106.6])]
    #[TestWith([120.0])]
    public function a_measured_decay_ends_the_song_regardless_of_the_remaining_room_noise(float $end): void
    {
        $plan = $this->plan($end);
        $edit = (new SongMusicEdit)->place($plan, self::TRACE);
        self::assertSame([['start_time' => 11.8, 'end_time' => 100.1]], $edit['segments']);
        self::assertEqualsWithDelta(0.1, $edit['audio_fade_out'], 0.00001);
        self::assertSame(100.1, $edit['cue_edge_widening'][1]['time']);
    }

    #[Test]
    public function a_later_pitch_is_not_authority_to_extend_an_existing_ending(): void
    {
        $plan = $this->plan(3143.53);
        $trace = [...self::TRACE, 'attack' => 3002.8, 'safe_from' => 3002.7, 'first' => 3003.0,
            'last' => 3144.1, 'decay' => 3144.5, 'safe_until' => 3144.6];
        $edit = (new SongMusicEdit)->place($plan, $trace);
        self::assertSame(3143.53, $edit['segments'][0]['end_time'], '3339');
        self::assertSame($plan['audio_fade_out'], $edit['audio_fade_out']);
    }

    #[Test]
    public function an_operator_answer_or_complex_mix_cannot_be_replaced_by_a_music_trace(): void
    {
        $rule = new SongMusicEdit;
        $plan = $this->plan(110.0);
        foreach ([
            [...$plan, 'cue_edge_widening' => [['reason' => EdgeReason::OperatorSetEdge->value]]],
            [...$plan, 'cue_edge_widening' => [['reason' => EdgeReason::SongEndUnresolved->value]]],
            [...$plan, 'audio_voice_removal' => ['from' => 104.0]],
            [...$plan, 'audio_segments' => $plan['segments']],
        ] as $protected) {
            self::assertSame($protected, $rule->place($protected, self::TRACE));
        }
    }

    #[Test]
    public function an_uncertain_start_does_not_prevent_an_independently_observed_end(): void
    {
        $rule = new SongMusicEdit;
        $plan = $this->plan(102.0);
        $trace = [...self::TRACE, 'status' => 'possible_speech', 'start_status' => 'possible_speech', 'attack' => null, 'safe_from' => null];
        $edit = $rule->place($plan, $trace);
        self::assertSame([['start_time' => 10.0, 'end_time' => 100.1]], $edit['segments']);
        self::assertSame($edit['segments'], $rule->place($plan, [...$trace, 'status' => 'conflicting_music', 'start_status' => 'conflicting_music'])['segments']);
        $shortGap = $this->plan(100.7);
        self::assertSame($shortGap, $rule->place($shortGap, $trace));
        foreach (['dropout', 'ambiguous_songs', 'incomplete_coverage'] as $reason) {
            self::assertSame($plan, $rule->place($plan, [...$trace, 'status' => $reason]));
        }
    }

    #[Test]
    #[TestWith([1976.59, 1989.3, 1989.2, 2199.6])]
    #[TestWith([992.5, 991.5, 991.4, 1158.465])]
    public function a_confirmed_attack_can_restore_or_remove_audio(float $placed, float $attack, float $expected, float $end): void
    {
        $plan = $this->plan($end);
        $plan['segments'][0]['start_time'] = $placed;
        $trace = [...self::TRACE, 'attack' => $attack, 'safe_from' => $expected, 'first' => $attack + 0.5,
            'last' => $end - 0.3, 'decay' => $end - 0.1, 'safe_until' => $end];
        self::assertSame($expected, (new SongMusicEdit)->place($plan, $trace)['segments'][0]['start_time']);
    }

    /**
     * The music opens at 11.8 s. Speech that belongs to the item before ends at the dependent opening, whose entry follows
     * the one the first rule left, and may have been passed since (1243).
     */
    #[Test]
    #[TestWith([14.0, 14.0, 4.0, 14.0], 'back into the speech')]
    #[TestWith([14.0, 13.0, 3.0, 14.0], 'back into the speech, from a later start')]
    #[TestWith([14.0, 11.0, 1.0, 11.8], 'back, but not into the speech')]
    #[TestWith([10.0, 10.0, 4.0, 11.8], 'later')]
    #[TestWith([14.0, 14.0, 0.0, 11.8], 'an opening reviewed and left alone')]
    public function a_song_never_opens_back_in_the_speech_a_dependent_opening_left_out(float $placed, float $dependent, float $moved, float $expected): void
    {
        $plan = $this->plan(110.0);
        $plan['segments'][0]['start_time'] = $placed;
        $plan['cue_edge_widening'] = [
            EdgeDecision::placed(0, 'start', 9.0, $placed, EdgeReason::WordPause)->toArray(),
            EdgeDecision::placed(0, 'start', $dependent - $moved, $dependent, EdgeReason::SongStartDependent)->toArray(),
        ];

        $edit = (new SongMusicEdit)->place($plan, self::TRACE);

        self::assertSame([['start_time' => $expected, 'end_time' => 100.1]], $edit['segments'], 'The end is corrected either way.');
        self::assertSame($expected, $edit['cue_edge_widening'][0]['time']);
        self::assertSame($plan['cue_edge_widening'][1], $edit['cue_edge_widening'][1]);
    }

    #[Test]
    public function an_existing_lyric_or_note_is_not_cut_or_faded_early(): void
    {
        $rule = new SongMusicEdit;
        foreach ([['last_note' => ['stops' => 100.5]], ['last_lyric' => ['end' => 100.05]]] as $evidence) {
            $plan = $this->plan(110.0);
            $plan['cue_edge_widening'] = [['span_index' => 0, 'edge' => 'end', 'original_time' => 110.0, ...$evidence]];
            $edit = $rule->place($plan, self::TRACE);
            self::assertSame(110.0, $edit['segments'][0]['end_time']);
            self::assertSame(0.3, $edit['audio_fade_out']);
        }
    }

    #[Test]
    public function a_quiet_lead_with_a_low_click_is_not_a_reason_to_move_an_approved_opening(): void
    {
        $levels = new SoundLevels([['time' => 10.5, 'rms' => -66.54], ['time' => 10.6, 'rms' => -53.06], ['time' => 10.7, 'rms' => -66.54]], -55.36);
        $edit = (new SongMusicEdit)->place($this->plan(102.0), self::TRACE, $levels);
        self::assertSame(10.0, $edit['segments'][0]['start_time'], '3379');
        self::assertSame(100.1, $edit['segments'][0]['end_time']);
    }

    /** The music opens at 10 s, before the 14 s cut. A neighbour or an operator's own edge can stop the cut going back to it. */
    #[Test]
    #[TestWith([9.0, false, 9.8])]
    #[TestWith([12.0, false, 14.0])]
    #[TestWith([9.0, true, 14.0])]
    public function a_song_opens_on_its_music_unless_a_neighbour_or_an_operator_has_that_time(float $talkEnds, bool $answered, float $expected): void
    {
        $section = static fn (int $id, ServiceSectionType $type, float $start, float $end, array $metadata = []): ServiceSection => (new ServiceSection)
            ->forceFill(['id' => $id, 'section_type' => $type, 'start_time' => $start, 'end_time' => $end, 'metadata' => $metadata]);
        $song = $section(10, ServiceSectionType::Song, 14.0, 30.5, $answered ? [OutputEdgeAnswers::METADATA_KEY => ['end' => ['time' => 30.5]]] : []);
        $evidence = new OutputEdgeEvidence(new MediaProcessingLog, sections: [$section(9, ServiceSectionType::ShortTalk, 0.0, $talkEnds), $song]);
        $frames = range(0, 399);
        $sounding = static fn (int $frame): bool => $frame >= 100 && $frame < 300;
        $evidence->once('notes', static fn (): SustainedNotesTrack => new SustainedNotesTrack(0.1, 40.0, array_map(static fn (int $frame): float => $sounding($frame) ? ($frame % 2 === 0 ? 15.0 : 40.0) : 0.0, $frames)));
        $evidence->once('levels', static fn (): SoundLevels => new SoundLevels(array_map(static fn (int $frame): array => ['time' => $frame / 10, 'rms' => $sounding($frame) ? -30.0 : -65.0], $frames), -45.0));
        $evidence->once('timeline', static fn (): AudioTimeline => AudioTimeline::fromArray(['model' => 'test', 'model_revision' => '1', 'window_seconds' => 5.0, 'audio_seconds' => 40.0,
            'windows' => array_map(static fn (int $start): array => ['start' => $start, 'end' => $start + 5, 'music' => 0.9, 'speech' => 0.0], range(0, 35, 5))]));
        // Talking up to 2 s and from 38 s, and a line of this song between.
        $evidence->once(SongOwnership::class, static fn (): array => [[10 => 'Morning sunlight fills the valleys'], [[[0.0, 2.0], [38.0, 40.0]], [[16.0, 20.0, 10]], []]]);
        $plan = ['segments' => [['start_time' => 14.0, 'end_time' => 30.5]], 'audio_fade_out' => 0.3, 'cue_edge_widening' => []];

        $edited = (new SongMusicEdit)->apply($evidence, $song, $plan);

        self::assertEqualsWithDelta($expected, $edited['segments'][0]['start_time'], 0.001);
        self::assertSame($expected === 14.0, $edited === $plan, 'A refused edit leaves the whole plan alone.');
    }

    /** @return array<string, mixed> */
    private function plan(float $end): array
    {
        return ['segments' => [['start_time' => 10.0, 'end_time' => $end]], 'audio_fade_out' => 0.3, 'cue_edge_widening' => []];
    }
}
