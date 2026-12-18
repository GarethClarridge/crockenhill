<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\Structure\SectionCheckFocus;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Step 3 of the review question redesign (docs/plans/SERVICE-REVIEW-2026-12-12.md): a section
 * check plays the part of the recording that answers it.
 */
class SectionCheckFocusTest extends TestCase
{
    #[Test]
    public function a_talk_plays_the_twenty_seconds_before_it_and_its_opening_words(): void
    {
        $cues = [
            ['start' => 560.0, 'end' => 566.0, 'text' => 'Thanks to Andy for leading the singing.'],
            ['start' => 584.0, 'end' => 590.0, 'text' => 'I am going to hand over to Laurie.'],
            ['start' => 600.0, 'end' => 610.0, 'text' => 'Good morning everyone.'],
            ['start' => 700.0, 'end' => 710.0, 'text' => 'Much later in the talk.'],
        ];

        $focus = SectionCheckFocus::focus($this->talk(), ['speaker_review'], [], $cues, 1800.0);

        $this->assertCount(1, $focus['previews']);
        $preview = $focus['previews'][0];
        $this->assertSame('opening', $preview['key']);
        $this->assertSame([580.0, 645.0], [$preview['start'], $preview['end']]);
        $this->assertSame([['at' => 600.0, 'label' => 'Talk starts']], $preview['marks']);
        $this->assertSame(
            [['I am going to hand over to Laurie.', false], ['Good morning everyone.', false]],
            array_map(static fn (array $cue): array => [$cue['text'], $cue['disputed']], $preview['cues']),
            'The introduction 16 s before is heard; nothing is marked as disputed; the rest of the talk is not played.',
        );
        $this->assertSame(['start' => 600.0, 'end' => 900.0], $focus['whole']);
    }

    #[Test]
    public function a_short_talk_near_the_start_of_the_recording_plays_within_both(): void
    {
        $preview = SectionCheckFocus::focus(['type' => 'short_talk', 'start' => 8.0, 'end' => 30.0], ['talk_type_review'], [], [], 1800.0)['previews'][0];

        $this->assertSame([0.0, 30.0], [$preview['start'], $preview['end']]);
    }

    #[Test]
    public function a_held_song_previews_only_the_edges_its_review_reasons_doubt(): void
    {
        $song = ['type' => 'song', 'start' => 1000.0, 'end' => 1240.0];

        $end = SectionCheckFocus::focus($song, ['song_publication_review'], [
            ['kind' => 'song_boundary_trailing_content', 'detail' => 'Talking comes back at 1239.19s.'],
            ['kind' => 'song_cut_while_singing', 'detail' => 'The singing carries on.'],
        ], [], 3600.0)['previews'];
        $this->assertSame(['end'], array_column($end, 'key'));
        $this->assertSame([1230.0, 1250.0], [$end[0]['start'], $end[0]['end']]);
        $this->assertSame([['at' => 1240.0, 'label' => 'Clip ends']], $end[0]['marks']);

        $start = SectionCheckFocus::focus($song, ['song_publication_review'], [
            ['kind' => 'song_lyrics_outside_section', 'detail' => '1 transcript line(s) before the clip, inside section 9 (prayer) at 990.0s-996.0s, share 2 word pairs.'],
        ], [], 3600.0)['previews'];
        $this->assertSame(['start'], array_column($start, 'key'));

        $both = SectionCheckFocus::focus($song, ['song_publication_review'], [
            ['kind' => 'song_musical_introduction_moved', 'detail' => 'The start moved.'],
            ['kind' => 'song_lyrics_outside_section', 'detail' => '2 transcript line(s) after the clip, inside section 9 (prayer).'],
        ], [], 3600.0)['previews'];
        $this->assertSame(['start', 'end'], array_column($both, 'key'));
    }

    #[Test]
    public function a_held_song_whose_reasons_name_no_edge_previews_its_start_and_end(): void
    {
        $previews = SectionCheckFocus::focus(['type' => 'song', 'start' => 1000.0, 'end' => 1240.0], ['song_publication_review'], [
            ['kind' => 'uncorroborated_partial_recording', 'detail' => 'The recording is graded short_partial.'],
        ], [], 3600.0)['previews'];

        $this->assertSame(['start', 'end'], array_column($previews, 'key'));

        $short = SectionCheckFocus::focus(['type' => 'song', 'start' => 1000.0, 'end' => 1018.0], ['song_publication_review'], [
            ['kind' => 'short_song_clip', 'detail' => 'The clip runs 18.0s.'],
        ], [], 3600.0)['previews'];

        $this->assertSame(['whole'], array_column($short, 'key'), 'A short clip is heard whole.');
    }

    #[Test]
    public function an_unidentified_song_plays_the_stretch_with_the_most_transcribed_words(): void
    {
        $cues = [
            ['start' => 995.0, 'end' => 1001.0, 'text' => 'Let us stand and sing together now please everyone.'],
            ['start' => 1010.0, 'end' => 1015.0, 'text' => 'Oh'],
            ['start' => 1040.0, 'end' => 1048.0, 'text' => 'Great is thy faithfulness O God my Father'],
            ['start' => 1049.0, 'end' => 1058.0, 'text' => 'There is no shadow of turning with thee'],
            ['start' => 1070.0, 'end' => 1078.0, 'text' => 'Thou changest not'],
        ];

        $preview = SectionCheckFocus::focus(['type' => 'song', 'start' => 1000.0, 'end' => 1240.0], ['unmatched_song'], [], $cues, 3600.0)['previews'][0];

        $this->assertSame('lyrics', $preview['key']);
        $this->assertSame([1038.0, 1060.0, 1040.0, 1058.0], [$preview['start'], $preview['end'], $preview['from'], $preview['to']]);
        $this->assertSame(
            ['Great is thy faithfulness O God my Father', 'There is no shadow of turning with thee'],
            array_column($preview['cues'], 'text'),
            'The announcement before the song is not counted as its words.',
        );
    }

    #[Test]
    public function an_unidentified_song_with_no_transcribed_words_plays_its_opening(): void
    {
        $preview = SectionCheckFocus::focus(['type' => 'song', 'start' => 1000.0, 'end' => 1240.0], ['unmatched_song'], [], [], null)['previews'][0];

        $this->assertSame('opening', $preview['key']);
        $this->assertSame([1000.0, 1025.0], [$preview['start'], $preview['end']]);
    }

    #[Test]
    public function previews_stay_within_the_recording(): void
    {
        $previews = SectionCheckFocus::focus(['type' => 'song', 'start' => 4.0, 'end' => 595.0], ['song_publication_review'], [
            ['kind' => 'song_musical_introduction_moved', 'detail' => ''],
            ['kind' => 'song_closing_missing', 'detail' => ''],
        ], [], 600.0)['previews'];

        $this->assertSame([[0.0, 14.0], [585.0, 600.0]], array_map(static fn (array $preview): array => [$preview['start'], $preview['end']], $previews));
    }

    /** @return array{type: string, start: float, end: float} */
    private function talk(): array
    {
        return ['type' => 'short_talk', 'start' => 600.0, 'end' => 900.0];
    }
}
