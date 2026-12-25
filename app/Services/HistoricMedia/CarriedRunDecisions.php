<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use App\Actions\HoldSectionForContentReview;
use App\Actions\ServiceReview\SetOutputEdge;
use App\Enums\ContentHoldCheck;
use App\Enums\PreacherSource;
use App\Enums\ProcessingStatus;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\Preacher\TalkSpeakerService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Puts decisions a person made on a retired run back onto the run that replaced it (#1467).
 *
 * {@see HistoricRunRetirement} deletes the old sermon record, and a new recording is detected
 * afresh, so nothing carries over by itself. The decisions are saved before retirement, with every
 * time already on the new recording's clock. A decision whose item cannot be found on the new run,
 * or that disagrees with one a person has since made there, is refused and named, never guessed.
 *
 * Structure answers are only shown beside what the new run made of the same stretch: they settled
 * a dispute between drafts of the old recording, and new drafts raise their own questions.
 *
 * Deletion trigger: delete with `historic-import:apply-carried-decisions`.
 *
 * @phpstan-type Span array{start_time: float, end_time: float}
 * @phpstan-type Decisions array{item_key: string, old_run: int, preacher?: array{id: int, name: string}|null, edges?: list<array{edge: 'start'|'end', time: float, note: string}>, talk_speakers?: list<array{span: Span, preacher_id: int, name: string}>, holds?: list<array{span: Span, type: string, reason: string, evidence: string, found_by: string}>, structure_answers?: list<array{span: Span, type: string, absent: bool, answer: string}>}
 * @phpstan-type Outcome array{item_key: string, decision: string, outcome: 'apply'|'applied'|'already'|'refused'|'look', detail: string}
 */
class CarriedRunDecisions
{
    /** The least of a section and of the old one that must overlap for them to be the same item. */
    private const float SAME_ITEM_SHARE = 0.5;

    /** How far apart the ends of the same section may be for an earlier structure answer to agree. */
    private const float SAME_BOUND_SECONDS = 5.0;

    public function __construct(
        private readonly SetOutputEdge $setOutputEdge,
        private readonly TalkSpeakerService $talkSpeakers,
        private readonly HoldSectionForContentReview $holdSection,
    ) {}

    /**
     * The completed run that replaced the one the decisions were made on.
     *
     * @param  Decisions  $decisions
     */
    public function replacementFor(array $decisions): MediaProcessingLog
    {
        $old = MediaProcessingLog::query()->find($decisions['old_run']);

        if (! $old instanceof MediaProcessingLog || $old->extracted_date === null || $old->extracted_service === null
            || $old->extracted_date->toDateString().'-'.$old->extracted_service->value !== $decisions['item_key']) {
            throw new RuntimeException("Run {$decisions['old_run']} is not the recording of {$decisions['item_key']}.");
        }

        if ($old->superseded_at === null) {
            throw new RuntimeException("Run {$old->id} ({$decisions['item_key']}) has not been retired, so nothing has replaced it.");
        }

        $runs = MediaProcessingLog::query()->notSuperseded()
            ->where('id', '>', $old->id)
            ->whereDate('extracted_date', $old->extracted_date)
            ->where('extracted_service', $old->extracted_service)
            ->where('status', ProcessingStatus::Completed)
            ->get();

        if ($runs->count() !== 1) {
            throw new RuntimeException("{$decisions['item_key']} has {$runs->count()} completed runs after run {$old->id}; exactly one is needed.");
        }

        return $runs->sole();
    }

    /**
     * @param  Decisions  $decisions
     * @return list<Outcome>
     */
    public function carry(array $decisions, int $userId, bool $apply): array
    {
        $run = $this->replacementFor($decisions);
        $sections = $run->serviceSections()->orderBy('start_time')->orderBy('id')->get();
        $key = $decisions['item_key'];
        $outcomes = [];

        if (isset($decisions['preacher'])) {
            $outcomes[] = ['item_key' => $key, 'decision' => "preacher {$decisions['preacher']['name']}", ...$this->preacher($run, $decisions['preacher'], $apply)];
        }

        foreach ($decisions['edges'] ?? [] as $edge) {
            $outcomes[] = ['item_key' => $key, 'decision' => "sermon {$edge['edge']} {$edge['time']}", ...$this->edge($sections, $edge, $userId, $apply)];
        }

        foreach ($decisions['talk_speakers'] ?? [] as $speaker) {
            $outcomes[] = ['item_key' => $key, 'decision' => "talk speaker {$speaker['name']}", ...$this->talkSpeaker($sections, $speaker, $userId, $apply)];
        }

        foreach ($decisions['holds'] ?? [] as $hold) {
            $outcomes[] = ['item_key' => $key, 'decision' => "content hold on a {$hold['type']}", ...$this->hold($sections, $hold, $apply)];
        }

        foreach ($decisions['structure_answers'] ?? [] as $answer) {
            $outcomes[] = ['item_key' => $key, 'decision' => "structure answer on a {$answer['type']}", ...$this->structureAnswer($sections, $answer)];
        }

        return $outcomes;
    }

    /**
     * @param  array{id: int, name: string}  $wanted
     * @return array{outcome: 'apply'|'applied'|'already'|'refused', detail: string}
     */
    private function preacher(MediaProcessingLog $run, array $wanted, bool $apply): array
    {
        $sermon = $run->sermon_id === null ? null : Sermon::query()->find($run->sermon_id);
        $preacher = Preacher::query()->find($wanted['id']);

        if (! $sermon instanceof Sermon) {
            return ['outcome' => 'refused', 'detail' => "run {$run->id} has no sermon"];
        }

        if (! $preacher instanceof Preacher || $preacher->name !== $wanted['name']) {
            return ['outcome' => 'refused', 'detail' => "preacher {$wanted['id']} is no longer {$wanted['name']}"];
        }

        if ($sermon->preacher_source === PreacherSource::Manual) {
            return $sermon->preacher_id === $preacher->id
                ? ['outcome' => 'already', 'detail' => "sermon {$sermon->id}"]
                : ['outcome' => 'refused', 'detail' => "sermon {$sermon->id} has since been given to {$sermon->preacher} by hand"];
        }

        $detail = "sermon {$sermon->id}, now ".($sermon->preacher ?? 'nobody').' ('.($sermon->preacher_source->value ?? 'no source').')';

        if ($apply) {
            $sermon->update([
                'preacher' => $preacher->name,
                'preacher_id' => $preacher->id,
                'preacher_source' => PreacherSource::Manual,
                'preacher_confidence' => null,
                'needs_preacher_review' => false,
            ]);
        }

        return ['outcome' => $apply ? 'applied' : 'apply', 'detail' => $detail];
    }

    /**
     * @param  Collection<int, ServiceSection>  $sections
     * @param  array{edge: 'start'|'end', time: float, note: string}  $wanted
     * @return array{outcome: 'apply'|'applied'|'already'|'refused', detail: string}
     */
    private function edge(Collection $sections, array $wanted, int $userId, bool $apply): array
    {
        $sermons = $sections->filter(static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::Sermon);

        if ($sermons->count() !== 1) {
            return ['outcome' => 'refused', 'detail' => "the run has {$sermons->count()} sermon sections; set this edge on the service page"];
        }

        $sermon = $sermons->sole();
        $set = OutputEdgeAnswers::recordsOf($sermon)[$wanted['edge']]['time'] ?? null;

        if ($set !== null) {
            return ['outcome' => abs($set - $wanted['time']) < 0.001 ? 'already' : 'refused', 'detail' => "section {$sermon->id} is already set to {$set}"];
        }

        $output = $this->setOutputEdge->outputSections($sermon) ?? [$sermon];
        $now = $wanted['edge'] === 'start' ? $output[0]->start_time : $output[count($output) - 1]->end_time;
        $detail = "section {$sermon->id}, detected at {$now}; the sermon then needs cutting again";

        if ($apply) {
            try {
                $this->setOutputEdge->execute($sermon, $wanted['edge'], (string) $wanted['time'], $userId, $wanted['note']);
            } catch (ValidationException $refusal) {
                return ['outcome' => 'refused', 'detail' => $refusal->getMessage()];
            }
        }

        return ['outcome' => $apply ? 'applied' : 'apply', 'detail' => $detail];
    }

    /**
     * @param  Collection<int, ServiceSection>  $sections
     * @param  array{span: Span, preacher_id: int, name: string}  $wanted
     * @return array{outcome: 'apply'|'applied'|'already'|'refused', detail: string}
     */
    private function talkSpeaker(Collection $sections, array $wanted, int $userId, bool $apply): array
    {
        $talk = $this->sameItem($sections, $wanted['span'], ServiceSectionType::ShortTalk);
        $preacher = Preacher::query()->find($wanted['preacher_id']);

        if ($talk === null) {
            return ['outcome' => 'refused', 'detail' => 'no talk on the new run covers the same stretch'];
        }

        if (! $preacher instanceof Preacher || $preacher->name !== $wanted['name']) {
            return ['outcome' => 'refused', 'detail' => "preacher {$wanted['preacher_id']} is no longer {$wanted['name']}"];
        }

        $reviewed = $talk->metadata?->talkSpeaker?->toArray()['reviewed'] ?? null;

        if (is_array($reviewed) && ($reviewed['source'] ?? null) === PreacherSource::Manual->value) {
            return ['outcome' => ($reviewed['preacher_id'] ?? null) === $preacher->id ? 'already' : 'refused', 'detail' => "section {$talk->id} was named {$reviewed['preacher_name']} by hand"];
        }

        if ($apply) {
            $this->talkSpeakers->storeManualReview($talk, $preacher->id, null, $userId);
            $talk->save();
        }

        return ['outcome' => $apply ? 'applied' : 'apply', 'detail' => "section {$talk->id} “{$talk->title}”"];
    }

    /**
     * @param  Collection<int, ServiceSection>  $sections
     * @param  array{span: Span, type: string, reason: string, evidence: string, found_by: string}  $wanted
     * @return array{outcome: 'apply'|'applied'|'already'|'refused', detail: string}
     */
    private function hold(Collection $sections, array $wanted, bool $apply): array
    {
        $section = $this->sameItem($sections, $wanted['span'], ServiceSectionType::from($wanted['type']));

        if ($section === null) {
            return ['outcome' => 'refused', 'detail' => "no {$wanted['type']} on the new run covers the same stretch"];
        }

        $detail = "section {$section->id} “{$section->title}”";

        if (! $apply) {
            return ['outcome' => 'apply', 'detail' => $detail];
        }

        try {
            $raised = ($this->holdSection)($section, $wanted['reason'], $wanted['evidence'], ContentHoldCheck::from($wanted['found_by']));
        } catch (InvalidArgumentException $refusal) {
            return ['outcome' => 'refused', 'detail' => $refusal->getMessage()];
        }

        return ['outcome' => $raised ? 'applied' : 'already', 'detail' => $detail];
    }

    /**
     * @param  Collection<int, ServiceSection>  $sections
     * @param  array{span: Span, type: string, absent: bool, answer: string}  $earlier
     * @return array{outcome: 'already'|'look', detail: string}
     */
    private function structureAnswer(Collection $sections, array $earlier): array
    {
        $type = ServiceSectionType::from($earlier['type']);
        ['start_time' => $start, 'end_time' => $end] = $earlier['span'];
        $found = $sections->first(static fn (ServiceSection $section): bool => $section->section_type === $type
            && min($section->end_time, $end) - max($section->start_time, $start) > 0.0);
        $agrees = $earlier['absent']
            ? $found === null
            : $found !== null && abs($found->start_time - $start) <= self::SAME_BOUND_SECONDS && abs($found->end_time - $end) <= self::SAME_BOUND_SECONDS;
        $now = $found === null ? "no {$type->value} there now" : "now {$type->value} {$found->start_time} to {$found->end_time}";

        return ['outcome' => $agrees ? 'already' : 'look', 'detail' => "{$earlier['answer']} ({$start} to {$end}); {$now}"];
    }

    /**
     * The one section of a type that is mostly the same stretch of the recording.
     *
     * @param  Collection<int, ServiceSection>  $sections
     * @param  Span  $span
     */
    private function sameItem(Collection $sections, array $span, ServiceSectionType $type): ?ServiceSection
    {
        $same = $sections->filter(static function (ServiceSection $section) use ($span, $type): bool {
            $shared = min($section->end_time, $span['end_time']) - max($section->start_time, $span['start_time']);
            $longer = max($section->end_time - $section->start_time, $span['end_time'] - $span['start_time']);

            return $section->section_type === $type && $longer > 0.0 && $shared / $longer >= self::SAME_ITEM_SHARE;
        });

        return $same->count() === 1 ? $same->sole() : null;
    }
}
