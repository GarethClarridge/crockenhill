<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\Structure\EnsembleQuestionFocus;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The review question redesign's cases (docs/plans/SERVICE-REVIEW-2026-12-12.md, 15 December),
 * taken from the local recordings' banked questions.
 */
class EnsembleQuestionFocusTest extends TestCase
{
    #[Test]
    public function a_disputed_sermon_ending_asks_what_is_heard_after_the_earlier_ending_and_plays_only_that_stretch(): void
    {
        $cues = [
            ['start' => 1949.16, 'end' => 1960.0, 'text' => 'Let us pray.'],
            ['start' => 3930.0, 'end' => 3941.32, 'text' => 'In Jesus name, Amen.'],
            ['start' => 3950.0, 'end' => 3970.0, 'text' => 'Let us stand and sing hymn 520.'],
            ['start' => 4000.0, 'end' => 4010.0, 'text' => 'Verse one.'],
        ];

        $focus = EnsembleQuestionFocus::focus($this->recording1025(), $cues, 5400.0);

        $this->assertSame('Where does the sermon finish?', $focus['heading']);
        $this->assertSame('What do you hear after 1:05:41?', $focus['prompt']);
        $this->assertSame('Sermon “Make Every Effort” · 2 Peter 1:5-11', $focus['subject']);

        $this->assertCount(1, $focus['previews']);
        $preview = $focus['previews'][0];
        $this->assertSame([3931.33, 3995.0, 3941.33, 3985.0], [$preview['start'], $preview['end'], $preview['from'], $preview['to']]);
        $this->assertSame([['at' => 3941.33, 'label' => 'Earlier ending'], ['at' => 3985.0, 'label' => 'Later ending']], $preview['marks']);
        $this->assertSame(
            [['In Jesus name, Amen.', false], ['Let us stand and sing hymn 520.', true]],
            array_map(static fn (array $cue): array => [$cue['text'], $cue['disputed']], $preview['cues']),
            'Only the cues heard in the preview, not the introduction; the words between the endings are marked.',
        );

        $this->assertSame([
            ['The sermon or its closing prayer continues to 1:06:25', 'Use the later ending, as proposed (32:29–1:06:25)', [['question_id' => 'q1025', 'kind' => 'accept', 'slot' => null]]],
            ['The next part of the service begins', 'Use the earlier ending (32:29–1:05:41)', [['question_id' => 'q1025', 'kind' => 'choose', 'slot' => 1]]],
        ], array_map(static fn (array $choice): array => [$choice['label'], $choice['consequence'], $choice['answers']], $focus['choices']));

        $this->assertSame('The sermon finishes somewhere in between', $focus['correction']['label']);
        $this->assertTrue($focus['correction']['primary']);
        $this->assertSame('There was no separate sermon here', $focus['removal']['label'], 'Removing the sermon is kept apart from the timing choices.');
        $this->assertSame('I’m not sure', $focus['unsure']['label']);
        $this->assertSame([['question_id' => 'q1025', 'kind' => 'defer', 'slot' => null]], $focus['unsure']['answers']);
        $this->assertSame(['start' => 1949.16, 'end' => 3985.0], $focus['whole']);
    }

    /**
     * Register Q17: a question with no repeatable answer can be closed as a judgement call. The
     * proposal stands and the answer names the question's class, so the class can be given a
     * default; questions with nothing to weigh up (a missing sermon) do not offer it.
     */
    #[Test]
    public function a_judgement_call_keeps_the_proposal_and_names_the_question_class(): void
    {
        $focus = EnsembleQuestionFocus::focus($this->recording1025(), [], 5400.0);

        $this->assertSame('This is a judgement call', $focus['judgement']['label']);
        $this->assertSame(
            [['question_id' => 'q1025', 'kind' => 'accept', 'slot' => null, 'judgement_class' => 'sermon:end']],
            $focus['judgement']['answers'],
        );
        $this->assertSame('bible_reading:presence', EnsembleQuestionFocus::judgementClass([
            'type' => 'bible_reading', 'absent_slots' => [0, 1],
            'alternatives' => [['slots' => [2, 3], 'section' => ['start_time' => 10.0, 'end_time' => 90.0]]],
        ]));
        $this->assertNull(EnsembleQuestionFocus::focus(['question_id' => 'q', 'type' => 'sermon_absence', 'alternatives' => []], [])['judgement']);
    }

    #[Test]
    public function widely_separated_starts_get_a_preview_at_each_as_well_as_one_through_both(): void
    {
        $focus = EnsembleQuestionFocus::focus([
            'question_id' => 'q930',
            'type' => 'bible_reading',
            'written' => true,
            'start_time' => 1089.56,
            'end_time' => 1210.96,
            'absent_slots' => [],
            'supporting_slots' => [0, 1],
            'alternatives' => [
                ['slots' => [0, 1], 'section' => $this->section('bible_reading', 1089.56, 1210.96, ['title' => 'Mary visits Elizabeth', 'reading_reference' => 'Luke 1:39-56'])],
                ['slots' => [2, 3], 'section' => $this->section('bible_reading', 924.139, 1210.96, ['title' => 'Mary visits Elizabeth', 'reading_reference' => 'Luke 1:39-56'])],
            ],
        ], []);

        $this->assertSame('Where does the Bible reading start?', $focus['heading']);
        $this->assertSame('What do you hear before 18:10?', $focus['prompt']);
        $this->assertSame(['start', 'start-0', 'start-1'], array_column($focus['previews'], 'key'));
        $this->assertSame(['Around the start', 'Earlier start (15:24)', 'Later start (18:10)'], array_column($focus['previews'], 'label'));
        $this->assertSame([914.14, 934.14], [$focus['previews'][1]['start'], $focus['previews'][1]['end']]);
        $this->assertSame(
            ['The Bible reading has already begun', 'Something else is still happening until 18:10'],
            array_column($focus['choices'], 'label'),
        );
        $this->assertSame('choose', $focus['choices'][0]['answers'][0]['kind']);
        $this->assertSame(2, $focus['choices'][0]['answers'][0]['slot']);
        $this->assertSame('accept', $focus['choices'][1]['answers'][0]['kind']);
    }

    #[Test]
    public function a_talk_only_some_drafts_found_asks_whether_it_was_separate_and_previews_both_transitions(): void
    {
        $focus = EnsembleQuestionFocus::focus([
            'question_id' => 'q938',
            'type' => 'short_talk',
            'written' => false,
            'start_time' => 55.98,
            'end_time' => 363.099,
            'absent_slots' => [0, 1],
            'supporting_slots' => [2, 3],
            'alternatives' => [
                ['slots' => [2, 3], 'section' => $this->section('short_talk', 55.98, 363.099, ['title' => 'Trusting God in difficult times'])],
            ],
        ], []);

        $this->assertSame('Was there a separate short talk here?', $focus['heading']);
        $this->assertSame([55.98, 363.1], array_column($focus['previews'], 'from'));
        $this->assertSame([
            ['Yes, there was a short talk here', 'Add a short talk “Trusting God in difficult times” at 0:56–6:03', 'choose'],
            ['No, it was part of the item around it', 'Leave the short talk at 0:56–6:03 out, as proposed', 'accept'],
        ], array_map(static fn (array $choice): array => [$choice['label'], $choice['consequence'], $choice['answers'][0]['kind']], $focus['choices']));
        $this->assertSame('It was a different kind of activity', $focus['correction']['label']);
        $this->assertTrue($focus['correction']['primary']);
        $this->assertNull($focus['removal']);
    }

    #[Test]
    public function choosing_a_planned_talk_sets_its_ending_with_it_so_an_ending_cannot_silently_change_the_plan_link(): void
    {
        $focus = EnsembleQuestionFocus::focus([
            'question_id' => 'q967',
            'type' => 'short_talk',
            'written' => true,
            'start_time' => 762.64,
            'end_time' => 1029.28,
            'absent_slots' => [],
            'supporting_slots' => [2, 0],
            'alternatives' => [
                ['slots' => [2, 0], 'section' => $this->section('short_talk', 762.64, 1021.8, ['title' => 'Jesus, the same yesterday, today and forever'])],
                ['slots' => [1], 'section' => $this->section('short_talk', 762.64, 1065.24, ['title' => '225 years of God’s faithfulness', 'oos_item_id' => 39155])],
                ['slots' => [3], 'section' => $this->section('short_talk', 762.64, 1065.24, ['title' => 'Jesus, the same yesterday, today and forever', 'oos_item_id' => 39157])],
            ],
        ], [], null, [
            ['id' => 39155, 'title' => '225 years of God’s faithfulness'],
            ['id' => 39157, 'title' => 'Jesus, the same yesterday, today and forever'],
        ]);

        $this->assertSame('Which planned short talk was this? And where did it finish?', $focus['heading']);
        $this->assertFalse($focus['staged'], 'Each plan entry has one ending, so there is nothing to choose in a second step.');
        $this->assertSame([
            ['Not in the plan, finishing at 17:02', 'accept', null],
            ['Planned as “225 years of God’s faithfulness”, finishing at 17:45', 'choose', 1],
            ['Planned as “Jesus, the same yesterday, today and forever”, finishing at 17:45', 'choose', 3],
        ], array_map(static fn (array $choice): array => [$choice['label'], $choice['answers'][0]['kind'], $choice['answers'][0]['slot']], $focus['choices']));
        $this->assertSame(['end'], array_column($focus['previews'], 'key'), 'The ending is previewed, not the whole talk.');
    }

    #[Test]
    public function a_plan_entry_with_two_possible_endings_is_asked_in_stages(): void
    {
        $focus = EnsembleQuestionFocus::focus([
            'question_id' => 'q-staged',
            'type' => 'short_talk',
            'written' => true,
            'start_time' => 100.0,
            'end_time' => 400.0,
            'absent_slots' => [],
            'supporting_slots' => [0],
            'alternatives' => [
                ['slots' => [0], 'section' => $this->section('short_talk', 100.0, 300.0, ['oos_item_id' => 1])],
                ['slots' => [1], 'section' => $this->section('short_talk', 100.0, 400.0, ['oos_item_id' => 1])],
                ['slots' => [2], 'section' => $this->section('short_talk', 100.0, 400.0, ['oos_item_id' => null])],
            ],
        ], [], null, [['id' => 1, 'title' => 'Children’s talk']]);

        $this->assertTrue($focus['staged']);
        $this->assertSame(
            [['Planned as “Children’s talk”', 'Finishing at 5:00'], ['Planned as “Children’s talk”', 'Finishing at 6:40'], ['Not in the plan', 'Finishing at 6:40']],
            array_map(static fn (array $choice): array => [$choice['stage'], $choice['label']], $focus['choices']),
        );
    }

    #[Test]
    public function versions_that_would_save_the_same_section_are_one_choice(): void
    {
        $focus = EnsembleQuestionFocus::focus([
            'question_id' => 'q-same',
            'type' => 'bible_reading',
            'written' => true,
            'start_time' => 0.0,
            'end_time' => 165.63,
            'absent_slots' => [],
            'supporting_slots' => [2, 3],
            'alternatives' => [
                ['slots' => [2, 3], 'section' => $this->section('bible_reading', 0.0, 165.63, ['title' => 'Hosea 11:12–12:14', 'reading_reference' => 'Hosea 11:12–12:14'])],
                ['slots' => [0], 'section' => $this->section('bible_reading', 0.0, 165.63, ['title' => 'Bible reading: Hosea', 'reading_reference' => 'Hosea 11:12-14'])],
                ['slots' => [1], 'section' => $this->section('bible_reading', 0.0, 165.63, ['title' => 'Reading', 'reading_reference' => 'Hosea 11:12-14'])],
            ],
        ], []);

        $this->assertSame('Which passage was read?', $focus['heading']);
        $this->assertSame(['Hosea 11:12–12:14', 'Hosea 11:12-14'], array_column($focus['choices'], 'label'), 'Free-text titles are not a saved difference.');
        $this->assertSame(['whole'], array_column($focus['previews'], 'key'));
    }

    #[Test]
    public function previews_stay_within_the_recording(): void
    {
        $dispute = $this->recording1025();
        $dispute['alternatives'][0]['section']['end_time'] = 3990.0;
        $dispute['end_time'] = 3990.0;

        $focus = EnsembleQuestionFocus::focus($dispute, [], 3992.0);

        $this->assertSame(3992.0, $focus['previews'][0]['end']);
    }

    #[Test]
    public function a_reading_inside_a_disputed_sermon_stretch_is_one_question_answered_for_both(): void
    {
        $sermon = [
            'question_id' => 'q-sermon',
            'type' => 'sermon',
            'written' => true,
            'start_time' => 600.0,
            'end_time' => 2200.0,
            'absent_slots' => [],
            'supporting_slots' => [0, 1],
            'alternatives' => [
                ['slots' => [0, 1], 'section' => $this->section('sermon', 600.0, 2200.0)],
                ['slots' => [2, 3], 'section' => $this->section('sermon', 700.0, 2200.0)],
            ],
        ];
        $reading = [
            'question_id' => 'q-reading',
            'type' => 'bible_reading',
            'written' => false,
            'start_time' => 610.0,
            'end_time' => 690.0,
            'absent_slots' => [0, 1],
            'supporting_slots' => [2, 3],
            'alternatives' => [
                ['slots' => [2, 3], 'section' => $this->section('bible_reading', 610.0, 690.0, ['reading_reference' => 'Luke 15:1-10'])],
            ],
        ];

        $this->assertTrue(EnsembleQuestionFocus::settlesStretch($sermon, $reading));
        $focus = EnsembleQuestionFocus::focus($sermon, [], null, [], $reading);

        $this->assertSame('Is a Bible reading “Luke 15:1-10”, 10:10–11:30 part of the sermon?', $focus['heading']);
        $this->assertSame([
            [['question_id' => 'q-sermon', 'kind' => 'choose', 'slot' => 0], ['question_id' => 'q-reading', 'kind' => 'accept', 'slot' => null]],
            [['question_id' => 'q-sermon', 'kind' => 'choose', 'slot' => 2], ['question_id' => 'q-reading', 'kind' => 'choose', 'slot' => 2]],
        ], array_column($focus['choices'], 'answers'));
        $this->assertSame(['q-sermon', 'q-reading'], array_column($focus['unsure']['answers'], 'question_id'));
    }

    #[Test]
    public function a_recorded_answer_reads_back_in_the_words_of_the_choice_that_saves_it(): void
    {
        $question = $this->recording1025();

        $this->assertSame(
            'The next part of the service begins — use the earlier ending (32:29–1:05:41)',
            EnsembleQuestionFocus::recordedLabel(['kind' => 'choose', 'question' => $question, 'resolution' => ['sections' => [$question['alternatives'][1]['section']]]]),
        );
        $this->assertSame(
            'The sermon or its closing prayer continues to 1:06:25 — use the later ending, as proposed (32:29–1:06:25)',
            EnsembleQuestionFocus::recordedLabel(['kind' => 'accept', 'question' => $question, 'resolution' => ['sections' => [$question['alternatives'][0]['section']]]]),
        );
        $this->assertSame(
            'There was no separate sermon here — remove the sermon at 32:29–1:06:25 from the order',
            EnsembleQuestionFocus::recordedLabel(['kind' => 'remove', 'question' => $question, 'resolution' => ['absent' => true]]),
        );
        $this->assertNull(EnsembleQuestionFocus::recordedLabel(['kind' => 'correct', 'question' => $question, 'resolution' => ['sections' => []]]));
    }

    /** @return array<string, mixed> */
    private function recording1025(): array
    {
        $section = ['title' => 'Make Every Effort', 'sermon_reference' => '2 Peter 1:5-11'];

        return [
            'question_id' => 'q1025',
            'type' => 'sermon',
            'written' => true,
            'start_time' => 1949.16,
            'end_time' => 3985.0,
            'absent_slots' => [],
            'supporting_slots' => [0, 3],
            'alternatives' => [
                ['slots' => [0, 3], 'section' => $this->section('sermon', 1949.16, 3985.0, $section)],
                ['slots' => [1, 2], 'section' => $this->section('sermon', 1949.16, 3941.33, $section)],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function section(string $type, float $start, float $end, array $fields = []): array
    {
        return [
            'type' => $type,
            'start_time' => $start,
            'end_time' => $end,
            'title' => null,
            'song_title' => null,
            'reading_reference' => null,
            'sermon_reference' => null,
            'oos_item_id' => null,
            ...$fields,
        ];
    }
}
