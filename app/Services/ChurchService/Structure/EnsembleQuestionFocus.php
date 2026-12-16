<?php

declare(strict_types=1);

namespace App\Services\ChurchService\Structure;

use App\Actions\ServiceReview\AnswerServiceStructureEnsembleQuestion;
use App\Enums\ServiceSectionType;
use App\Support\ServiceTimestamp;

/**
 * Turns one banked structure question into what a volunteer is asked: the specific
 * disagreement as a question, the short stretches of recording that tell the answers apart, and
 * one choice per distinct outcome with what choosing it will change.
 *
 * Deterministic and read-only: it compares the versions the drafts proposed and never calls a
 * model. Every choice maps to existing answer kinds and exact alternatives, so pressing it
 * records exactly what {@see AnswerServiceStructureEnsembleQuestion}
 * already accepts. Review question redesign, docs/plans/SERVICE-REVIEW-2026-12-12.md (15 Dec):
 * the page played every alternative plus ten seconds and showed the first twelve cues, so an
 * ending question opened on the introduction (recording 1025: a 34-minute span for a
 * 44-second disagreement).
 *
 * @phpstan-type Focus array{
 *     heading: string,
 *     prompt: ?string,
 *     subject: ?string,
 *     staged: bool,
 *     previews: list<array{key: string, label: string, start: float, end: float, from: float, to: float, marks: list<array{at: float, label: string}>, cues: list<array{start: float, end: float, text: string, disputed: bool}>}>,
 *     choices: list<array{key: string, label: string, consequence: string, stage: ?string, effect: ?string, answers: list<array{question_id: string, kind: string, slot: int|null}>}>,
 *     correction: ?array{label: string, consequence: string, primary: bool},
 *     removal: ?array{label: string, consequence: string, effect: string, answers: list<array{question_id: string, kind: string, slot: int|null}>},
 *     unsure: ?array{label: string, consequence: string, answers: list<array{question_id: string, kind: string, slot: int|null}>},
 *     judgement: ?array{label: string, consequence: string, answers: list<array{question_id: string, kind: string, slot: int|null, judgement_class: string}>},
 *     whole: ?array{start: float, end: float},
 * }
 */
final class EnsembleQuestionFocus
{
    /** Recording either side of a disputed point. */
    public const CONTEXT_SECONDS = 10.0;

    /** Candidates further apart than this are also previewed separately, each on its own. */
    public const SEPARATE_PREVIEW_SECONDS = 60.0;

    /** Extra recording either side when the reviewer asks for more context. */
    public const MORE_CONTEXT_SECONDS = 30.0;

    /** A whole span this short or shorter is heard whole when the question is not about an edge. */
    private const WHOLE_SPAN_SECONDS = 180.0;

    /** How much of a long span's opening is heard for a question about what it is. */
    private const OPENING_SECONDS = 45.0;

    /** Seconds two versions' edges must differ by to count as a different edge. */
    public const EDGE_TOLERANCE = 1.0;

    /** The items a sermon is merged across ({@see SilenceSnapService}). */
    private const INTERRUPTION_TYPES = ['bible_reading', 'prayer'];

    /** The spoken items whose edge dispute can be decided by an item inside the disputed stretch. */
    private const STRETCH_OWNER_TYPES = ['sermon', 'short_talk'];

    /** Seconds two versions' edges may differ by and still be the same edge, for grouping. */
    private const STRETCH_TOLERANCE = 2.0;

    /** The fields that name what a section is, in the order the export has always listed them. */
    private const IDENTITY_FIELDS = ['type', 'song_title', 'oos_item_id', 'reading_reference', 'sermon_reference'];

    /**
     * The fields the versions disagree on, in the composer's terms (free-text titles never are):
     * `start`, `end`, then any of {@see self::IDENTITY_FIELDS}.
     *
     * @param  list<array<string, mixed>>  $alternatives
     * @return list<string>
     */
    public static function differences(array $alternatives): array
    {
        if (count($alternatives) < 2) {
            return [];
        }

        $sections = array_column($alternatives, 'section');
        $differences = [];

        foreach (['start_time' => 'start', 'end_time' => 'end'] as $field => $name) {
            $values = array_map(static fn (array $section): float => (float) $section[$field], $sections);
            sort($values);

            if (end($values) - reset($values) >= self::EDGE_TOLERANCE) {
                $differences[] = $name;
            }
        }

        foreach (self::IDENTITY_FIELDS as $field) {
            if (count(array_unique(array_map(static fn (array $section): string => json_encode($section[$field] ?? null, JSON_THROW_ON_ERROR), $sections))) > 1) {
                $differences[] = $field;
            }
        }

        return $differences;
    }

    /**
     * The class of question a judgement call asks a default for (register Q17): the check, the
     * section type and what the versions disagree on, `presence` when some drafts leave it out.
     *
     * @param  array<string, mixed>  $dispute
     */
    public static function judgementClass(array $dispute): string
    {
        $differences = self::differences(array_values(array_filter($dispute['alternatives'] ?? [], 'is_array')));

        if (($dispute['absent_slots'] ?? []) !== []) {
            array_unshift($differences, 'presence');
        }

        return implode(':', array_filter([
            is_string($dispute['check'] ?? null) ? $dispute['check'] : null,
            (string) ($dispute['type'] ?? 'unknown'),
            $differences === [] ? 'other' : implode('+', $differences),
        ]));
    }

    /**
     * Whether a sermon or talk question and a reading or prayer question settle one decision: the
     * drafts split two ways over where the sermon (or talk) starts or ends, and the item is
     * exactly what lies in the stretch between, present in the drafts that stop short of it and
     * absent in those that run through it. 949 in canary 12 asked both and was answered
     * inconsistently (operator, 2026-10-06: "It's really one question"). Overlap alone is not
     * enough: an item the same drafts do not split over is its own question.
     *
     * @param  array<string, mixed>  $owner
     * @param  array<string, mixed>  $inner
     */
    public static function settlesStretch(array $owner, array $inner): bool
    {
        $stretch = self::disputedStretch($owner);

        if ($stretch === null || ! in_array($inner['type'] ?? null, self::INTERRUPTION_TYPES, true)
            || ! is_numeric($inner['start_time'] ?? null) || ! is_numeric($inner['end_time'] ?? null)
            || (float) $inner['start_time'] < $stretch['from'] - self::STRETCH_TOLERANCE
            || (float) $inner['end_time'] > $stretch['to'] + self::STRETCH_TOLERANCE) {
            return false;
        }

        $present = array_merge(...array_map(static fn (array $alternative): array => array_map(intval(...), (array) $alternative['slots']), array_values(array_filter($inner['alternatives'] ?? [], 'is_array'))));
        $absent = array_map(intval(...), (array) ($inner['absent_slots'] ?? []));
        sort($present);
        sort($absent);

        return $present === $stretch['excluding_slots'] && $absent === $stretch['including_slots'];
    }

    /**
     * The stretch a two-way sermon or talk question is about: between the two versions' differing
     * start (or end), with the drafts that include it in the item and those that leave it out.
     *
     * @param  array<string, mixed>  $owner
     * @return array{from: float, to: float, edge: string, including: int, excluding: int, including_slots: list<int>, excluding_slots: list<int>}|null
     */
    public static function disputedStretch(array $owner): ?array
    {
        $alternatives = array_values(array_filter($owner['alternatives'] ?? [], 'is_array'));

        if (! in_array($owner['type'] ?? null, self::STRETCH_OWNER_TYPES, true) || count($alternatives) !== 2 || ($owner['absent_slots'] ?? []) !== []) {
            return null;
        }

        [$a, $b] = array_map(static fn (array $alternative): array => [(float) $alternative['section']['start_time'], (float) $alternative['section']['end_time']], $alternatives);
        $startsDiffer = abs($a[0] - $b[0]) > self::STRETCH_TOLERANCE;
        $endsDiffer = abs($a[1] - $b[1]) > self::STRETCH_TOLERANCE;

        if ($startsDiffer === $endsDiffer) {
            return null;
        }

        // The version reaching further over the stretch includes it.
        $including = $startsDiffer ? ($a[0] < $b[0] ? 0 : 1) : ($a[1] > $b[1] ? 0 : 1);
        $edge = $startsDiffer ? 0 : 1;
        $slots = static function (array $alternative): array {
            $slots = array_map(intval(...), (array) $alternative['slots']);
            sort($slots);

            return $slots;
        };

        return [
            'from' => min($a[$edge], $b[$edge]),
            'to' => max($a[$edge], $b[$edge]),
            'edge' => $startsDiffer ? 'start' : 'end',
            'including' => $including,
            'excluding' => 1 - $including,
            'including_slots' => $slots($alternatives[$including]),
            'excluding_slots' => $slots($alternatives[1 - $including]),
        ];
    }

    /**
     * What to ask about one question.
     *
     * `$inner` is a reading or prayer question this one settles ({@see self::settlesStretch()}):
     * its answer is given with this one's, so the two cannot be answered inconsistently.
     *
     * @param  array<string, mixed>  $dispute
     * @param  list<array<string, mixed>>  $cues  the transcript cues of the recording
     * @param  list<array{id: int, title: ?string}>  $planItems  the planned items, to name a plan link
     * @param  array<string, mixed>|null  $inner
     * @return Focus
     */
    public static function focus(array $dispute, array $cues, ?float $duration = null, array $planItems = [], ?array $inner = null): array
    {
        $type = (string) ($dispute['type'] ?? 'unknown');
        $alternatives = array_values(array_filter($dispute['alternatives'] ?? [], 'is_array'));
        $check = $dispute['check'] ?? null;

        $focus = match (true) {
            $type === 'sermon_absence' => self::absenceFocus(),
            $type === 'degraded_coverage' => self::degradedFocus($dispute),
            $check === LoopedSegmentChecks::CHECK && $alternatives !== [] && is_array($dispute['loop'] ?? null) => self::loopFocus($dispute, $alternatives, $duration),
            $check === TalkEdgeChecks::CHECK && $alternatives !== [] => self::talkEdgeFocus($dispute, $alternatives, $duration),
            $inner !== null && self::settlesStretch($dispute, $inner) => self::stretchFocus($dispute, $inner, $alternatives, $duration),
            ($dispute['absent_slots'] ?? []) !== [] => self::presenceFocus($dispute, $alternatives, $duration, $planItems),
            default => self::versionsFocus($dispute, $alternatives, $duration, $planItems),
        };

        $whole = self::span($dispute, $alternatives);

        /** @var Focus $result the builders above each supply their part of the shape */
        $result = [
            'subject' => self::subject($alternatives, $dispute),
            'correction' => null,
            'removal' => null,
            'unsure' => [
                'label' => 'I’m not sure',
                'consequence' => 'Saves that you couldn’t tell. The question stays open for someone else.',
                'answers' => array_map(
                    static fn (array $question): array => self::answer($question, 'defer'),
                    $inner !== null && self::settlesStretch($dispute, $inner) ? [$dispute, $inner] : [$dispute],
                ),
            ],
            'judgement' => in_array($type, ['sermon_absence', 'degraded_coverage'], true) ? null : [
                'label' => 'This is a judgement call',
                'consequence' => 'Either answer would do and nobody could hear it the same way twice. Keeps the proposal, closes the question and asks for a fixed rule for questions like it.',
                'answers' => array_map(
                    static fn (array $question): array => [...self::answer($question, 'accept'), 'judgement_class' => self::judgementClass($question)],
                    $inner !== null && self::settlesStretch($dispute, $inner) ? [$dispute, $inner] : [$dispute],
                ),
            ],
            'whole' => $whole,
            'prompt' => null,
            'staged' => false,
            ...$focus,
            'previews' => array_map(static fn (array $preview): array => [
                ...$preview,
                'cues' => self::cuesFor($cues, $preview['start'], $preview['end'], $preview['from'], $preview['to']),
            ], $focus['previews'] ?? []),
        ];

        return $result;
    }

    /**
     * The words of the choice an applied answer recorded, matched by what it saved, or null when
     * no choice saves that (a manual correction, or a question asked differently before).
     *
     * @param  array<string, mixed>  $ruling
     */
    public static function recordedLabel(array $ruling): ?string
    {
        $question = is_array($ruling['question'] ?? null) ? $ruling['question'] : null;
        $resolution = is_array($ruling['resolution'] ?? null) ? $ruling['resolution'] : null;

        if ($question === null || $resolution === null || ($ruling['kind'] ?? null) === 'correct') {
            return null;
        }

        $sections = array_values(array_filter((array) ($resolution['sections'] ?? []), 'is_array'));
        $effect = match (true) {
            ($resolution['absent'] ?? false) === true => 'absent',
            count($sections) === 1 => self::effectKey($sections[0]),
            default => null,
        };

        if ($effect === null) {
            return null;
        }

        $focus = self::focus($question, []);

        foreach ([...$focus['choices'], ...array_filter([$focus['removal']])] as $choice) {
            if (($choice['effect'] ?? null) === $effect) {
                return $choice['label'].' — '.lcfirst($choice['consequence']);
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function absenceFocus(): array
    {
        return [
            'heading' => 'Was there a sermon at this service?',
            'prompt' => 'None of the drafts found a sermon, but not all of them said the service had none.',
            'choices' => [],
            'previews' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $dispute
     * @return array<string, mixed>
     */
    private static function degradedFocus(array $dispute): array
    {
        return [
            'heading' => 'Is the order of events right?',
            'prompt' => 'Fewer drafts than usual completed, so this order rests on fewer opinions. Read the order below.',
            'choices' => [[
                'key' => 'accept',
                'label' => 'Yes, the order below is right',
                'consequence' => 'Keep the order from the drafts that completed',
                'stage' => null,
                'effect' => null,
                'answers' => [self::answer($dispute, 'accept')],
            ]],
            'previews' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $dispute
     * @param  list<array<string, mixed>>  $alternatives
     * @return array<string, mixed>
     */
    private static function loopFocus(array $dispute, array $alternatives, ?float $duration): array
    {
        $loop = $dispute['loop'];
        $section = $alternatives[0]['section'];
        $noun = self::noun((string) $dispute['type']);
        $length = (float) $loop['end_time'] - (float) $loop['start_time'];
        $opening = (float) $loop['opening_at'];
        $trimmed = (float) $section['end_time'] < (float) $dispute['end_time']
            ? sprintf('End the %s at %s', $noun, self::clock((float) $section['end_time']))
            : sprintf('Start the %s at %s', $noun, self::clock((float) $section['start_time']));

        return [
            'heading' => sprintf('Is the %s at %s played twice?', $noun, self::clock((float) $loop['start_time'])),
            'prompt' => 'Listen to both. A pre-recorded segment that looped replays the same audio; a passage that repeats its own words, as psalms often do, belongs.',
            'previews' => array_values(array_filter([
                self::preview('first', 'First time', $opening, $opening + $length, [['at' => $opening, 'label' => 'First time']], $duration, 3.0),
                self::preview('again', 'Heard again', (float) $loop['start_time'], (float) $loop['end_time'], [['at' => (float) $loop['start_time'], 'label' => 'Heard again']], $duration, 3.0),
            ])),
            'choices' => [
                ['key' => 'alt0', 'label' => 'It’s the same recording played again', 'consequence' => $trimmed, 'stage' => null, 'effect' => self::effectKey($section),
                    'answers' => [self::answer($dispute, 'choose', (int) $alternatives[0]['slots'][0])]],
                ['key' => 'keep', 'label' => 'It belongs here', 'consequence' => "Keep the {$noun} as it is", 'stage' => null, 'effect' => null,
                    'answers' => [self::answer($dispute, 'accept')]],
            ],
            'correction' => ['label' => 'Something else is wrong', 'consequence' => 'Set the times yourself', 'primary' => false],
        ];
    }

    /**
     * @param  array<string, mixed>  $dispute
     * @param  list<array<string, mixed>>  $alternatives
     * @return array<string, mixed>
     */
    private static function talkEdgeFocus(array $dispute, array $alternatives, ?float $duration): array
    {
        $section = $alternatives[0]['section'];
        $edges = array_values(array_intersect(['start', 'end'], (array) ($dispute['edges'] ?? ['start', 'end'])));
        $edges = $edges === [] ? ['start', 'end'] : $edges;
        $previews = [];

        foreach ($edges as $edge) {
            $at = (float) $section[$edge.'_time'];
            $previews[] = self::preview($edge, $edge === 'start' ? 'Around the start' : 'Around the end', $at, $at,
                [['at' => $at, 'label' => $edge === 'start' ? 'Proposed start' : 'Proposed end']], $duration);
        }

        $where = match ($edges) {
            ['start'] => 'start',
            ['end'] => 'finish',
            default => 'start and finish',
        };

        return [
            'heading' => "Does the talk {$where} in the right place?",
            'prompt' => 'Every draft agreed on this talk, but it runs straight into the next part of the service with no pause.',
            'previews' => array_values(array_filter($previews)),
            'choices' => [[
                'key' => 'alt0',
                'label' => 'Yes, it’s right',
                'consequence' => sprintf('Keep the talk at %s', self::times($section)),
                'stage' => null,
                'effect' => self::effectKey($section),
                'answers' => [self::answer($dispute, 'choose', (int) $alternatives[0]['slots'][0])],
            ]],
            'correction' => ['label' => "No, it should {$where} somewhere else", 'consequence' => 'Set the times yourself and preview before saving', 'primary' => true],
        ];
    }

    /**
     * A sermon (or talk) whose disputed stretch is exactly a reading or prayer some drafts made
     * its own item: one question, each answer recorded for both.
     *
     * @param  array<string, mixed>  $owner
     * @param  array<string, mixed>  $inner
     * @param  list<array<string, mixed>>  $alternatives
     * @return array<string, mixed>
     */
    private static function stretchFocus(array $owner, array $inner, array $alternatives, ?float $duration): array
    {
        $stretch = self::disputedStretch($owner);
        assert($stretch !== null);
        $noun = self::noun((string) $owner['type']);
        $innerAlternatives = array_values(array_filter($inner['alternatives'], 'is_array'));
        $innerSection = $innerAlternatives[0]['section'];
        $item = self::describeSection($innerSection);
        $including = $alternatives[$stretch['including']];
        $excluding = $alternatives[$stretch['excluding']];
        $innerChosen = array_values(array_filter($innerAlternatives, static fn (array $alternative): bool => in_array($excluding['slots'][0], $alternative['slots'], true)))[0] ?? $innerAlternatives[0];
        $leaveOut = ($inner['written'] ?? false) === true ? 'remove' : 'accept';

        return [
            'heading' => sprintf('Is %s part of the %s?', $item, $noun),
            'prompt' => sprintf('Listen from %s to %s.', self::clock($stretch['from']), self::clock($stretch['to'])),
            'previews' => self::edgePreviews($stretch['edge'], [$stretch['from'], $stretch['to']], $duration),
            'choices' => [
                [
                    'key' => 'including',
                    'label' => sprintf('Yes, the %s carries on through it', $noun),
                    'consequence' => sprintf('One %s at %s, with %s inside it', $noun, self::times($including['section']), $item),
                    'stage' => null,
                    'effect' => self::effectKey($including['section']),
                    'answers' => [self::answer($owner, 'choose', (int) $including['slots'][0]), self::answer($inner, $leaveOut)],
                ],
                [
                    'key' => 'excluding',
                    'label' => sprintf('No, it’s separate from the %s', $noun),
                    'consequence' => sprintf('%s on its own, and the %s at %s', ucfirst($item), $noun, self::times($excluding['section'])),
                    'stage' => null,
                    'effect' => self::effectKey($excluding['section']),
                    'answers' => [self::answer($owner, 'choose', (int) $excluding['slots'][0]), self::answer($inner, 'choose', (int) $innerChosen['slots'][0])],
                ],
            ],
        ];
    }

    /**
     * Some drafts found nothing here.
     *
     * @param  array<string, mixed>  $dispute
     * @param  list<array<string, mixed>>  $alternatives
     * @param  list<array{id: int, title: ?string}>  $planItems
     * @return array<string, mixed>
     */
    private static function presenceFocus(array $dispute, array $alternatives, ?float $duration, array $planItems): array
    {
        $type = (string) $dispute['type'];
        $noun = self::noun($type);
        $written = ($dispute['written'] ?? false) === true;
        $proposed = self::proposedIndex($dispute, $alternatives);
        $choices = [];

        foreach (self::distinct($alternatives, $proposed) as [$index, $alternative]) {
            $section = $alternative['section'];
            $choices[] = [
                'key' => "alt{$index}",
                'label' => count($alternatives) === 1
                    ? sprintf('Yes, there was %s here', self::withArticle($noun))
                    : sprintf('Yes: %s', self::describeSection($section, $planItems)),
                'consequence' => $index === $proposed
                    ? sprintf('Keep %s at %s, as proposed', self::describeSection($section, $planItems, withTimes: false), self::times($section))
                    : sprintf('Add %s at %s', self::describeSection($section, $planItems, withTimes: false), self::times($section)),
                'stage' => null,
                'effect' => self::effectKey($section),
                'answers' => [$index === $proposed ? self::answer($dispute, 'accept') : self::answer($dispute, 'choose', (int) $alternative['slots'][0])],
            ];
        }

        $choices[] = [
            'key' => 'none',
            'label' => 'No, it was part of the item around it',
            'consequence' => $written
                ? sprintf('Remove the %s at %s from the order', $noun, self::times($dispute))
                : sprintf('Leave the %s at %s out, as proposed', $noun, self::times($dispute)),
            'stage' => null,
            'effect' => 'absent',
            'answers' => [self::answer($dispute, $written ? 'remove' : 'accept')],
        ];

        $span = self::span($dispute, $alternatives);

        return [
            'heading' => sprintf('Was there a separate %s here?', $noun),
            'prompt' => $span === null ? null : sprintf('Listen to %s–%s.', self::clock($span['start']), self::clock($span['end'])),
            'previews' => $span === null ? [] : self::spanPreviews($span['start'], $span['end'], $duration),
            'choices' => $choices,
            'correction' => ['label' => 'It was a different kind of activity', 'consequence' => 'Say what it was and set its times yourself', 'primary' => true],
        ];
    }

    /**
     * Every draft found the section; they disagree on its edges, what it is, or both.
     *
     * @param  array<string, mixed>  $dispute
     * @param  list<array<string, mixed>>  $alternatives
     * @param  list<array{id: int, title: ?string}>  $planItems
     * @return array<string, mixed>
     */
    private static function versionsFocus(array $dispute, array $alternatives, ?float $duration, array $planItems): array
    {
        $type = (string) ($dispute['type'] ?? 'unknown');
        $noun = self::noun($type);
        $differences = self::differences($alternatives);
        $edges = array_values(array_intersect(['start', 'end'], $differences));
        $identity = array_values(array_intersect(self::IDENTITY_FIELDS, $differences));
        $proposed = self::proposedIndex($dispute, $alternatives);
        $distinct = self::distinct($alternatives, $proposed);
        $written = ($dispute['written'] ?? false) === true;
        $removal = $written ? [
            'label' => sprintf('There was no separate %s here', $noun),
            'consequence' => sprintf('Remove the %s at %s from the order', $noun, self::times($dispute)),
            'answers' => [self::answer($dispute, 'remove')],
            'effect' => 'absent',
        ] : null;

        $answerFor = static fn (int $index, array $alternative): array => $index === $proposed
            ? self::answer($dispute, 'accept')
            : self::answer($dispute, 'choose', (int) $alternative['slots'][0]);

        if ($edges !== [] && $identity === [] && count($edges) === 1 && $distinct !== []) {
            return [
                ...self::edgeQuestion($dispute, $edges[0], $distinct, $proposed, $duration, $answerFor),
                'removal' => $removal,
            ];
        }

        $choices = [];
        $stageSizes = $identity !== [] && $edges !== []
            ? array_count_values(array_map(static fn (array $pair): string => self::identityLabel($pair[1]['section'], $identity, $planItems), $distinct))
            : [];
        // Ask in stages only where one answer about what it was still leaves a choice of when.
        $staged = $stageSizes !== [] && max($stageSizes) > 1;

        foreach ($distinct as [$index, $alternative]) {
            $section = $alternative['section'];
            $stage = $staged ? self::identityLabel($section, $identity, $planItems) : null;
            $label = match (true) {
                $stage !== null => self::edgeWords($section, $edges),
                $identity !== [] && $edges !== [] => self::identityLabel($section, $identity, $planItems).', '.lcfirst(self::edgeWords($section, $edges)),
                $identity !== [] => self::identityLabel($section, $identity, $planItems),
                $edges !== [] => sprintf('It starts at %s and finishes at %s', self::clock((float) $section['start_time']), self::clock((float) $section['end_time'])),
                default => ucfirst(self::describeSection($section, $planItems)),
            };

            $choices[] = [
                'key' => "alt{$index}",
                'label' => $label,
                'consequence' => ($index === $proposed ? 'Keep ' : 'Record ').self::describeSection($section, $planItems, withTimes: false).' at '.self::times($section).($index === $proposed ? ', as proposed' : ''),
                'stage' => $stage,
                'effect' => self::effectKey($section),
                'answers' => [$answerFor($index, $alternative)],
            ];
        }

        $choices = self::disambiguate($choices, $distinct);
        $span = self::span($dispute, $alternatives);
        $previews = [];

        if ($edges !== []) {
            foreach ($edges as $edge) {
                $previews = [...$previews, ...self::edgePreviews($edge, array_map(static fn (array $pair): float => (float) $pair[1]['section'][$edge.'_time'], $distinct), $duration)];
            }
        } elseif ($span !== null) {
            $previews = $identity !== [] && $span['end'] - $span['start'] > self::WHOLE_SPAN_SECONDS
                ? self::listOf(self::preview('opening', 'The opening', $span['start'], $span['start'] + self::OPENING_SECONDS, [['at' => $span['start'], 'label' => 'Starts']], $duration, 5.0))
                : self::spanPreviews($span['start'], $span['end'], $duration);
        }

        return [
            'heading' => match (true) {
                count($edges) === 2 && $identity === [] => sprintf('Where does the %s start and finish?', $noun),
                in_array('type', $identity, true) => 'What was this part of the service?',
                in_array('song_title', $identity, true) => 'Which song was sung?',
                in_array('reading_reference', $identity, true) => 'Which passage was read?',
                in_array('sermon_reference', $identity, true) => 'Which passage was preached?',
                $identity === ['oos_item_id'] => sprintf('Which planned %s was this?', $noun),
                default => sprintf('Is this %s right?', $noun),
            }.($identity !== [] && $edges !== [] ? (in_array('end', $edges, true) ? ' And where did it finish?' : ' And where did it start?') : ''),
            'prompt' => match (true) {
                $staged => 'Choose what it was first, then when it happened.',
                $identity !== [] && $edges !== [] => 'Each answer sets both what it was and when it happened.',
                default => null,
            },
            'staged' => $staged,
            'previews' => $previews,
            'choices' => $choices,
            'correction' => ['label' => 'None of these is right', 'consequence' => 'Say what is here and set its times yourself', 'primary' => false],
            'removal' => $removal,
        ];
    }

    /**
     * One disputed edge: what is heard in the stretch between the candidate edges decides it.
     *
     * @param  array<string, mixed>  $dispute
     * @param  list<array{0: int, 1: array<string, mixed>}>  $distinct
     * @param  callable(int, array<string, mixed>): array{question_id: string, kind: string, slot: int|null}  $answerFor
     * @return array<string, mixed>
     */
    private static function edgeQuestion(array $dispute, string $edge, array $distinct, ?int $proposed, ?float $duration, callable $answerFor): array
    {
        $noun = self::noun((string) $dispute['type']);
        $field = $edge.'_time';
        usort($distinct, static fn (array $a, array $b): int => (float) $a[1]['section'][$field] <=> (float) $b[1]['section'][$field]);
        $points = array_map(static fn (array $pair): float => (float) $pair[1]['section'][$field], $distinct);
        $earliest = $points[0];
        $latest = $points[count($points) - 1];
        $continuing = $dispute['type'] === ServiceSectionType::Sermon->value ? 'sermon or its closing prayer' : $noun;
        $choices = [];

        foreach ($distinct as $position => [$index, $alternative]) {
            $at = (float) $alternative['section'][$field];
            $isFirst = $position === 0;
            $isLast = $position === count($distinct) - 1;
            $suffix = $index === $proposed ? ', as proposed' : '';

            [$label, $consequence] = $edge === 'end'
                ? match (true) {
                    $isLast && count($distinct) === 2 => [sprintf('The %s continues to %s', $continuing, self::clock($at)), 'Use the later ending'.$suffix],
                    $isFirst && count($distinct) === 2 => ['The next part of the service begins', 'Use the earlier ending'.$suffix],
                    default => [sprintf('The %s finishes at %s', $noun, self::clock($at)), sprintf('Use the ending at %s', self::clock($at)).$suffix],
                }
            : match (true) {
                $isFirst && count($distinct) === 2 => [sprintf('The %s has already begun', $noun), 'Use the earlier start'.$suffix],
                $isLast && count($distinct) === 2 => [sprintf('Something else is still happening until %s', self::clock($at)), 'Use the later start'.$suffix],
                default => [sprintf('The %s starts at %s', $noun, self::clock($at)), sprintf('Use the start at %s', self::clock($at)).$suffix],
            };

            $choices[] = [
                'key' => "alt{$index}",
                'label' => $label,
                'consequence' => $consequence.' ('.self::times($alternative['section']).')',
                'stage' => null,
                'effect' => self::effectKey($alternative['section']),
                'answers' => [$answerFor($index, $alternative)],
            ];
        }

        // Later ending first, as a listener hears it: does it carry on?
        if ($edge === 'end') {
            $choices = array_reverse($choices);
        }

        return [
            'heading' => $edge === 'end' ? "Where does the {$noun} finish?" : "Where does the {$noun} start?",
            'prompt' => count($distinct) === 2
                ? ($edge === 'end'
                    ? sprintf('What do you hear after %s?', self::clock($earliest))
                    : sprintf('What do you hear before %s?', self::clock($latest)))
                : sprintf('Listen from %s to %s.', self::clock($earliest), self::clock($latest)),
            'previews' => self::edgePreviews($edge, $points, $duration),
            'choices' => $choices,
            'correction' => [
                'label' => $edge === 'end' ? "The {$noun} finishes somewhere in between" : "The {$noun} starts somewhere in between",
                'consequence' => 'Set the '.($edge === 'end' ? 'ending' : 'start').' yourself and preview it before saving',
                'primary' => true,
            ],
        ];
    }

    /**
     * Previews for one disputed edge: one stretch from just before the earliest candidate to just
     * after the latest, plus a short preview at each candidate when they are far apart.
     *
     * @param  list<float>  $points
     * @return list<array{key: string, label: string, start: float, end: float, from: float, to: float, marks: list<array{at: float, label: string}>}>
     */
    private static function edgePreviews(string $edge, array $points, ?float $duration): array
    {
        sort($points);
        $points = array_values(array_unique($points, SORT_REGULAR));
        $word = $edge === 'end' ? 'ending' : 'start';
        $marks = array_map(static fn (int $position, float $at): array => [
            'at' => $at,
            'label' => match (true) {
                count($points) === 1 => ucfirst($word),
                count($points) === 2 && $position === 0 => 'Earlier '.$word,
                count($points) === 2 => 'Later '.$word,
                default => ucfirst($word).' '.($position + 1),
            },
        ], array_keys($points), $points);
        $first = $points[0];
        $last = $points[count($points) - 1];

        $previews = [self::preview($edge, $edge === 'end' ? 'Around the ending' : 'Around the start', $first, $last, $marks, $duration)];

        if ($last - $first > self::SEPARATE_PREVIEW_SECONDS) {
            foreach ($marks as $position => $mark) {
                $previews[] = self::preview("{$edge}-{$position}", $mark['label'].' ('.self::clock($mark['at']).')', $mark['at'], $mark['at'], [$mark], $duration);
            }
        }

        return array_values(array_filter($previews));
    }

    /**
     * A whole span when it is short enough to hear, otherwise its start and its end.
     *
     * @return list<array{key: string, label: string, start: float, end: float, from: float, to: float, marks: list<array{at: float, label: string}>}>
     */
    private static function spanPreviews(float $start, float $end, ?float $duration): array
    {
        if ($end - $start <= self::WHOLE_SPAN_SECONDS) {
            return self::listOf(self::preview('whole', 'The whole stretch', $start, $end, [['at' => $start, 'label' => 'Starts'], ['at' => $end, 'label' => 'Ends']], $duration, 5.0));
        }

        return array_values(array_filter([
            self::preview('start', 'Around the start', $start, $start, [['at' => $start, 'label' => 'Starts']], $duration),
            self::preview('end', 'Around the end', $end, $end, [['at' => $end, 'label' => 'Ends']], $duration),
        ]));
    }

    /**
     * @param  array{key: string, label: string, start: float, end: float, from: float, to: float, marks: list<array{at: float, label: string}>}|null  $preview
     * @return list<array{key: string, label: string, start: float, end: float, from: float, to: float, marks: list<array{at: float, label: string}>}>
     */
    private static function listOf(?array $preview): array
    {
        return $preview === null ? [] : [$preview];
    }

    /**
     * A playable stretch: `from`–`to` is what it is about, `start`–`end` adds context either side
     * and stays within the recording.
     *
     * @param  list<array{at: float, label: string}>  $marks
     * @return array{key: string, label: string, start: float, end: float, from: float, to: float, marks: list<array{at: float, label: string}>}|null
     */
    private static function preview(string $key, string $label, float $from, float $to, array $marks, ?float $duration, float $context = self::CONTEXT_SECONDS): ?array
    {
        $start = max(0.0, $from - $context);
        $end = $to + $context;

        if ($duration !== null && $duration > 0.0) {
            $end = min($end, $duration);
        }

        if ($end <= $start) {
            return null;
        }

        return [
            'key' => $key,
            'label' => $label,
            'start' => round($start, 2),
            'end' => round($end, 2),
            'from' => round($from, 2),
            'to' => round($to, 2),
            'marks' => array_map(static fn (array $mark): array => ['at' => round($mark['at'], 2), 'label' => $mark['label']], $marks),
        ];
    }

    /**
     * The cues heard in a preview, those overlapping the disputed stretch marked.
     *
     * @param  list<array<string, mixed>>  $cues
     * @return list<array{start: float, end: float, text: string, disputed: bool}>
     */
    private static function cuesFor(array $cues, float $start, float $end, float $from, float $to): array
    {
        $within = [];

        foreach ($cues as $cue) {
            $cueStart = (float) ($cue['start'] ?? 0.0);
            $cueEnd = (float) ($cue['end'] ?? $cueStart);

            if ($cueEnd > $start && $cueStart < $end) {
                $within[] = [
                    'start' => round($cueStart, 2),
                    'end' => round($cueEnd, 2),
                    'text' => trim((string) ($cue['text'] ?? '')),
                    'disputed' => $to > $from && $cueEnd > $from && $cueStart < $to,
                ];
            }
        }

        return $within;
    }

    /**
     * Alternatives whose saved effect differs, the proposed one first among equals: two that would
     * save the same section are one choice.
     *
     * @param  list<array<string, mixed>>  $alternatives
     * @return list<array{0: int, 1: array<string, mixed>}>
     */
    private static function distinct(array $alternatives, ?int $proposed): array
    {
        $order = array_keys($alternatives);

        if ($proposed !== null) {
            usort($order, static fn (int $a, int $b): int => ($b === $proposed) <=> ($a === $proposed) ?: $a <=> $b);
        }

        $seen = [];
        $distinct = [];

        foreach ($order as $index) {
            $key = self::effectKey($alternatives[$index]['section']);

            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $distinct[$index] = [$index, $alternatives[$index]];
            }
        }

        ksort($distinct);

        return array_values($distinct);
    }

    /**
     * Two choices whose words match but whose saved sections differ get their precise times.
     *
     * @param  list<array<string, mixed>>  $choices
     * @param  list<array{0: int, 1: array<string, mixed>}>  $distinct
     * @return list<array<string, mixed>>
     */
    private static function disambiguate(array $choices, array $distinct): array
    {
        $counts = array_count_values(array_map(static fn (array $choice): string => ($choice['stage'] ?? '').'|'.$choice['label'], $choices));

        foreach ($choices as $position => $choice) {
            if ($counts[($choice['stage'] ?? '').'|'.$choice['label']] > 1) {
                $section = $distinct[$position][1]['section'];
                $choices[$position]['label'] .= sprintf(' (%s–%s)', ServiceTimestamp::format((float) $section['start_time']), ServiceTimestamp::format((float) $section['end_time']));
            }
        }

        return $choices;
    }

    /** @param  array<string, mixed>  $section */
    private static function effectKey(array $section): string
    {
        return json_encode([
            round((float) ($section['start_time'] ?? 0), 1),
            round((float) ($section['end_time'] ?? 0), 1),
            ...array_map(static fn (string $field): mixed => $section[$field] ?? null, self::IDENTITY_FIELDS),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * The index of the alternative the composed structure holds, if it holds one.
     *
     * @param  array<string, mixed>  $dispute
     * @param  list<array<string, mixed>>  $alternatives
     */
    private static function proposedIndex(array $dispute, array $alternatives): ?int
    {
        if (($dispute['written'] ?? false) !== true) {
            return null;
        }

        $supporting = array_map(intval(...), (array) ($dispute['supporting_slots'] ?? []));
        sort($supporting);

        foreach ($alternatives as $index => $alternative) {
            $slots = array_map(intval(...), (array) $alternative['slots']);
            sort($slots);

            if ($slots === $supporting) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $dispute
     * @param  list<array<string, mixed>>  $alternatives
     * @return array{start: float, end: float}|null
     */
    private static function span(array $dispute, array $alternatives): ?array
    {
        $starts = [];
        $ends = [];

        foreach ([$dispute, ...array_column($alternatives, 'section')] as $span) {
            if (is_array($span) && is_numeric($span['start_time'] ?? null) && is_numeric($span['end_time'] ?? null)) {
                $starts[] = (float) $span['start_time'];
                $ends[] = (float) $span['end_time'];
            }
        }

        return $starts === [] || $ends === [] ? null : ['start' => min($starts), 'end' => max($ends)];
    }

    /**
     * The title and passage the versions share, shown once above the choices.
     *
     * @param  list<array<string, mixed>>  $alternatives
     * @param  array<string, mixed>  $dispute
     */
    private static function subject(array $alternatives, array $dispute): ?string
    {
        $sections = array_column($alternatives, 'section');

        if ($sections === []) {
            return null;
        }

        $shared = static function (string $field) use ($sections): ?string {
            $values = array_unique(array_map(static fn (array $section): string => trim((string) ($section[$field] ?? '')), $sections));

            return count($values) === 1 && $values[0] !== '' ? $values[0] : null;
        };

        $parts = array_values(array_filter([
            ($title = $shared('title')) !== null ? '“'.$title.'”' : null,
            $shared('sermon_reference') ?? $shared('reading_reference') ?? $shared('song_title'),
        ]));

        return $parts === [] ? null : ucfirst(self::noun((string) ($dispute['type'] ?? ''))).' '.implode(' · ', $parts);
    }

    /**
     * A version's disputed edges in words.
     *
     * @param  array<string, mixed>  $section
     * @param  list<string>  $edges
     */
    private static function edgeWords(array $section, array $edges): string
    {
        return match ($edges) {
            ['start'] => 'Starting at '.self::clock((float) $section['start_time']),
            ['end'] => 'Finishing at '.self::clock((float) $section['end_time']),
            default => sprintf('From %s to %s', self::clock((float) $section['start_time']), self::clock((float) $section['end_time'])),
        };
    }

    /**
     * What a version says the section is, in the fields the versions disagree on.
     *
     * @param  array<string, mixed>  $section
     * @param  list<string>  $fields
     * @param  list<array{id: int, title: ?string}>  $planItems
     */
    private static function identityLabel(array $section, array $fields, array $planItems): string
    {
        $parts = [];

        foreach ($fields as $field) {
            $parts[] = match ($field) {
                'type' => ucfirst(self::noun((string) $section['type'])),
                'song_title' => is_string($section['song_title'] ?? null) ? '“'.$section['song_title'].'”' : 'No song named',
                'reading_reference' => is_string($section['reading_reference'] ?? null) ? (string) $section['reading_reference'] : 'No passage named',
                'sermon_reference' => is_string($section['sermon_reference'] ?? null) ? (string) $section['sermon_reference'] : 'No passage named',
                'oos_item_id' => self::planLabel($section, $planItems),
                default => '',
            };
        }

        return implode(' · ', array_filter($parts));
    }

    /**
     * @param  array<string, mixed>  $section
     * @param  list<array{id: int, title: ?string}>  $planItems
     */
    private static function planLabel(array $section, array $planItems): string
    {
        $id = $section['oos_item_id'] ?? null;

        if ($id === null) {
            return 'Not in the plan';
        }

        foreach ($planItems as $item) {
            if ((int) $item['id'] === (int) $id) {
                return 'Planned as “'.($item['title'] ?? 'untitled').'”';
            }
        }

        return 'Linked to the plan';
    }

    /**
     * @param  array<string, mixed>  $section
     * @param  list<array{id: int, title: ?string}>  $planItems
     */
    private static function describeSection(array $section, array $planItems = [], bool $withTimes = true): string
    {
        $name = null;

        foreach (['song_title', 'reading_reference', 'sermon_reference', 'title'] as $key) {
            if (is_string($section[$key] ?? null) && trim($section[$key]) !== '') {
                $name = trim($section[$key]);

                break;
            }
        }

        $label = self::withArticle(self::noun((string) ($section['type'] ?? ''))).($name === null ? '' : ' “'.$name.'”');

        if (($section['oos_item_id'] ?? null) !== null && $planItems !== []) {
            $label .= ' ('.lcfirst(self::planLabel($section, $planItems)).')';
        }

        return $withTimes ? $label.', '.self::times($section) : $label;
    }

    /**
     * @param  array<string, mixed>  $question
     * @return array{question_id: string, kind: string, slot: int|null}
     */
    private static function answer(array $question, string $kind, ?int $slot = null): array
    {
        return ['question_id' => (string) ($question['question_id'] ?? ''), 'kind' => $kind, 'slot' => $slot];
    }

    /** @param  array<string, mixed>  $span */
    private static function times(array $span): string
    {
        return self::clock((float) ($span['start_time'] ?? 0)).'–'.self::clock((float) ($span['end_time'] ?? 0));
    }

    private static function noun(string $type): string
    {
        $sectionType = ServiceSectionType::tryFrom($type);

        return match ($sectionType) {
            ServiceSectionType::BibleReading => 'Bible reading',
            ServiceSectionType::Other => 'item',
            ServiceSectionType::Notices => 'notices',
            null => $type === '' ? 'section' : str_replace('_', ' ', $type),
            default => mb_strtolower($sectionType->label()),
        };
    }

    private static function withArticle(string $noun): string
    {
        if ($noun === 'notices') {
            return 'the notices';
        }

        return (preg_match('/^[aeiou]/i', $noun) === 1 ? 'an ' : 'a ').$noun;
    }

    private static function clock(float $seconds): string
    {
        return ServiceTimestamp::format(round($seconds));
    }
}
