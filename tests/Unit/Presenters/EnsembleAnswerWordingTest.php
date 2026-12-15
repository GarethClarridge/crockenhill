<?php

declare(strict_types=1);

namespace Tests\Unit\Presenters;

use App\Presenters\EnsembleAnswerWording;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class EnsembleAnswerWordingTest extends TestCase
{
    /** Run 1164's question: two draws had a separate song introduction, one did not. */
    private const array INTRODUCTION_QUESTION = [
        'type' => 'other',
        'start_time' => 3693.16,
        'end_time' => 3741.46,
        'written' => true,
        'absent_slots' => [1],
    ];

    private const array INTRODUCTION = [
        'type' => 'other',
        'title' => 'Song introduction',
        'start_time' => 3693.16,
        'end_time' => 3741.46,
    ];

    #[Test]
    public function choosing_a_section_some_draws_left_out_keeps_it_as_its_own_section(): void
    {
        $this->assertSame(
            'Keep “Song introduction” (1:01:33–1:02:21) as its own section',
            EnsembleAnswerWording::choose(self::INTRODUCTION_QUESTION, self::INTRODUCTION),
        );
    }

    #[Test]
    public function choosing_between_readings_of_the_same_section_records_it_as_one(): void
    {
        $question = ['type' => 'bible_reading', 'start_time' => 420.0, 'end_time' => 590.0, 'absent_slots' => []];
        $section = ['type' => 'bible_reading', 'reading_reference' => 'Luke 15:1-10', 'start_time' => 420.0, 'end_time' => 590.0];

        $this->assertSame('Record it as Bible Reading “Luke 15:1-10” (7:00–9:50)', EnsembleAnswerWording::choose($question, $section));
    }

    #[Test]
    public function accept_and_remove_name_the_section_they_decide(): void
    {
        $this->assertSame('Keep the proposed section at 1:01:33–1:02:21', EnsembleAnswerWording::accept(self::INTRODUCTION_QUESTION));
        $this->assertSame(
            'Leave out the section at 1:01:33–1:02:21, as proposed',
            EnsembleAnswerWording::accept([...self::INTRODUCTION_QUESTION, 'written' => false]),
        );
        $this->assertSame('No separate section at 1:01:33–1:02:21', EnsembleAnswerWording::remove(self::INTRODUCTION_QUESTION));
    }

    #[Test]
    public function a_recorded_answer_reads_back_in_the_words_its_button_used(): void
    {
        $chosen = ['kind' => 'choose', 'question' => self::INTRODUCTION_QUESTION, 'resolution' => ['sections' => [self::INTRODUCTION]]];

        $this->assertSame(EnsembleAnswerWording::choose(self::INTRODUCTION_QUESTION, self::INTRODUCTION), EnsembleAnswerWording::recorded($chosen));
        $this->assertSame(
            'No, it was part of the item around it — remove the item at 1:01:33–1:02:21 from the order',
            EnsembleAnswerWording::recorded(['kind' => 'remove', 'question' => self::INTRODUCTION_QUESTION, 'resolution' => ['absent' => true]]),
            'A removal reads back in the words of the focused choice that saves it.',
        );
        $this->assertSame(
            'Keep the proposed “Song introduction” (1:01:33–1:02:21)',
            EnsembleAnswerWording::recorded(['kind' => 'accept', 'question' => self::INTRODUCTION_QUESTION, 'resolution' => ['sections' => [self::INTRODUCTION]]]),
        );
    }

    #[Test]
    public function corrections_and_a_missing_sermon_read_back_plainly(): void
    {
        $this->assertSame(
            'Corrected to “Song introduction” (1:01:33–1:02:21), then Song “O For A Thousand Tongues” (1:02:21–1:05:50)',
            EnsembleAnswerWording::recorded(['kind' => 'correct', 'question' => self::INTRODUCTION_QUESTION, 'resolution' => ['sections' => [
                self::INTRODUCTION,
                ['type' => 'song', 'song_title' => 'O For A Thousand Tongues', 'start_time' => 3741.46, 'end_time' => 3950.24],
            ]]]),
        );
        $this->assertSame(
            'Corrected: nothing belongs at 1:01:33–1:02:21',
            EnsembleAnswerWording::recorded(['kind' => 'correct', 'question' => self::INTRODUCTION_QUESTION, 'resolution' => ['sections' => []]]),
        );
        $this->assertSame(
            'No sermon at this service: Testimony evening',
            EnsembleAnswerWording::recorded(['kind' => 'absent', 'question' => [], 'resolution' => null, 'explanation' => 'Testimony evening']),
        );
    }
}
