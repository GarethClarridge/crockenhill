<?php

declare(strict_types=1);

namespace App\Services\ChurchService\Structure;

use App\Data\ChurchServiceTranscript;
use App\Data\ServiceSermonAbsence;
use App\Data\ServiceStructure;
use App\Data\ServiceStructureSection;
use App\Enums\ServiceSectionType;
use App\Support\SectionReviewQuestions;
use InvalidArgumentException;

/**
 * Applies content-bound answers to a fresh composition, never to a previous replay's output.
 *
 * An answer is bound to the source it was given on (transcript, timeline, RMS, order of
 * service and policy — the proposal's source hash) and to the question's scope: its type
 * and span. It is matched to a dispute by that scope, not by the dispute's computed
 * identity, so it survives a change to the deterministic rules or a fresh set of draws of
 * the same recording. What it applies is the content the operator settled on, recorded as
 * a resolution when they answered, never a voter slot of some earlier draw.
 *
 * Reduced vote coverage is a fact about one set of draws, so its acceptance is bound to
 * that attempt. An answer matching two open questions, or two answers matching one, is
 * ambiguous and resolves nothing.
 */
class ServiceStructureEnsembleRulingApplier
{
    /** Share of the union two spans must overlap for an answer to carry to a dispute. */
    public const SPAN_MATCH_OVERLAP = 0.5;

    /** Seconds of contact between settled content and a neighbour that are snap noise, not a crossing. */
    public const RULING_EDGE_TOLERANCE = 1.0;

    /**
     * @param  array<string, mixed>  $proposal
     * @param  list<array<string, mixed>>  $rulings
     * @return array<string, mixed>
     */
    public function apply(array $proposal, array $rulings, ?ChurchServiceTranscript $transcript = null): array
    {
        $sourceHash = $proposal['source_hash'] ?? null;
        $sameRecording = [$sourceHash, ...array_values(array_filter((array) ($proposal['equivalent_source_hashes'] ?? []), 'is_string'))];
        $questions = $proposal['disputes'] ?? null;
        $majorityDecisions = $proposal['majority_decisions'] ?? [];

        if (! is_string($sourceHash) || ! is_array($questions) || ! is_array($majorityDecisions) || ! is_array($proposal['structure'] ?? null)) {
            throw new InvalidArgumentException('Ensemble proposal is incomplete.');
        }

        // A majority decision is answered like a question, so an operator's answer outranks the vote.
        $decidedFrom = count($questions);
        $disputes = [...array_values($questions), ...array_values($majorityDecisions)];

        $structure = ServiceStructure::fromArray($proposal['structure']);
        $sections = $structure->sections;
        $sermonAbsence = $structure->sermonAbsence;
        $attemptId = $proposal['attempt_id'] ?? null;
        $remaining = [];
        $remainingDecisions = [];
        $applied = [];
        $stale = [];
        $conflicting = [];
        $byKey = [];
        $rulingKeyByUnit = [];

        foreach ($rulings as $ruling) {
            $key = $ruling['ruling_key'] ?? null;

            if (! is_string($key) || ! is_array($ruling['scope'] ?? null) || ! in_array($ruling['source_hash'] ?? null, $sameRecording, true)
                || self::namesChangedItem($ruling, $proposal)) {
                $stale[] = $ruling;

                continue;
            }

            $unit = $key.'|'.self::scopeSignature($ruling['scope']);
            $byKey[$unit][] = $ruling;
            $rulingKeyByUnit[$unit] = $key;
        }

        $current = [];

        foreach ($byKey as $key => $answers) {
            $lastRevision = max(array_map(static fn (array $answer): int => (int) ($answer['revision'] ?? 0), $answers));
            $latest = array_values(array_filter($answers, static fn (array $answer): bool => (int) ($answer['revision'] ?? 0) === $lastRevision));

            if (count($latest) !== 1) {
                array_push($conflicting, ...$latest);

                continue;
            }

            $current[$key] = $latest[0];
        }

        $scores = [];
        $alreadyAbsent = [];

        foreach ($disputes as $disputeIndex => $dispute) {
            foreach ($byKey as $key => $answers) {
                if ($this->removedInnerIsAlreadyAbsent($answers[0], $dispute, $sections, $current)) {
                    $alreadyAbsent[$key] = true;

                    continue;
                }

                $score = $this->matchScore($answers[0]['scope'], $dispute, $attemptId);

                if ($score !== null) {
                    $scores[$key][$disputeIndex] = $score;
                }
            }
        }

        $pairs = $this->closestFitPairs($scores);
        $disputesByKey = $scores;

        foreach (array_keys($scores) as $key) {
            if (! isset($pairs[$key]) && isset($current[$key]) && ! $this->isSuperseded($key, $pairs, $current, $rulingKeyByUnit)) {
                $conflicting[] = $current[$key];
            }
        }

        $keyByDispute = array_flip($pairs);
        $reopened = [];
        $settled = [];
        [$resolutions, $honoured] = $this->reconcileNestedClaims($current, $alreadyAbsent);

        foreach ($this->overlappingClaims($current, $alreadyAbsent, $resolutions, $honoured) as $key) {
            $conflicting[] = $current[$key];

            // An answer with no question to pair with reopens its own, keyed so a fresh answer
            // revises it rather than adding a third claim.
            if (! isset($disputesByKey[$key])) {
                $reopened[] = [
                    ...(is_array($current[$key]['question'] ?? null) ? $current[$key]['question'] : ['question_id' => $rulingKeyByUnit[$key], ...$current[$key]['scope']]),
                    'ruling_key' => $rulingKeyByUnit[$key],
                ];
            }

            unset($current[$key]);
        }

        foreach ($disputes as $disputeIndex => $dispute) {
            $key = $keyByDispute[$disputeIndex] ?? null;
            $answer = $key !== null ? ($current[$key] ?? null) : null;

            if ($answer === null) {
                $unanswered = $key === null ? $dispute : [...$dispute, 'ruling_key' => $rulingKeyByUnit[$key]];

                if ($disputeIndex >= $decidedFrom) {
                    $remainingDecisions[] = $unanswered;

                    continue;
                }

                $remaining[] = $unanswered;

                continue;
            }

            $kind = $answer['kind'] ?? null;
            $type = $dispute['type'] ?? null;

            if ($kind === 'defer') {
                $remaining[] = [...$dispute, 'deferred' => true, 'ruling_key' => $rulingKeyByUnit[$key]];

                continue;
            }

            if ($type === 'degraded_coverage') {
                if ($kind !== 'accept') {
                    throw new InvalidArgumentException('Reduced vote coverage requires an explicit acceptance or deferral.');
                }

                $applied[] = $answer;

                continue;
            }

            if ($type === 'sermon_absence') {
                if ($kind !== 'absent' || ! is_string($answer['explanation'] ?? null)
                    || trim($answer['explanation']) === '') {
                    throw new InvalidArgumentException('Sermon absence requires an explicit explanation.');
                }

                $sermonAbsence = new ServiceSermonAbsence(null, trim($answer['explanation']));
                $applied[] = $answer;

                continue;
            }

            if (! in_array($kind, ['accept', 'choose', 'remove', 'correct'], true)) {
                throw new InvalidArgumentException('Unsupported ensemble answer.');
            }

            if (isset($honoured[$key])) {
                $applied[] = $answer;

                continue;
            }

            $resolution = $resolutions[$key] ?? $answer['resolution'] ?? null;

            if (! is_array($resolution)) {
                throw new InvalidArgumentException('An ensemble answer has no recorded resolution.');
            }

            $sections = $this->settle($sections, $this->targetIndex($sections, $dispute, $resolution), $resolution, $settled);
            array_push($settled, ...(($resolution['absent'] ?? false) === true ? [] : $this->resolvedSections($resolution)));
            $applied[] = $answer;

            if ($kind === 'accept' && ($dispute['written'] ?? false) !== true && is_string($type)
                && is_numeric($dispute['start_time'] ?? null) && is_numeric($dispute['end_time'] ?? null)) {
                $sections = $this->settleInterruption($sections, $type, (float) $dispute['start_time'], (float) $dispute['end_time']);
            }
        }

        foreach ($current as $key => $answer) {
            if (isset($disputesByKey[$key])) {
                continue;
            }

            if (isset($alreadyAbsent[$key])) {
                $stale[] = $answer;

                continue;
            }

            if (isset($honoured[$key])) {
                $applied[] = $answer;

                continue;
            }

            // No question to pair with: the fresh draws agreed. Agreement is still a vote, so an
            // answer on this source that the output contradicts decides the section it names.
            $target = $this->scopeTarget($sections, $answer);
            $settling = isset($resolutions[$key]) ? [...$answer, 'resolution' => $resolutions[$key]] : $answer;

            if ($this->contradicted($sections, $target, $settling)) {
                $sections = $this->settle($sections, $target, $settling['resolution'], $settled);
                array_push($settled, ...(($settling['resolution']['absent'] ?? false) === true ? [] : $this->resolvedSections($settling['resolution'])));
                $applied[] = $answer;

                continue;
            }

            $stale[] = $answer;
        }

        array_push($remaining, ...array_map(
            static fn (array $question): array => [...$question, 'conflicting_rulings' => true],
            $reopened,
        ));

        $hasUnresolved = $transcript === null
            ? $remaining !== []
            : array_any($remaining, static fn (array $question): bool => ($question['check'] ?? null) !== TranscriptCueBoundaries::CHECK);
        $degraded = ($proposal['degraded'] ?? false) === true;
        $degradedReviewed = $degraded && ! in_array('degraded_coverage', array_column($remaining, 'type'), true);
        $sections = array_map(static function (ServiceStructureSection $section) use ($hasUnresolved, $degraded, $degradedReviewed): ServiceStructureSection {
            $flags = $hasUnresolved
                ? $section->reviewFlags
                : array_values(array_diff($section->reviewFlags, self::ensembleFlags()));

            if ($degraded && ! $degradedReviewed) {
                $flags[] = ServiceStructureValidator::FLAG_ENSEMBLE_DEGRADED;
            }

            return $section->withoutReviewFlags()->withReviewFlags($flags);
        }, $sections);
        $sections = app(ServiceStructureEnsembleComposer::class)->flagMissingPreachedReading($sections);

        $chapterMarkers = array_map(static fn (ServiceStructureSection $section): array => [
            'title' => $section->title ?? $section->type->label(),
            'start_time' => $section->startTime,
            'end_time' => $section->endTime,
        ], $sections);
        $corrected = ServiceStructure::fromSections(
            $sections,
            $structure->notes,
            $structure->model,
            $structure->summary,
            $structure->notices,
            $chapterMarkers,
            $sermonAbsence,
        );

        if ($transcript !== null) {
            $boundaries = app(TranscriptCueBoundaries::class);
            $final = $boundaries->finish($boundaries->apply($corrected, $transcript), $transcript);
            $corrected = $final['structure'];
            $remaining = [...array_values(array_filter($remaining, static fn (array $question): bool => ($question['check'] ?? null) !== TranscriptCueBoundaries::CHECK)), ...$final['questions']];
        }

        $corrected = OutputEdgeReview::apply($corrected, $remaining);

        return [
            ...$proposal,
            'structure' => $corrected->toArray(),
            'disputes' => $remaining,
            'majority_decisions' => $remainingDecisions,
            'degraded_reviewed' => $degradedReviewed,
            'applied_rulings' => $applied,
            'stale_rulings' => $stale,
            'conflicting_rulings' => array_values(array_unique($conflicting, SORT_REGULAR)),
            'before_rulings' => $proposal['structure'],
        ];
    }

    /**
     * The note a sermon carries once an answer has settled the interruption it was merged across.
     */
    public static function interruptionSettledNote(string $type, float $start, float $end): string
    {
        return sprintf('Interruption settled by the operator: the %s at %.1f–%.1fs is part of this sermon.', str_replace('_', ' ', $type), $start, $end);
    }

    /**
     * An answer leaving out an item the drafts disagreed on, inside a sermon merged across it,
     * says that merge was right (949, canary 12: "is the intro and reading part of the sermon or
     * not?"). It settles the one interruption the merge recorded there; the sermon's interruption
     * flag goes only once every interruption it recorded is settled, so an answer about one
     * reading never clears the doubt about another. A merge that recorded none settles nothing.
     *
     * @param  list<ServiceStructureSection>  $sections
     * @return list<ServiceStructureSection>
     */
    private function settleInterruption(array $sections, string $type, float $start, float $end): array
    {
        foreach ($sections as $index => $section) {
            if ($section->type !== ServiceSectionType::Sermon
                || ! in_array(ServiceStructureValidator::FLAG_SERMON_INTERRUPTION_MERGED, $section->reviewFlags, true)) {
                continue;
            }

            $occurrences = SilenceSnapService::mergedInterruptions($section->notes);
            // The answer must be about the occurrence itself, covering most of it, not a moment
            // inside it (Codex review); and mostly about it, not a stretch it is a part of.
            $answered = array_values(array_filter($occurrences, static fn (array $occurrence): bool => $occurrence[0] === $type
                && min($occurrence[2], $end) - max($occurrence[1], $start) >= self::SPAN_MATCH_OVERLAP * max($occurrence[2] - $occurrence[1], $end - $start)));

            if (count($answered) !== 1) {
                continue;
            }

            $settledNote = self::interruptionSettledNote($type, $answered[0][1], $answered[0][2]);
            $notes = array_values(array_unique([...$section->notes, $settledNote]));
            $unsettled = array_filter($occurrences, static fn (array $occurrence): bool => ! SilenceSnapService::isSettled($occurrence, $notes));
            $flags = $unsettled === [] ? array_values(array_diff($section->reviewFlags, [ServiceStructureValidator::FLAG_SERMON_INTERRUPTION_MERGED])) : $section->reviewFlags;

            $sections[$index] = $section->withoutReviewFlags()->withReviewFlags($flags, array_values(array_diff([$settledNote], $section->notes)));
        }

        return $sections;
    }

    /**
     * Gives the operator's settled content the time it claims.
     *
     * A version the operator chose often came from a minority draft that divided the passage
     * differently from the majority, so the composed neighbours can cross it: a prayer the
     * chosen talk includes, a welcome wrapped around the chosen reading, a notice that runs
     * into the chosen talk. The answer outranks the composition there, so a neighbour the
     * content wholly covers is absorbed, one that contains it is split around it and one that
     * crosses an edge is trimmed back to that edge. Contact within a snap is left alone.
     *
     * @param  list<ServiceStructureSection>  $sections
     * @param  list<ServiceStructureSection>  $replacements
     * @param  list<ServiceStructureSection>  $settled
     * @return list<ServiceStructureSection>
     */
    private function makeRoomFor(array $sections, array $replacements, array $settled): array
    {
        $note = 'Adjusted around an operator ruling.';
        $kept = [];

        foreach ($sections as $section) {
            // Another answer settled this content: the seam the two share stays in both clips
            // (operator, 2026-10-14), and gross overlap between answers never reaches here.
            if (array_any($settled, static fn (ServiceStructureSection $answered): bool => $answered->type === $section->type
                && abs($answered->startTime - $section->startTime) <= self::RULING_EDGE_TOLERANCE
                && abs($answered->endTime - $section->endTime) <= self::RULING_EDGE_TOLERANCE)) {
                $kept[] = $section;

                continue;
            }

            $pieces = [$section];

            foreach ($replacements as $claim) {
                $next = [];

                foreach ($pieces as $piece) {
                    $overlap = min($piece->endTime, $claim->endTime) - max($piece->startTime, $claim->startTime);

                    if ($overlap <= self::RULING_EDGE_TOLERANCE) {
                        $next[] = $piece;

                        continue;
                    }

                    if ($piece->startTime < $claim->startTime - self::RULING_EDGE_TOLERANCE) {
                        $next[] = $piece->withTimes($piece->startTime, $claim->startTime, [$note]);
                    }

                    if ($piece->endTime > $claim->endTime + self::RULING_EDGE_TOLERANCE) {
                        $next[] = $piece->withTimes($claim->endTime, $piece->endTime, [$note]);
                    }
                }

                $pieces = $next;
            }

            array_push($kept, ...$pieces);
        }

        return $kept;
    }

    /**
     * Answers whose settled content claims the same time differently: one lies mostly inside
     * another, by the validator's measure of gross overlap, and no rule reconciled them. Which
     * item the time belongs to is then an operator decision, so neither applies and the
     * questions stay open. A seam two answers share is not a clash: a stretch can end one
     * item and begin the next (operator, 2026-10-14), so both keep their edges and neither
     * trims the other. The same section settled twice is agreement.
     *
     * @param  array<string, array<string, mixed>>  $current
     * @param  array<string, true>  $alreadyAbsent
     * @param  array<string, array<string, mixed>>  $resolutions
     * @param  array<string, true>  $honoured
     * @return list<string>
     */
    private function overlappingClaims(array $current, array $alreadyAbsent, array $resolutions, array $honoured): array
    {
        $claims = array_diff_key($this->claims($current, $alreadyAbsent, $resolutions), $honoured);
        $overlapping = [];

        foreach ($claims as $key => $sections) {
            foreach ($claims as $otherKey => $otherSections) {
                if ($key !== $otherKey && array_any($sections, fn (ServiceStructureSection $section): bool => array_any($otherSections,
                    static fn (ServiceStructureSection $other): bool => ServiceStructureValidator::sharesGrossly($section, $other)
                        && ! ($section->type === $other->type
                            && abs($section->startTime - $other->startTime) <= self::RULING_EDGE_TOLERANCE
                            && abs($section->endTime - $other->endTime) <= self::RULING_EDGE_TOLERANCE)))) {
                    $overlapping[] = $key;

                    break;
                }
            }
        }

        return $overlapping;
    }

    /**
     * Settles the gross overlaps between answers that the operator's own rules already decide,
     * so only the overlaps no rule decides stay open as a clash. Answers taken one at a time can
     * each be right yet claim the same time, and two shapes of that are not a question:
     *
     * - One answer's item lies wholly inside a section of another type that a second answer
     *   settled (full pass 1027, 987, 1363). The sermon rule takes the earliest start "unless
     *   the extra is an item of its own" (operator, 2026-10-11), and the inner answer says it
     *   is, so the containing section keeps the side of the item its own question was about.
     * - One reading lies wholly inside a longer reading another answer settled (1285, 1305,
     *   1269). Both are true: the inner answer says the passage is a reading and the whole
     *   reading includes it, so the whole one honours it and the inner answer settles nothing.
     *
     * All the items inside a section are taken out of it together, from the last to the first, so
     * the outcome follows neither which answer came first nor the answers' keys, which are random.
     *
     * @param  array<string, array<string, mixed>>  $current
     * @param  array<string, true>  $alreadyAbsent
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, true>} Reconciled resolutions by key, and the answers another answer honours
     */
    private function reconcileNestedClaims(array $current, array $alreadyAbsent): array
    {
        $claims = $this->claims($current, $alreadyAbsent, []);
        $honoured = [];

        foreach ($claims as $key => $inner) {
            foreach ($claims as $outerKey => $outer) {
                if ($key !== $outerKey && ! isset($honoured[$outerKey])
                    && array_all($inner, fn (ServiceStructureSection $section): bool => array_any($outer,
                        fn (ServiceStructureSection $whole): bool => $whole->type === $section->type
                            && $this->strictlyWraps($whole, $section->startTime, $section->endTime)))) {
                    $honoured[$key] = true;

                    break;
                }
            }
        }

        $claims = array_diff_key($claims, $honoured);
        $changed = [];
        $resumed = [];

        foreach ($claims as $outerKey => $outer) {
            foreach ($outer as $index => $section) {
                foreach (array_reverse($this->spansInside($section, array_diff_key($claims, [$outerKey => true]))) as [$start, $end]) {
                    $side = $this->sideHoldingScope($section, $start, $end, $current[$outerKey]['scope'] ?? []);

                    if ($side === null) {
                        break;
                    }

                    $keepsStart = abs($side[0] - $section->startTime) <= self::RULING_EDGE_TOLERANCE;

                    // The sermon-start rule decides where a sermon begins, never that it ends at an
                    // item inside it: 1148's preacher carried on for four minutes after Revelation 5.
                    // The part after the item stays a sermon part, which the join makes a continuation.
                    if ($section->type === ServiceSectionType::Sermon && $keepsStart && $section->endTime - $end > self::RULING_EDGE_TOLERANCE) {
                        $resumed[$outerKey][] = $section->withTimes($end, $section->endTime, ['The sermon resumes after an item of its own inside it.']);
                    }

                    $section = $section->withTimes($side[0], $side[1], ['Adjusted around an operator ruling.']);
                    $changed[$outerKey][$index] = $section;

                    if (! $keepsStart) {
                        break;
                    }
                }
            }
        }

        foreach ($changed as $key => $sections) {
            $claims[$key] = [...array_replace($claims[$key], $sections), ...($resumed[$key] ?? [])];
        }

        $resolutions = [];

        foreach (array_keys($changed) as $key) {
            $resolutions[$key] = [
                ...$current[$key]['resolution'],
                'sections' => array_map(static fn (ServiceStructureSection $section): array => $section->toArray(), $claims[$key]),
            ];
        }

        return [$resolutions, $honoured];
    }

    /**
     * The settled sections of each content-deciding answer, as reconciled where a rule did so.
     *
     * @param  array<string, array<string, mixed>>  $current
     * @param  array<string, true>  $alreadyAbsent
     * @param  array<string, array<string, mixed>>  $resolutions
     * @return array<string, list<ServiceStructureSection>>
     */
    private function claims(array $current, array $alreadyAbsent, array $resolutions): array
    {
        $claims = [];

        foreach ($current as $key => $answer) {
            if (! isset($alreadyAbsent[$key]) && in_array($answer['kind'] ?? null, ['accept', 'choose', 'correct'], true)
                && is_array($answer['resolution']['sections'] ?? null)) {
                $claims[$key] = $this->resolvedSections($resolutions[$key] ?? $answer['resolution']);
            }
        }

        return array_filter($claims, static fn (array $sections): bool => $sections !== []);
    }

    /**
     * The stretches of a section that other answers settled as items of another type, in time order.
     * Items that touch or overlap are one stretch, since nothing of the section is left between them.
     *
     * @param  array<string, list<ServiceStructureSection>>  $others
     * @return list<array{0: float, 1: float}>
     */
    private function spansInside(ServiceStructureSection $section, array $others): array
    {
        $inside = [];

        foreach ($others as $items) {
            if ($items === []) {
                continue;
            }

            $start = min(array_map(static fn (ServiceStructureSection $item): float => $item->startTime, $items));
            $end = max(array_map(static fn (ServiceStructureSection $item): float => $item->endTime, $items));

            if ($this->strictlyWraps($section, $start, $end)
                && ! array_any($items, static fn (ServiceStructureSection $item): bool => $item->type === $section->type)) {
                $inside[] = [$start, $end];
            }
        }

        sort($inside);
        $spans = [];

        foreach ($inside as [$start, $end]) {
            $last = array_key_last($spans);

            if ($last !== null && $start - $spans[$last][1] <= self::RULING_EDGE_TOLERANCE) {
                $spans[$last][1] = max($spans[$last][1], $end);
            } else {
                $spans[] = [$start, $end];
            }
        }

        return $spans;
    }

    /** Whether a section holds the span inside it and is longer than it by more than a snap. */
    private function strictlyWraps(ServiceStructureSection $section, float $start, float $end): bool
    {
        return $section->startTime <= $start + self::RULING_EDGE_TOLERANCE
            && $section->endTime >= $end - self::RULING_EDGE_TOLERANCE
            && ($start - $section->startTime > self::RULING_EDGE_TOLERANCE || $section->endTime - $end > self::RULING_EDGE_TOLERANCE);
    }

    /**
     * The part of a section before or after an item inside it that its own question was about:
     * the side its scope overlaps most, the longer side on a tie, or null when neither side is
     * longer than a snap.
     *
     * @param  array<string, mixed>  $scope
     * @return array{0: float, 1: float}|null
     */
    private function sideHoldingScope(ServiceStructureSection $section, float $start, float $end, array $scope): ?array
    {
        $sides = array_values(array_filter(
            [[$section->startTime, $start], [$end, $section->endTime]],
            static fn (array $side): bool => $side[1] - $side[0] > self::RULING_EDGE_TOLERANCE,
        ));

        if ($sides === []) {
            return null;
        }

        $fit = static fn (array $side): array => [
            is_numeric($scope['start_time'] ?? null) && is_numeric($scope['end_time'] ?? null)
                ? max(0.0, min($side[1], (float) $scope['end_time']) - max($side[0], (float) $scope['start_time']))
                : 0.0,
            $side[1] - $side[0],
        ];
        usort($sides, static fn (array $left, array $right): int => $fit($right) <=> $fit($left));

        return $sides[0];
    }

    /**
     * Writes the operator's settled content in place of the target section.
     *
     * @param  list<ServiceStructureSection>  $sections
     * @param  array<string, mixed>  $resolution
     * @param  list<ServiceStructureSection>  $settled  Content earlier answers settled, which this one never trims
     * @return list<ServiceStructureSection>
     */
    private function settle(array $sections, ?int $target, array $resolution, array $settled): array
    {
        if (($resolution['absent'] ?? false) === true) {
            if ($target !== null) {
                array_splice($sections, $target, 1);
            }

            return $sections;
        }

        // An answer decides the section, not the vote: a flag the drafts decide by majority
        // comes from the composed section, never from the answered draft's own copy.
        $replacements = array_map(
            static fn (ServiceStructureSection $section): ServiceStructureSection => $section->withoutReviewFlags()
                ->withReviewFlags(array_values(array_diff($section->reviewFlags, self::majorityFlags()))),
            $this->resolvedSections($resolution),
        );

        if ($target !== null) {
            $preservedFlags = array_values(array_diff($sections[$target]->reviewFlags, self::ensembleFlags()));
            // A preserved speech question is only answerable with its interval.
            $preservedNotes = array_values(array_filter($sections[$target]->notes, ServiceStructureEnsembleComposer::isIntervalQuestionNote(...)));
            $replacements = array_map(
                static fn (ServiceStructureSection $section): ServiceStructureSection => $section->withReviewFlags(
                    $preservedFlags,
                    array_values(array_diff($preservedNotes, $section->notes)),
                ),
                $replacements,
            );
            array_splice($sections, $target, 1);
        }

        return [...$this->makeRoomFor($sections, $replacements, $settled), ...$replacements];
    }

    /**
     * The section an unpaired answer is about: the closest fit of its type to its scope, by
     * the same share of the union that pairs an answer with a question.
     *
     * @param  list<ServiceStructureSection>  $sections
     * @param  array<string, mixed>  $answer
     */
    private function scopeTarget(array $sections, array $answer): ?int
    {
        $best = null;
        $bestScore = 0.0;

        foreach ($sections as $index => $section) {
            $score = $this->matchScore($answer['scope'], [
                'type' => $section->type->value, 'start_time' => $section->startTime, 'end_time' => $section->endTime,
            ], null);

            if ($score !== null && $score > $bestScore) {
                $best = $index;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * Whether the output disagrees with what a content-deciding answer settled: the removed
     * section is present, or a settled section is missing at its edges.
     *
     * @param  list<ServiceStructureSection>  $sections
     * @param  array<string, mixed>  $answer
     */
    private function contradicted(array $sections, ?int $target, array $answer): bool
    {
        $resolution = $answer['resolution'] ?? null;

        if (! in_array($answer['kind'] ?? null, ['accept', 'choose', 'remove', 'correct'], true)
            || ! is_array($resolution) || ! is_numeric($answer['scope']['start_time'] ?? null)) {
            return false;
        }

        if (($resolution['absent'] ?? false) === true) {
            return $target !== null && self::coincides($sections[$target], $answer['scope']);
        }

        // A settled passage is content too: reading selection follows it, so the same times with
        // another reference disagree with the answer as much as moved edges do.
        return array_any($this->resolvedSections($resolution), static fn (ServiceStructureSection $settled): bool => ! array_any($sections,
            static fn (ServiceStructureSection $section): bool => $section->type === $settled->type
                && abs($section->startTime - $settled->startTime) <= self::RULING_EDGE_TOLERANCE
                && abs($section->endTime - $settled->endTime) <= self::RULING_EDGE_TOLERANCE
                && ($settled->readingReference === null || $section->readingReference === $settled->readingReference)
                && ($settled->sermonReference === null || $section->sermonReference === $settled->sermonReference)));
    }

    /**
     * Whether a section is the one an answer's span names: each covers most of the other. An answer
     * that a section was absent says nothing about a larger section that merely overlaps it (964: a
     * separate 1746-1819 s reading answered absent removed the agreed reading from 1684 s).
     *
     * @param  array<string, mixed>  $scope
     */
    private static function coincides(ServiceStructureSection $section, array $scope): bool
    {
        $start = (float) ($scope['start_time'] ?? 0);
        $end = (float) ($scope['end_time'] ?? 0);
        $overlap = min($end, $section->endTime) - max($start, $section->startTime);

        return $overlap > 0
            && $overlap >= 0.8 * ($section->endTime - $section->startTime)
            && $overlap >= 0.8 * ($end - $start);
    }

    /**
     * The section an answer replaces. A question about the composed section names it; one
     * about a version the composition did not write still replaces the composed section of
     * its type that it mostly covers (1042: choosing a song that starts 3s later than the
     * composed one), rather than being inserted beside it and leaving a sliver of the same
     * item. An answer that leaves the version out replaces nothing it did not ask about.
     *
     * @param  list<ServiceStructureSection>  $sections
     * @param  array<string, mixed>  $dispute
     * @param  array<string, mixed>  $resolution
     */
    private function targetIndex(array $sections, array $dispute, array $resolution): ?int
    {
        if (($dispute['written'] ?? false) !== true && ($resolution['absent'] ?? false) === true) {
            return null;
        }

        return self::sectionFor($sections, $dispute);
    }

    /**
     * The section a question is about: the one at its times or, once a later rule has moved
     * an edge (cue boundaries, song speech edges), the section of its type that overlaps it
     * by at least half their union, closest first. Two equally close sections, or none,
     * name nothing.
     *
     * @param  list<ServiceStructureSection>  $sections
     * @param  array<string, mixed>  $dispute
     */
    public static function sectionFor(array $sections, array $dispute): ?int
    {
        $type = $dispute['type'] ?? null;
        $start = $dispute['start_time'] ?? null;
        $end = $dispute['end_time'] ?? null;

        if (! is_numeric($start) || ! is_numeric($end)) {
            return null;
        }

        $scores = [];

        foreach ($sections as $index => $section) {
            if ($section->type->value !== $type) {
                continue;
            }

            if ($section->startTime === (float) $start && $section->endTime === (float) $end) {
                return $index;
            }

            $overlap = min($section->endTime, (float) $end) - max($section->startTime, (float) $start);
            $union = max($section->endTime, (float) $end) - min($section->startTime, (float) $start);

            if ($overlap > 0 && $union > 0 && $overlap / $union >= self::SPAN_MATCH_OVERLAP) {
                $scores[$index] = $overlap / $union;
            }
        }

        if ($scores === []) {
            return null;
        }

        arsort($scores);
        $best = array_key_first($scores);

        return count(array_keys($scores, $scores[$best], true)) === 1 ? $best : null;
    }

    /**
     * The order-of-service items an input holds, by id, as an answer leans on them.
     *
     * @param  array<string, mixed>  $input  an ensemble input, as stored
     * @return array<int, array{type: mixed, title: mixed, song_id: mixed}>
     */
    public static function itemsOf(array $input): array
    {
        $items = [];

        foreach ((array) ($input['oos_items'] ?? []) as $item) {
            if (is_array($item) && is_int($item['id'] ?? null)) {
                $items[$item['id']] = ['type' => $item['type'] ?? null, 'title' => $item['title'] ?? null, 'song_id' => $item['song_id'] ?? null];
            }
        }

        return $items;
    }

    /**
     * Whether an answer names an order-of-service item that is gone or no longer the item it was
     * given on. The recording fingerprint does not hash the order of service, so an item can keep
     * its id and become another hymn (Codex review, 2026-12-06). A moved position does not matter.
     * An answer whose items cannot be recovered cannot be checked, so its question opens again.
     *
     * @param  array<string, mixed>  $ruling
     * @param  array<string, mixed>  $proposal
     */
    private static function namesChangedItem(array $ruling, array $proposal): bool
    {
        $current = $proposal['oos_items_by_id'] ?? null;

        if (! is_array($current)) {
            return false;
        }

        $named = [];
        foreach ((array) ($ruling['resolution']['sections'] ?? []) as $section) {
            $id = is_array($section) ? ($section['oos_item_id'] ?? null) : null;
            if (is_numeric($id)) {
                $named[] = (int) $id;
            }
        }

        if ($named === []) {
            return false;
        }

        $then = $ruling['referenced_items'] ?? ($proposal['items_by_source_hash'][(string) ($ruling['source_hash'] ?? '')] ?? null);

        if (! is_array($then)) {
            return true;
        }

        foreach ($named as $id) {
            $was = $then[$id] ?? null;
            $now = $current[$id] ?? null;

            if (! is_array($was) || ! is_array($now) || ! self::sameItem($was, $now)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $was
     * @param  array<string, mixed>  $now
     */
    private static function sameItem(array $was, array $now): bool
    {
        if (($was['song_id'] ?? null) !== null || ($now['song_id'] ?? null) !== null) {
            return is_numeric($was['song_id'] ?? null) && is_numeric($now['song_id'] ?? null) && (int) $was['song_id'] === (int) $now['song_id'];
        }

        $normal = static fn (mixed $text): string => (string) preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $text)));

        return $normal($was['type'] ?? '') === $normal($now['type'] ?? '') && $normal($was['title'] ?? '') === $normal($now['title'] ?? '');
    }

    /**
     * The scope an answer to this dispute is bound to: what kind of question it was and,
     * where it has one, the span it asked about.
     *
     * @param  array<string, mixed>  $dispute
     * @return array{type: string, start_time: float|null, end_time: float|null, attempt_id?: string}
     */
    public static function scopeFor(array $dispute, ?string $attemptId): array
    {
        $scope = [
            'type' => (string) ($dispute['type'] ?? ''),
            'start_time' => is_numeric($dispute['start_time'] ?? null) ? (float) $dispute['start_time'] : null,
            'end_time' => is_numeric($dispute['end_time'] ?? null) ? (float) $dispute['end_time'] : null,
        ];

        if ($scope['type'] === 'degraded_coverage' && $attemptId !== null) {
            $scope['attempt_id'] = $attemptId;
        }

        return $scope;
    }

    /** @return list<string> */
    public static function ensembleFlags(): array
    {
        return [
            ServiceStructureValidator::FLAG_ENSEMBLE_DISAGREES,
            ServiceStructureValidator::FLAG_ENSEMBLE_DEGRADED,
            SectionReviewQuestions::ENSEMBLE_START_UNCONFIRMED,
            SectionReviewQuestions::ENSEMBLE_END_UNCONFIRMED,
        ];
    }

    /**
     * Flags the composer keeps only when most supporting drafts carry them, so an answer
     * that chose one draft's section must not bring that draft's copy back.
     *
     * @return list<string>
     */
    public static function majorityFlags(): array
    {
        return [ServiceStructureValidator::FLAG_SERMON_INTERRUPTION_MERGED];
    }

    /**
     * Whether a later revision under the same key, about the question's drifted span, has
     * already been paired: the earlier answer was replaced, not contradicted.
     *
     * @param  array<string, int>  $pairs
     * @param  array<string, array<string, mixed>>  $current
     * @param  array<string, string>  $rulingKeyByUnit
     */
    private function isSuperseded(string $unit, array $pairs, array $current, array $rulingKeyByUnit): bool
    {
        $revision = (int) ($current[$unit]['revision'] ?? 0);

        foreach (array_keys($pairs) as $paired) {
            if ($rulingKeyByUnit[$paired] === $rulingKeyByUnit[$unit]
                && (int) ($current[$paired]['revision'] ?? 0) > $revision) {
                return true;
            }
        }

        return false;
    }

    /**
     * Revisions replace one another only when they answer the same scope. A later answer
     * filed under the same key about a different span (a part of the passage the first
     * answer covered as a whole) is a separate answer, not a revision of the first.
     *
     * @param  array<string, mixed>  $scope
     */
    private static function scopeSignature(array $scope): string
    {
        $time = static fn (mixed $value): ?string => is_numeric($value) ? number_format((float) $value, 3, '.', '') : null;

        return (string) json_encode([
            $scope['type'] ?? null,
            $time($scope['start_time'] ?? null),
            $time($scope['end_time'] ?? null),
            $scope['attempt_id'] ?? null,
        ]);
    }

    /**
     * How closely an answer's scope fits a dispute: the share of their union the two spans
     * overlap, 1.0 for a question with no span, or null when the answer cannot carry to it.
     *
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $dispute
     */
    private function matchScore(array $scope, array $dispute, mixed $attemptId): ?float
    {
        if (($scope['type'] ?? null) !== ($dispute['type'] ?? null)) {
            return null;
        }

        if (($scope['type'] ?? null) === 'degraded_coverage') {
            return is_string($attemptId) && ($scope['attempt_id'] ?? null) === $attemptId ? 1.0 : null;
        }

        $current = self::scopeFor($dispute, null);

        if ($scope['start_time'] === null || $current['start_time'] === null) {
            return $scope['start_time'] === null && $current['start_time'] === null ? 1.0 : null;
        }

        $overlap = min((float) $scope['end_time'], (float) $current['end_time'])
            - max((float) $scope['start_time'], (float) $current['start_time']);
        $union = max((float) $scope['end_time'], (float) $current['end_time'])
            - min((float) $scope['start_time'], (float) $current['start_time']);

        if ($overlap <= 0 || $union <= 0 || $overlap / $union < self::SPAN_MATCH_OVERLAP) {
            return null;
        }

        return $overlap / $union;
    }

    /**
     * A rejected standalone inner item cannot remove its containing talk when no
     * standalone section remains. Equal-scope contradictory answers still compete.
     *
     * @param  array<string, mixed>  $answer
     * @param  array<string, mixed>  $dispute
     * @param  list<ServiceStructureSection>  $sections
     * @param  array<string, array<string, mixed>>  $current
     */
    private function removedInnerIsAlreadyAbsent(array $answer, array $dispute, array $sections, array $current): bool
    {
        $scope = $answer['scope'] ?? null;
        if (($answer['kind'] ?? null) !== 'remove' || ! is_array($scope)
            || ($answer['resolution']['absent'] ?? false) !== true
            || ($scope['type'] ?? null) !== ($dispute['type'] ?? null)
            || ! is_numeric($scope['start_time'] ?? null) || ! is_numeric($scope['end_time'] ?? null)
            || ! is_numeric($dispute['start_time'] ?? null) || ! is_numeric($dispute['end_time'] ?? null)) {
            return false;
        }
        $start = (float) $scope['start_time'];
        $end = (float) $scope['end_time'];
        if ($start <= (float) $dispute['start_time'] + self::RULING_EDGE_TOLERANCE
            || $end >= (float) $dispute['end_time'] - self::RULING_EDGE_TOLERANCE) {
            return false;
        }
        $acceptedContaining = false;
        foreach ($current as $other) {
            if (($other['ruling_key'] ?? null) === ($answer['ruling_key'] ?? null)
                || ! in_array($other['kind'] ?? null, ['accept', 'choose', 'correct'], true)) {
                continue;
            }
            foreach ($other['resolution']['sections'] ?? [] as $resolved) {
                if (is_array($resolved) && ($resolved['type'] ?? null) === $scope['type']
                    && abs((float) ($resolved['start_time'] ?? -1) - (float) $dispute['start_time']) <= self::RULING_EDGE_TOLERANCE
                    && abs((float) ($resolved['end_time'] ?? -1) - (float) $dispute['end_time']) <= self::RULING_EDGE_TOLERANCE) {
                    $acceptedContaining = true;
                }
            }
        }
        if (! $acceptedContaining) {
            return false;
        }
        foreach ($sections as $section) {
            if ($section->type->value === $scope['type']
                && abs($section->startTime - $start) <= self::RULING_EDGE_TOLERANCE
                && abs($section->endTime - $end) <= self::RULING_EDGE_TOLERANCE) {
                return false;
            }
        }

        return true;
    }

    /**
     * Pairs answers with disputes, closest fit first.
     *
     * Questions about part of a passage and about the whole of it overlap, so an answer can
     * fit more than one open question. The closest remaining fit is paired first and both
     * sides leave the pool, so a part answer and a whole answer each reach their own
     * question. Two equally close fits competing for one answer or one question are
     * ambiguous: neither side is paired, and it resolves nothing.
     *
     * @param  array<string, array<int, float>>  $scores  Answer key → dispute index → fit
     * @return array<string, int> Answer key → dispute index
     */
    private function closestFitPairs(array $scores): array
    {
        $candidates = [];

        foreach ($scores as $key => $byDispute) {
            foreach ($byDispute as $disputeIndex => $score) {
                $candidates[] = ['key' => (string) $key, 'dispute' => $disputeIndex, 'score' => $score];
            }
        }

        usort($candidates, static fn (array $left, array $right): int => $right['score'] <=> $left['score']);

        $pairs = [];
        $usedKeys = [];
        $usedDisputes = [];

        foreach ($candidates as $candidate) {
            if (isset($usedKeys[$candidate['key']]) || isset($usedDisputes[$candidate['dispute']])) {
                continue;
            }

            $rivals = array_filter($candidates, static fn (array $other): bool => $other !== $candidate
                && $other['score'] === $candidate['score']
                && ! isset($usedKeys[$other['key']]) && ! isset($usedDisputes[$other['dispute']])
                && ($other['key'] === $candidate['key'] || $other['dispute'] === $candidate['dispute']));

            $usedKeys[$candidate['key']] = true;
            $usedDisputes[$candidate['dispute']] = true;

            if ($rivals !== []) {
                foreach ($rivals as $rival) {
                    $usedKeys[$rival['key']] = true;
                    $usedDisputes[$rival['dispute']] = true;
                }

                continue;
            }

            $pairs[$candidate['key']] = $candidate['dispute'];
        }

        return $pairs;
    }

    /**
     * @param  array<string, mixed>  $resolution
     * @return list<ServiceStructureSection>
     */
    private function resolvedSections(array $resolution): array
    {
        $payloads = $resolution['sections'] ?? null;

        if (! is_array($payloads) || ! array_is_list($payloads)) {
            throw new InvalidArgumentException('A resolution requires an ordered section list.');
        }

        $sections = [];

        foreach ($payloads as $payload) {
            $section = ServiceStructureSection::fromArray($payload);

            if (! $section instanceof ServiceStructureSection) {
                throw new InvalidArgumentException('A resolved section needs valid boundaries.');
            }

            $sections[] = $section;
        }

        return $sections;
    }
}
