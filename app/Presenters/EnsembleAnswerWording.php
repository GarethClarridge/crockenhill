<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Enums\ServiceSectionType;
use App\Services\ChurchService\Structure\EnsembleQuestionFocus;
use App\Support\ServiceTimestamp;

/**
 * Words a structure question's answer choices, and the answers recorded against them, from the
 * same sections, so a button says what pressing it records and the recorded answer reads back in
 * the same terms. Run 1164 (12-10): "Use this version" beside a terse line left the operator
 * checking the database to learn which arrangement they had chosen.
 */
final class EnsembleAnswerWording
{
    /**
     * The button for choosing one recorded alternative.
     *
     * @param  array<string, mixed>  $question
     * @param  array<string, mixed>  $section  the alternative's section
     */
    public static function choose(array $question, array $section): string
    {
        return self::separatenessInDispute($question)
            ? 'Keep '.self::describe($section).' as its own section'
            : 'Record it as '.self::describe($section);
    }

    /** @param  array<string, mixed>  $question */
    public static function accept(array $question): string
    {
        return ($question['written'] ?? false) === true
            ? 'Keep the proposed '.self::typeLabel($question).' at '.self::times($question)
            : 'Leave out the '.self::typeLabel($question).' at '.self::times($question).', as proposed';
    }

    /** @param  array<string, mixed>  $question */
    public static function remove(array $question): string
    {
        return 'No separate '.self::typeLabel($question).' at '.self::times($question);
    }

    /**
     * What an applied ruling recorded, in the words its button used: the focused choice that
     * saves the same thing ({@see EnsembleQuestionFocus}), otherwise the version it settled on.
     *
     * @param  array<string, mixed>  $ruling
     */
    public static function recorded(array $ruling): string
    {
        $question = is_array($ruling['question'] ?? null) ? $ruling['question'] : [];
        $resolution = is_array($ruling['resolution'] ?? null) ? $ruling['resolution'] : null;
        $sections = array_values(array_filter((array) ($resolution['sections'] ?? []), 'is_array'));

        $chosen = EnsembleQuestionFocus::recordedLabel($ruling);

        return match (true) {
            ($ruling['judgement_call'] ?? false) === true => 'A judgement call: the proposal was kept',
            $chosen !== null => $chosen,
            ($ruling['kind'] ?? null) === 'absent' => 'No sermon at this service'.(is_string($ruling['explanation'] ?? null) && $ruling['explanation'] !== '' ? ': '.$ruling['explanation'] : ''),
            ($ruling['kind'] ?? null) === 'defer' => 'Cannot tell yet',
            ($resolution['absent'] ?? false) === true => self::remove($question),
            ($ruling['kind'] ?? null) === 'correct' => $sections === []
                ? 'Corrected: nothing belongs at '.self::times($question)
                : 'Corrected to '.implode(', then ', array_map(self::describe(...), $sections)),
            ($ruling['kind'] ?? null) === 'choose' && count($sections) === 1 => self::choose($question, $sections[0]),
            ($ruling['kind'] ?? null) === 'accept' && count($sections) === 1 => 'Keep the proposed '.self::describe($sections[0]),
            default => 'Answered ('.(string) ($ruling['kind'] ?? 'unknown').')',
        };
    }

    /**
     * A section in church language: its type, any name, and its time in the recording.
     *
     * @param  array<string, mixed>  $section
     */
    public static function describe(array $section): string
    {
        $name = null;

        foreach (['song_title', 'reading_reference', 'sermon_reference', 'title'] as $key) {
            if (is_string($section[$key] ?? null) && trim($section[$key]) !== '') {
                $name = trim($section[$key]);

                break;
            }
        }

        $label = match (true) {
            $name === null => ucfirst(self::typeLabel($section)),
            ($section['type'] ?? null) === ServiceSectionType::Other->value => '“'.$name.'”',
            default => self::typeLabel($section).' “'.$name.'”',
        };

        return $label.' ('.self::times($section).')';
    }

    /** @param  array<string, mixed>  $span */
    public static function times(array $span): string
    {
        return ServiceTimestamp::format(round((float) ($span['start_time'] ?? 0)))
            .'–'.ServiceTimestamp::format(round((float) ($span['end_time'] ?? 0)));
    }

    /** @param  array<string, mixed>  $section */
    private static function typeLabel(array $section): string
    {
        $type = is_string($section['type'] ?? null) ? ServiceSectionType::tryFrom($section['type']) : null;

        return $type instanceof ServiceSectionType && $type !== ServiceSectionType::Other ? $type->label() : 'section';
    }

    /**
     * Whether the draws disagree on the section being there at all, rather than on what it is:
     * some drew it and the question's `absent_slots` did not.
     *
     * @param  array<string, mixed>  $question
     */
    private static function separatenessInDispute(array $question): bool
    {
        return is_array($question['absent_slots'] ?? null) && $question['absent_slots'] !== [];
    }
}
