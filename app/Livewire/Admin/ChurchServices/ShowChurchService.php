<?php

declare(strict_types=1);

namespace App\Livewire\Admin\ChurchServices;

use App\Actions\ConfirmLivestreamSermonSegment;
use App\Actions\DeleteLivestreamUpload;
use App\Actions\RetryFailedRecording;
use App\Actions\ServiceReview\AnswerServiceStructureEnsembleQuestion;
use App\Actions\ServiceReview\ConfirmNoSermon;
use App\Actions\ServiceReview\MergeInterruptedTalk;
use App\Actions\ServiceReview\ResumeAnsweredEnsembleReview;
use App\Actions\ServiceReview\ReviewChurchServiceEvidence;
use App\Data\ChurchServiceShowReadModel;
use App\Data\ServiceStructure;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\SectionReviewQuestion;
use App\Enums\ServiceSectionType;
use App\Livewire\Admin\ChurchServices\Concerns\EditsPlannedItems;
use App\Livewire\Admin\ChurchServices\Concerns\ManagesSectionPublication;
use App\Livewire\Admin\ChurchServices\Concerns\ReviewsServiceSections;
use App\Livewire\Admin\Rota\ShowRotaSunday;
use App\Livewire\Forms\ChurchServiceFormData;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithNotifications;
use App\Models\ChurchService;
use App\Models\ChurchServiceItemAssertion;
use App\Models\ChurchServiceMergeProposal;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\User;
use App\Presenters\ChurchServiceShowPresenter;
use App\Presenters\EnsembleAnswerWording;
use App\Presenters\PlannedServicePresenter;
use App\Queries\ChurchServiceProcessingRunQuery;
use App\Queries\ReviewInboxQuery;
use App\Queries\ServiceRecordingsQuery;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\ChurchService\Structure\EnsembleQuestionFocus;
use App\Services\ChurchService\Structure\EnsembleReviewGate;
use App\Services\ChurchService\Structure\InteriorSpeechCoverage;
use App\Services\ChurchService\Structure\SectionCheckFocus;
use App\Services\ChurchService\Structure\ServiceStructureEnsembleReplay;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\ChurchService\Structure\SongCheckQuestion;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Support\SectionReviewQuestions;
use App\Support\ServiceTimestamp;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportRedirects\Redirector;

class ShowChurchService extends Component
{
    use EditsPlannedItems;
    use ManagesSectionPublication;
    use ReviewsServiceSections;
    use WithAdminAuthorization;
    use WithNotifications;

    public ChurchService $churchService;

    public ChurchServiceFormData $form;

    /** @var array<int, bool> */
    public array $selectedProposals = [];

    /** @var array<int, string|null> */
    public array $proposalResolutions = [];

    /** @var list<array<string, mixed>> */
    public array $evidenceReviewItems = [];

    public string $evidenceSummary = '';

    public string $evidenceNotices = '[]';

    public string $evidenceChapterMarkers = '[]';

    public int $loadedCanonicalRevision = 0;

    public ?string $loadedCanonicalHash = null;

    public int $loadedProposalMaxId = 0;

    /**
     * Correction rows being edited, per open ensemble question.
     *
     * @var array<string, list<array{type: string, start: string, end: string, reference: string, song_title: string}>>
     */
    public array $ensembleCorrections = [];

    /** @var array<string, string> */
    public array $ensembleAbsenceExplanation = [];

    /** @var array<int, string> What happened instead of a sermon, by held processing run */
    public array $noSermonExplanation = [];

    /** The run whose structure question was just answered, so its recorded answers stay open to read back. */
    public ?int $ensembleAnsweredRunId = null;

    #[Url(except: false)]
    public bool $edit = false;

    /** @var list<string> */
    #[Locked]
    public array $reviewKeys = [];

    public function mount(ChurchService $churchService): void
    {
        $this->churchService = ChurchService::query()
            ->whereKey($churchService->getKey())
            ->withOrderedItems(withSong: true)
            ->firstOrFail();

        $this->form->setChurchService($this->churchService);
        $this->seedEvidenceReview();

        // Seed edit state for review candidates only — seeding every section
        // of every run would balloon the Livewire payload.
        $this->seedSectionEditsForSections(
            app(ChurchServiceProcessingRunQuery::class)
                ->forService($this->churchService)
                ->flatMap(fn (MediaProcessingLog $run) => $run->serviceSections)
                ->filter(fn (ServiceSection $section): bool => $this->dashboardQuery->isReviewCandidate($section))
        );
    }

    public function render(): View
    {
        $readModel = app(ChurchServiceShowPresenter::class)->present($this->churchService);
        $evidenceProposals = $this->evidenceProposals();
        $latestProposalId = (int) ($evidenceProposals->max('id') ?? 0);
        $ensembleReviewPanels = $this->ensembleReviewPanels();

        $repairs = [];
        foreach ($readModel->processingRunViews as $recording) {
            $run = $recording->run;
            if ($recording->offersSegmentConfirmation && ! ($readModel->segmentConfirmations[$run->id]['source_available'] ?? false)) {
                $repairs[] = "Recording {$run->id} · Restore the source recording before choosing a sermon segment.";
            }
            foreach ($run->serviceSections as $section) {
                foreach (SectionReviewQuestions::repairs($section) as $repair) {
                    $repairs[] = "Recording {$run->id} · {$section->title} · {$repair}";
                }
            }
        }

        $checks = $this->reviewChecks($readModel, $ensembleReviewPanels, $evidenceProposals->isNotEmpty());
        $this->reviewKeys = array_values(array_unique([...$this->reviewKeys, ...array_keys($checks)]));

        $recordingAudio = collect($readModel->processingRunViews)
            ->pluck('run')
            ->filter(fn (MediaProcessingLog $run): bool => collect(ServiceArtifactStorage::recordedFor($run))->contains('kind', 'audio'))
            ->mapWithKeys(fn (MediaProcessingLog $run): array => [$run->id => route('admin.recordings.service-audio', $run)])
            ->all();

        $dateHeading = $this->churchService->date->format('l j F Y');
        $serviceLabel = $this->churchService->service->label().' service';

        return view('livewire.admin.church-services.show-church-service', [
            ...$readModel->toViewData(),
            'sectionTypeOptions' => $this->sectionTypeOptions,
            'preacherOptions' => $this->preacherOptions,
            'items' => $this->form->items,
            'songSuggestions' => $this->edit ? $this->form->songSuggestions() : [],
            'linkedSongTitles' => $this->edit ? $this->form->linkedSongTitles() : [],
            'evidenceProposals' => $evidenceProposals,
            'evidenceChangedSinceLoad' => $latestProposalId > $this->loadedProposalMaxId,
            'ensembleReviewPanels' => $ensembleReviewPanels,
            'ensembleQuestionsBySection' => $this->ensembleQuestionsBySection($ensembleReviewPanels),
            'checks' => $checks,
            'repairs' => $repairs,
            'reviewEmailIds' => app(ReviewInboxQuery::class)->emailIdsFor($this->churchService),
            'recordingAudio' => $recordingAudio,
            'plannedRows' => app(PlannedServicePresenter::class)->rows($this->churchService, $readModel->primaryProcessingRunView?->run),
            'rotaUrl' => ShowRotaSunday::urlFor($this->churchService),
            'recordings' => app(ServiceRecordingsQuery::class)->forService($this->churchService),
            'sectionCheckFocus' => $this->sectionCheckFocus($readModel, $checks, $recordingAudio),
            'ensembleSectionTypes' => array_map(
                static fn (ServiceSectionType $type): array => ['id' => $type->value, 'name' => $type->label()],
                ServiceSectionType::cases(),
            ),
        ])
            ->layout('layouts.admin', [
                'title' => "{$dateHeading} — {$serviceLabel}",
                'heading' => $dateHeading,
                'inlineHeading' => true,
                'breadcrumbHeading' => $this->churchService->date->format('j F Y'),
            ]);
    }

    /** @return array<string, list<ServiceSection>> Groups keyed by the exact clips shown. */
    private function interruptedGroups(MediaProcessingLog $run): array
    {
        $ordered = $run->serviceSections->sortBy('section_order')->values();
        $pairs = MergeInterruptedTalk::candidates($ordered);
        if ($pairs === []) {
            return [];
        }

        $groups = [];
        $chain = [];
        foreach ($ordered as $part) {
            if ($part->section_type !== ServiceSectionType::ShortTalk) {
                continue;
            }
            if ($chain !== [] && ($pairs[$chain[array_key_last($chain)]->id] ?? null) !== $part->id) {
                $chain = [];
            }
            if (! in_array(ServiceStructureValidator::FLAG_TALK_INTERRUPTED, $part->metadata->reviewFlags ?? [], true)
                || $this->currentQuestionFor($part) !== SectionReviewQuestion::SeparateTalk) {
                $chain = [];

                continue;
            }
            $chain[] = $part;
            if (count($chain) >= 2) {
                $groups[$chain[0]->id] = $chain;
            }
        }

        $bound = [];
        foreach ($groups as $talks) {
            $identity = array_map(static fn (ServiceSection $talk): string => $talk->id.':'.$talk->classificationSignature(), $talks);
            $bound[hash('sha256', implode('|', $identity))] = $talks;
        }

        return $bound;
    }

    public function confirmSeparateTalks(int $runId, string $signature): void
    {
        $this->authorizeAdmin();
        $saved = DB::transaction(function () use ($runId, $signature): bool {
            $run = MediaProcessingLog::query()->lockForUpdate()->find($runId);
            if (! $run instanceof MediaProcessingLog || ! $this->processingLogMatchesService($run)) {
                return false;
            }
            $run->setRelation('serviceSections', $run->serviceSections()->lockForUpdate()->get());
            $talks = $this->interruptedGroups($run)[$signature] ?? [];
            foreach ($talks as $talk) {
                $this->confirmSectionAction->execute($talk, SectionReviewQuestion::SeparateTalk, $this->reviewingUserId());
            }

            return $talks !== [];
        });

        if (! $saved) {
            $this->warning('These talks have changed. Check the current clips before answering.');

            return;
        }
        $this->success('Separate talks confirmed.');
    }

    /**
     * Count each decision form once, even if several flags describe the same clip.
     *
     * @param  array<int, array<string, mixed>>  $ensembleReviewPanels
     * @return array<string, array{question: string, run?: int, section?: int, noSermon?: bool, ensemble?: int, groupSignature?:string, talks?:list<ServiceSection>}>
     */
    private function reviewChecks(ChurchServiceShowReadModel $readModel, array $ensembleReviewPanels, bool $hasProposals): array
    {
        $checks = [];
        if ($hasProposals) {
            $checks['plan'] = ['question' => 'Which changes belong in the plan?'];
        }
        foreach ($readModel->processingRunViews as $recording) {
            $run = $recording->run;
            $noSermon = app(ConfirmNoSermon::class)->offeredFor($run);
            if ($noSermon || ($recording->offersSegmentConfirmation && ($readModel->segmentConfirmations[$run->id]['source_available'] ?? false))) {
                $checks["recording-{$run->id}"] = [
                    'question' => $noSermon ? 'Was there a sermon?' : 'Which part of the recording is the sermon?',
                    'run' => $run->id,
                    'noSermon' => $noSermon,
                ];
            }

            // Each independently answerable question is one check, headed by what it asks.
            foreach ($ensembleReviewPanels[$run->id]['questions'] ?? [] as $index => $question) {
                $checks[$question['anchor']] = [
                    'question' => $question['focus']['heading'],
                    'run' => $run->id,
                    'ensemble' => $index,
                ];
            }

            $grouped = [];
            foreach ($this->interruptedGroups($run) as $signature => $talks) {
                $number = match (count($talks)) {
                    2 => 'two',
                    3 => 'three',
                    default => (string) count($talks),
                };
                $checks['talks-'.$talks[0]->id] = [
                    'question' => "Are these {$number} talks separate?",
                    'run' => $run->id, 'groupSignature' => $signature, 'talks' => $talks,
                ];
                foreach ($talks as $talk) {
                    $grouped[$talk->id] = true;
                }
            }
            $publications = [];
            foreach ($run->serviceSections as $section) {
                $panel = $readModel->sectionReviewPanels[$section->id] ?? null;
                // Nothing left to ask here: the run's own question owns this section's doubt.
                if ($panel === null || isset($grouped[$section->id]) || $this->openQuestionsFor($section) === []) {
                    continue;
                }

                $check = [
                    'question' => $this->sectionQuestion($section, array_column($panel['reasons'], 'key')),
                    'run' => $run->id,
                    'section' => $section->id,
                ];
                if ($this->currentQuestionFor($section) === SectionReviewQuestion::Publication) {
                    $publications["section-{$section->id}"] = $check;
                } else {
                    $checks["section-{$section->id}"] = $check;
                }
            }
            $checks += $publications;
        }
        if ($this->churchService->needs_review) {
            $checks['service'] = ['question' => 'Does the plan reflect what happened?'];
        }

        return $checks;
    }

    /**
     * The stretches of recording that answer each section check, played from the archived
     * recording; without it, the transcript alone. Review question redesign step 3.
     *
     * @param  array<string, array<string, mixed>>  $checks
     * @param  array<int, string>  $recordingAudio
     * @return array<int, array{focus: array<string, mixed>, player: array<string, mixed>}>
     */
    private function sectionCheckFocus(ChurchServiceShowReadModel $readModel, array $checks, array $recordingAudio): array
    {
        $byRun = collect($readModel->processingRunViews)->keyBy(static fn ($recording): int => $recording->run->id);
        $cuesByRun = [];
        $result = [];

        foreach ($checks as $check) {
            $sectionId = $check['section'] ?? null;
            $panel = is_int($sectionId) ? ($readModel->sectionReviewPanels[$sectionId] ?? null) : null;
            $run = $byRun->get($check['run'] ?? null)?->run;

            if ($panel === null || ! $run instanceof MediaProcessingLog) {
                continue;
            }

            if (! array_key_exists($run->id, $cuesByRun)) {
                try {
                    $cuesByRun[$run->id] = app(OutputEdgeWordTimings::class)->cues($run);
                } catch (\Throwable) {
                    $cuesByRun[$run->id] = [];
                }
            }

            /** @var ServiceSection $section */
            $section = $panel['section'];
            $metadata = $section->metadata?->toArray() ?? [];
            $songRisks = data_get($metadata, 'song_publication_review.reasons');
            $focus = SectionCheckFocus::focus(
                ['type' => $section->section_type->value, 'start' => (float) $section->start_time, 'end' => (float) $section->end_time],
                array_map('strval', array_column($panel['reasons'], 'key')),
                is_array($songRisks) ? array_values(array_filter($songRisks, 'is_array')) : [],
                $cuesByRun[$run->id],
                null,
            );

            $result[$section->id] = [
                'focus' => $focus,
                'player' => $this->ensemblePlayer($focus['previews'], $recordingAudio[$run->id] ?? null, null),
            ];
        }

        return $result;
    }

    /** @param list<string> $reasons */
    private function sectionQuestion(ServiceSection $section, array $reasons): string
    {
        $question = $this->currentQuestionFor($section);

        if ($question === SectionReviewQuestion::WholeItem && $section->isWithheldTalk()) {
            return 'Is this a whole item, or part of another clip?';
        }

        if ($question === SectionReviewQuestion::Edge && ($refused = $this->refusedEdgeFor($section)) !== null) {
            return sprintf('Where does this %s %s?', match ($section->section_type) {
                ServiceSectionType::ShortTalk => 'talk',
                ServiceSectionType::Song => 'song',
                ServiceSectionType::Sermon => 'sermon',
                default => 'clip',
            }, $refused['edge']);
        }
        if ($question === SectionReviewQuestion::SongCheck) {
            $risks = data_get($section->metadata?->toArray() ?? [], 'song_publication_review.reasons');
            $kinds = is_array($risks) ? array_values(array_filter(array_column(array_filter($risks, 'is_array'), 'kind'), 'is_string')) : [];

            return SongCheckQuestion::for($kinds)['question'] ?? $question->asked($section->section_type);
        }

        return ($question ?? SectionReviewQuestion::Placement)->asked($section->section_type);
    }

    /** @return array<int, array<string, mixed>> */
    private function ensembleReviewPanels(): array
    {
        $panels = [];

        foreach (app(ChurchServiceProcessingRunQuery::class)->forService($this->churchService) as $run) {
            $bank = $run->processing_metadata?->raw['service_structure_ensemble'] ?? null;
            $evidence = is_array($bank) && $bank !== [] ? end($bank) : null;

            if (! is_array($evidence) || ! is_array($evidence['composition'] ?? null)) {
                continue;
            }

            $composition = $evidence['composition'];
            $questions = is_array($composition['disputes'] ?? null) ? $composition['disputes'] : [];
            $recorded = array_values(array_filter(
                is_array($composition['applied_rulings'] ?? null) ? $composition['applied_rulings'] : [],
                static fn (mixed $ruling): bool => is_array($ruling) && ($ruling['kind'] ?? null) !== 'defer',
            ));

            if ($questions === [] && $recorded === []) {
                continue;
            }

            $run->loadMissing('serviceSections');

            $current = app(EnsembleReviewGate::class)->inputIsCurrent($run, $evidence);
            $cues = [];
            $duration = null;
            $planItems = [];

            if ($current) {
                try {
                    $snapshot = app(ServiceStructureEnsembleReplay::class)->snapshot($evidence);
                    $cues = is_array($snapshot['transcript']['cues'] ?? null) ? array_values(array_filter($snapshot['transcript']['cues'], 'is_array')) : [];
                    $duration = is_numeric($snapshot['transcript']['duration'] ?? null) && (float) $snapshot['transcript']['duration'] > 0
                        ? (float) $snapshot['transcript']['duration']
                        : null;
                    $planItems = array_values(array_map(
                        static fn (array $item): array => ['id' => (int) ($item['id'] ?? 0), 'title' => is_string($item['title'] ?? null) ? $item['title'] : null],
                        array_filter(is_array($snapshot['oos_items'] ?? null) ? $snapshot['oos_items'] : [], 'is_array'),
                    ));
                } catch (\Throwable) {
                    $current = false;
                }
            }

            $questions = array_values(array_filter($questions, 'is_array'));
            $settledBy = $this->questionsSettledTogether($questions);

            $uncovered = $current ? $this->uncoveredSpeechByQuestion($run, $composition, $cues) : [];
            $hasServiceAudio = collect(ServiceArtifactStorage::recordedFor($run))
                ->contains(static fn (array $entry): bool => $entry['kind'] === 'audio');

            $mediaCut = app(AnswerServiceStructureEnsembleQuestion::class)->hasExtractedMedia($run);
            $serviceAudioUrl = $hasServiceAudio ? route('admin.recordings.service-audio', $run) : null;

            $panels[$run->id] = [
                'current' => $current,
                'processing_id' => $run->processing_id,
                'media_cut' => $mediaCut,
                // Answers on a cut run leave its sections alone (sections_synced false) until
                // `sermons:re-extract --apply-answers` writes them and re-cuts.
                'awaiting_recut' => $mediaCut && $recorded !== [] && ($composition['sections_synced'] ?? null) === false,
                'recorded' => array_map(static fn (array $ruling): array => [
                    'text' => EnsembleAnswerWording::recorded($ruling),
                    'answered_at' => is_string($ruling['answered_at'] ?? null) ? $ruling['answered_at'] : null,
                ], $recorded),
                'service_audio_url' => $serviceAudioUrl,
                'deferred_count' => count(array_filter($questions, static fn (array $question): bool => ($question['deferred'] ?? false) === true)),
                'stale_count' => count($composition['stale_rulings'] ?? []),
                'applied_count' => count($composition['applied_rulings'] ?? []),
                'questions' => array_values(array_filter(array_map(function (array $question) use ($cues, $run, $uncovered, $duration, $planItems, $questions, $settledBy, $serviceAudioUrl): ?array {
                    $questionId = (string) ($question['question_id'] ?? '');

                    // Answered with the sermon or talk question it settles, so not counted twice.
                    if (in_array($questionId, $settledBy, true)) {
                        return null;
                    }

                    $inner = null;

                    foreach ($settledBy as $ownerId => $innerId) {
                        if ($ownerId === $questionId) {
                            $inner = array_values(array_filter($questions, static fn (array $candidate): bool => ($candidate['question_id'] ?? null) === $innerId))[0] ?? null;
                        }
                    }

                    $section = $run->serviceSections->first(static fn (ServiceSection $candidate): bool => $candidate->section_type->value === ($question['type'] ?? null)
                        && abs((float) $candidate->start_time - (float) ($question['start_time'] ?? -1000)) < 1
                        && abs((float) $candidate->end_time - (float) ($question['end_time'] ?? -1000)) < 1);
                    $media = $section instanceof ServiceSection ? $this->dashboardQuery->reviewEntryFor($section) : null;
                    $clipUrl = $media === null ? null : ($media['audio_url'] ?? $media['video_url']);
                    $clip = $section instanceof ServiceSection && is_string($clipUrl) ? [
                        'url' => $clipUrl,
                        'video' => ! is_string($media['audio_url'] ?? null),
                        'start' => (float) $section->start_time,
                        'end' => (float) $section->end_time,
                    ] : null;
                    $focus = EnsembleQuestionFocus::focus($question, $cues, $duration, $planItems, $inner);

                    return [
                        ...$question,
                        'anchor' => 'ensemble-question-'.$run->id.'-'.$questionId,
                        'sections' => $this->sectionsUnderQuestion($run, $question),
                        'focus' => $focus,
                        'player' => $this->ensemblePlayer($focus['previews'], $serviceAudioUrl, $clip),
                        'uncovered_speech' => $uncovered[$questionId] ?? [],
                    ];
                }, $questions))),
            ];
        }

        return $panels;
    }

    /**
     * The run's sections a question's span overlaps, so each can link to the other (run 1164,
     * 12-10: the question sat apart from the section list, identified only by type and time).
     *
     * @param  array<string, mixed>  $question
     * @return list<array{id: int, label: string}>
     */
    private function sectionsUnderQuestion(MediaProcessingLog $run, array $question): array
    {
        if (! is_numeric($question['start_time'] ?? null) || ! is_numeric($question['end_time'] ?? null)) {
            return [];
        }

        $start = (float) $question['start_time'];
        $end = (float) $question['end_time'];

        return array_values($run->serviceSections
            ->filter(static fn (ServiceSection $section): bool => min($end, (float) $section->end_time) - max($start, (float) $section->start_time) > 0)
            ->sortBy('start_time')
            ->map(static fn (ServiceSection $section): array => [
                'id' => $section->id,
                'label' => EnsembleAnswerWording::describe([
                    'type' => $section->section_type->value,
                    'title' => $section->title,
                    'start_time' => (float) $section->start_time,
                    'end_time' => (float) $section->end_time,
                ]),
            ])
            ->all());
    }

    /**
     * Open questions by the section they concern, for the section list's link to each.
     *
     * @param  array<int, array<string, mixed>>  $panels
     * @return array<int, list<array{anchor: string, label: string}>>
     */
    private function ensembleQuestionsBySection(array $panels): array
    {
        $bySection = [];

        foreach ($panels as $panel) {
            foreach ($panel['questions'] as $question) {
                foreach ($question['sections'] as $section) {
                    $bySection[$section['id']][] = [
                        'anchor' => $question['anchor'],
                        'label' => EnsembleAnswerWording::describe($question),
                    ];
                }
            }
        }

        return $bySection;
    }

    /**
     * Speech inside each open question's span that the composed structure gives to no section
     * (D25 A1), by question id.
     *
     * @param  array<string, mixed>  $composition
     * @param  array<mixed>  $cues
     * @return array<string, list<array{start: float, end: float, text: string}>>
     */
    private function uncoveredSpeechByQuestion(MediaProcessingLog $run, array $composition, array $cues): array
    {
        if (! is_array($composition['structure'] ?? null)) {
            return [];
        }

        $structure = ServiceStructure::fromArray($composition['structure']);

        $coverage = app(InteriorSpeechCoverage::class);
        $timeline = $coverage->timelineFor($run);
        $cues = array_values(array_filter($cues, 'is_array'));
        $found = [];

        foreach ($composition['disputes'] ?? [] as $question) {
            if (! is_array($question) || ! is_numeric($question['start_time'] ?? null) || ! is_numeric($question['end_time'] ?? null)) {
                continue;
            }

            $stretches = $coverage->uncoveredWithin($structure, (float) $question['start_time'], (float) $question['end_time'], $cues, $timeline);

            if ($stretches !== []) {
                $found[(string) ($question['question_id'] ?? '')] = $stretches;
            }
        }

        return $found;
    }

    public function answerEnsembleQuestion(int $processingLogId, string $questionId, string $kind, ?int $slot = null): void
    {
        $this->authorizeAdmin();

        $log = MediaProcessingLog::query()->findOrFail($processingLogId);

        if (! $this->processingLogMatchesService($log)) {
            abort(404);
        }

        $sections = [];
        $explanation = null;

        if ($kind === 'correct') {
            try {
                $sections = $this->ensembleCorrectionSections($questionId);
            } catch (\InvalidArgumentException $exception) {
                $this->error($exception->getMessage());

                return;
            }
        }

        if ($kind === 'absent') {
            $explanation = trim($this->ensembleAbsenceExplanation[$questionId] ?? '');

            if ($explanation === '') {
                $this->error('Explain what happened instead of a sermon.');

                return;
            }
        }

        /** @var User $user */
        $user = Auth::user();

        try {
            $result = app(AnswerServiceStructureEnsembleQuestion::class)->execute(
                $log->id,
                $questionId,
                $kind,
                $user,
                $slot,
                $sections,
                $explanation,
            );
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            $this->error($exception->getMessage());

            return;
        }

        unset($this->ensembleCorrections[$questionId]);
        unset($this->ensembleAbsenceExplanation[$questionId]);
        $this->ensembleAnsweredRunId = $log->id;

        $released = $kind !== 'defer'
            && ($result['sections_synced'] ?? false) === true
            && app(ResumeAnsweredEnsembleReview::class)->execute($log, (int) $user->getKey());

        $this->success(match (true) {
            $kind === 'defer' => 'Question deferred.',
            $released => 'Answer saved and structure replayed. Nothing is left to review, so the run carries on.',
            ($result['sections_synced'] ?? false) === true => 'Answer saved and structure replayed.',
            default => 'Answer saved. This run\'s media is already cut, so its sections are unchanged and it stays held until it is re-cut with the answers applied.',
        });
    }

    /**
     * Record the answers behind one focused choice, looked up from the question as it stands
     * now so the page never sends an answer kind or version itself. A choice that settles two
     * questions records both together or neither.
     */
    public function answerEnsembleChoice(int $processingLogId, string $questionId, string $choiceKey): void
    {
        $this->authorizeAdmin();

        $log = MediaProcessingLog::query()->findOrFail($processingLogId);

        if (! $this->processingLogMatchesService($log)) {
            abort(404);
        }

        $focus = null;

        foreach ($this->ensembleReviewPanels()[$log->id]['questions'] ?? [] as $open) {
            if (($open['question_id'] ?? null) === $questionId) {
                $focus = $open['focus'];
            }
        }

        $choice = null;

        if (is_array($focus)) {
            $choice = match ($choiceKey) {
                'unsure' => $focus['unsure'] ?? null,
                'judgement' => $focus['judgement'] ?? null,
                'removal' => $focus['removal'] ?? null,
                default => array_values(array_filter(
                    is_array($focus['choices'] ?? null) ? $focus['choices'] : [],
                    static fn (mixed $candidate): bool => is_array($candidate) && ($candidate['key'] ?? null) === $choiceKey,
                ))[0] ?? null,
            };
        }

        $answers = [];

        foreach (is_array($choice) && is_array($choice['answers'] ?? null) ? $choice['answers'] : [] as $answer) {
            if (is_array($answer) && is_string($answer['question_id'] ?? null) && is_string($answer['kind'] ?? null)) {
                $answers[] = [
                    'question_id' => $answer['question_id'],
                    'kind' => $answer['kind'],
                    'slot' => is_int($answer['slot'] ?? null) ? $answer['slot'] : null,
                    ...(is_string($answer['judgement_class'] ?? null) ? ['judgement_class' => $answer['judgement_class']] : []),
                ];
            }
        }

        if ($answers === []) {
            $this->error('This question has changed or been answered. Reload the page to see it as it stands.');

            return;
        }

        /** @var User $user */
        $user = Auth::user();

        try {
            $result = app(AnswerServiceStructureEnsembleQuestion::class)->executeAll($log->id, $answers, $user);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            $this->error($exception->getMessage());

            return;
        }

        $deferred = array_diff(array_column($answers, 'kind'), ['defer']) === [];

        foreach ($answers as $answer) {
            unset($this->ensembleCorrections[$answer['question_id']]);
        }

        $this->ensembleAnsweredRunId = $log->id;
        $released = ! $deferred
            && ($result['sections_synced'] ?? false) === true
            && app(ResumeAnsweredEnsembleReview::class)->execute($log, (int) $user->getKey());

        $judgement = $choiceKey === 'judgement';

        $this->success(match (true) {
            $deferred => 'Saved as not sure. The question stays open.',
            $judgement && $released => 'Saved as a judgement call. The proposal stands, and nothing else is left to check for this recording, so processing carries on.',
            $judgement => 'Saved as a judgement call. The proposal stands and questions like it are listed as needing a fixed rule.',
            $released => 'Answer saved. Nothing else is left to check for this recording, so processing carries on.',
            ($result['sections_synced'] ?? false) === true => 'Answer saved and the order updated.',
            default => 'Answer saved. The clips are already prepared, so an administrator must remake them before the change takes effect.',
        });
    }

    /** Open the correction rows for a question, starting from the version the proposal wrote. */
    public function startEnsembleCorrection(int $processingLogId, string $questionId): void
    {
        $this->authorizeAdmin();

        $question = null;

        foreach ($this->ensembleReviewPanels()[$processingLogId]['questions'] ?? [] as $open) {
            if (is_array($open) && ($open['question_id'] ?? null) === $questionId) {
                $question = $open;
            }
        }

        if (! is_array($question)) {
            $this->error('This question is no longer open.');

            return;
        }

        $alternatives = array_values(array_filter(is_array($question['alternatives'] ?? null) ? $question['alternatives'] : [], 'is_array'));
        $supporting = array_map(intval(...), (array) ($question['supporting_slots'] ?? []));
        sort($supporting);
        $proposed = array_values(array_filter($alternatives, static function (array $alternative) use ($supporting): bool {
            $slots = array_map(intval(...), (array) ($alternative['slots'] ?? []));
            sort($slots);

            return $slots === $supporting;
        }));
        $section = ($proposed[0] ?? $alternatives[0] ?? [])['section'] ?? [
            'type' => $question['type'] ?? ServiceSectionType::Other->value,
            'start_time' => $question['start_time'] ?? 0,
            'end_time' => $question['end_time'] ?? 0,
        ];

        $this->ensembleCorrections[$questionId] = [$this->correctionRow(is_array($section) ? $section : [])];
    }

    public function addEnsembleCorrectionRow(string $questionId): void
    {
        $this->authorizeAdmin();

        $rows = $this->ensembleCorrections[$questionId] ?? [];
        $last = end($rows);
        $start = is_array($last) ? $last['end'] : '';
        $this->ensembleCorrections[$questionId][] = [
            'type' => ServiceSectionType::Other->value,
            'start' => $start,
            'end' => $start,
            'reference' => '',
            'song_title' => '',
        ];
    }

    public function removeEnsembleCorrectionRow(string $questionId, int $index): void
    {
        $this->authorizeAdmin();

        $rows = $this->ensembleCorrections[$questionId] ?? [];
        unset($rows[$index]);
        $this->ensembleCorrections[$questionId] = array_values($rows);
    }

    /**
     * Owner question id => the reading or prayer question it settles, for each pair whose answers
     * are one decision ({@see EnsembleQuestionFocus::settlesStretch()}), as the export pairs them.
     *
     * @param  list<array<string, mixed>>  $questions
     * @return array<string, string>
     */
    private function questionsSettledTogether(array $questions): array
    {
        $pairs = [];
        $taken = [];

        foreach ($questions as $owner) {
            foreach ($questions as $inner) {
                $ownerId = (string) ($owner['question_id'] ?? '');
                $innerId = (string) ($inner['question_id'] ?? '');

                if ($ownerId !== '' && $innerId !== '' && ! isset($taken[$ownerId]) && ! isset($taken[$innerId])
                    && EnsembleQuestionFocus::settlesStretch($owner, $inner)) {
                    $pairs[$ownerId] = $innerId;
                    $taken[$ownerId] = $taken[$innerId] = true;
                }
            }
        }

        return $pairs;
    }

    /**
     * What each preview can play: the archived service recording on the recording clock, or
     * else the section's prepared clip, which starts partway through the recording and cannot
     * supply anything outside itself.
     *
     * @param  list<array<string, mixed>>  $previews
     * @param  array{url: string, video: bool, start: float, end: float}|null  $clip
     * @return array{url: ?string, video: bool, offset: float, bounds: array{0: float, 1: float|null}, source: string, previews: list<array<string, mixed>>}
     */
    private function ensemblePlayer(array $previews, ?string $serviceAudioUrl, ?array $clip): array
    {
        if ($serviceAudioUrl !== null) {
            return [
                'url' => $serviceAudioUrl,
                'video' => false,
                'offset' => 0.0,
                'bounds' => [0.0, null],
                'source' => 'recording',
                'previews' => array_map(static fn (array $preview): array => [...$preview, 'playable' => true, 'note' => null], $previews),
            ];
        }

        if ($clip === null) {
            return [
                'url' => null,
                'video' => false,
                'offset' => 0.0,
                'bounds' => [0.0, null],
                'source' => 'none',
                'previews' => array_map(static fn (array $preview): array => [
                    ...$preview,
                    'playable' => false,
                    'note' => 'There’s no recording to play for this part of the service. Judge from the transcript.',
                ], $previews),
            ];
        }

        return [
            'url' => $clip['url'],
            'video' => $clip['video'],
            'offset' => $clip['start'],
            'bounds' => [$clip['start'], $clip['end']],
            'source' => 'clip',
            'previews' => array_map(static function (array $preview) use ($clip): array {
                $start = max((float) $preview['start'], $clip['start']);
                $end = min((float) $preview['end'], $clip['end']);
                $covers = $clip['start'] <= (float) $preview['from'] && $clip['end'] >= (float) $preview['to'];

                return [
                    ...$preview,
                    'start' => $start,
                    'end' => $end,
                    'playable' => $end > $start,
                    'note' => match (true) {
                        $end <= $start => sprintf(
                            'The prepared clip runs from %s to %s, so it doesn’t include this part of the recording, and the full recording isn’t archived. Judge from the transcript.',
                            ServiceTimestamp::format(round($clip['start'])),
                            ServiceTimestamp::format(round($clip['end'])),
                        ),
                        ! $covers => sprintf(
                            'Only part of this can be played: the prepared clip runs from %s to %s.',
                            ServiceTimestamp::format(round($clip['start'])),
                            ServiceTimestamp::format(round($clip['end'])),
                        ),
                        default => null,
                    },
                ];
            }, $previews),
        ];
    }

    /**
     * @param  array<string, mixed>  $section
     * @return array{type: string, start: string, end: string, reference: string, song_title: string}
     */
    private function correctionRow(array $section): array
    {
        return [
            'type' => (string) ($section['type'] ?? ServiceSectionType::Other->value),
            'start' => ServiceTimestamp::format((float) ($section['start_time'] ?? 0)),
            'end' => ServiceTimestamp::format((float) ($section['end_time'] ?? 0)),
            'reference' => (string) ($section['reading_reference'] ?? $section['sermon_reference'] ?? ''),
            'song_title' => (string) ($section['song_title'] ?? ''),
        ];
    }

    /**
     * The correction rows as full sections; no rows means the claim is not there.
     *
     * @return list<array<string, mixed>>
     */
    private function ensembleCorrectionSections(string $questionId): array
    {
        $sections = [];

        foreach ($this->ensembleCorrections[$questionId] ?? [] as $number => $row) {
            $label = 'Row '.($number + 1);
            $type = ServiceSectionType::tryFrom($row['type']);
            $start = ServiceTimestamp::parse($row['start']);
            $end = ServiceTimestamp::parse($row['end']);

            if ($type === null) {
                throw new \InvalidArgumentException("{$label}: choose what this section is.");
            }

            if ($start === null || $end === null || $end <= $start) {
                throw new \InvalidArgumentException("{$label}: enter a start before the end, as h:mm:ss, m:ss or seconds.");
            }

            $reference = trim($row['reference']);
            $songTitle = trim($row['song_title']);
            $sections[] = [
                'type' => $type->value,
                'title' => null,
                'start_time' => $start,
                'end_time' => $end,
                'confidence' => 1.0,
                'song_title' => $type === ServiceSectionType::Song && $songTitle !== '' ? $songTitle : null,
                'reading_reference' => $type === ServiceSectionType::BibleReading && $reference !== '' ? $reference : null,
                'sermon_reference' => $type === ServiceSectionType::Sermon && $reference !== '' ? $reference : null,
            ];
        }

        return $sections;
    }

    public function startEditingOrderOfService(): void
    {
        $this->authorizeAdmin();

        $this->form->setChurchService($this->churchService);
        $this->edit = true;
    }

    public function cancelEditingOrderOfService(): void
    {
        $this->authorizeAdmin();

        $this->form->setChurchService($this->churchService);
        $this->resetErrorBag('form.items');
        $this->edit = false;
    }

    public function confirmRunSegment(int $processingLogId, int $segmentId): void
    {
        $this->authorizeAdmin();

        $processingLog = MediaProcessingLog::query()->find($processingLogId);
        if (! $processingLog instanceof MediaProcessingLog) {
            $this->error('Processing run not found.');

            return;
        }

        if (! $this->processingLogMatchesService($processingLog)) {
            $this->error('Selected run does not belong to this service.');

            return;
        }

        if (! $processingLog->requiresManualSermonReview()) {
            $this->error('This run is not awaiting sermon-segment confirmation.');

            return;
        }

        /** @var User $user */
        $user = Auth::user();

        try {
            app(ConfirmLivestreamSermonSegment::class)->execute(
                $processingLog->processing_id,
                $segmentId,
                $user
            );
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return;
        }

        $this->success('Sermon segment confirmed. Processing will resume shortly.');
    }

    public function selectAllPendingEvidence(): void
    {
        $this->authorizeAdmin();

        $this->selectedProposals = $this->evidenceProposals()
            ->mapWithKeys(fn (ChurchServiceMergeProposal $proposal): array => [$proposal->id => true])
            ->all();
    }

    public function reviewSelectedEvidence(): void
    {
        $this->authorizeAdmin();

        $latestProposalId = (int) ($this->evidenceProposals()->max('id') ?? 0);

        if ($latestProposalId > $this->loadedProposalMaxId) {
            $this->error('New evidence arrived after this screen loaded. Reload before submitting your review.');

            return;
        }

        $validated = $this->validate([
            'selectedProposals' => ['array'],
            'selectedProposals.*' => ['boolean'],
            'proposalResolutions' => ['array'],
            'proposalResolutions.*' => ['nullable', Rule::in(['accepted', 'rejected', 'replaced'])],
            'evidenceReviewItems' => ['array'],
            'evidenceReviewItems.*.included' => ['boolean'],
            'evidenceReviewItems.*.rationale' => ['nullable', 'string', 'max:2000'],
            'evidenceReviewItems.*.selected_assertion_id' => ['nullable', 'integer'],
            'evidenceReviewItems.*.type' => ['required', 'string', 'max:50'],
            'evidenceReviewItems.*.section_type' => ['nullable', 'string', 'max:50'],
            'evidenceReviewItems.*.title' => ['required', 'string', 'max:255'],
            'evidenceReviewItems.*.source_title' => ['nullable', 'string', 'max:255'],
            'evidenceReviewItems.*.song_id' => ['nullable', 'integer'],
            'evidenceReviewItems.*.song_canonical_key' => ['nullable', 'string', 'max:255'],
            'evidenceReviewItems.*.scripture_reference' => ['nullable', 'string', 'max:255'],
            'evidenceReviewItems.*.occurrence_state' => [
                'nullable',
                Rule::in(['planned_only', 'observed_only', 'planned_and_observed', 'manually_confirmed']),
            ],
            'evidenceSummary' => ['nullable', 'string'],
            'evidenceNotices' => ['required', 'json'],
            'evidenceChapterMarkers' => ['required', 'json'],
        ]);

        $proposalIds = [];

        foreach ($this->selectedProposals as $proposalId => $selected) {
            if ($selected) {
                $proposalIds[] = (int) $proposalId;
            }
        }

        $hasPendingProposals = $this->evidenceProposals()->isNotEmpty();

        // A service with nothing pending still needs a way to record its manual
        // revision, so an empty selection is only an error when there is something
        // to select. Otherwise the reviewer is silently locked out of the workbench.
        if ($proposalIds === [] && $hasPendingProposals) {
            $this->addError('selectedProposals', 'Select at least one proposal to review.');

            return;
        }

        $items = $this->evidenceReviewItems;

        $notices = json_decode($this->evidenceNotices, true, flags: JSON_THROW_ON_ERROR);
        $chapterMarkers = json_decode($this->evidenceChapterMarkers, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($notices) || ! is_array($chapterMarkers)) {
            $this->addError('evidenceNotices', 'Notices and chapter markers must be JSON arrays.');

            return;
        }

        $userId = is_numeric(Auth::id()) ? (int) Auth::id() : 0;
        $result = app(ReviewChurchServiceEvidence::class)->execute(
            $this->churchService,
            $proposalIds,
            $this->proposalResolutions,
            $items,
            [
                'summary' => filled($this->evidenceSummary) ? $this->evidenceSummary : null,
                'notices' => $notices,
                'chapter_markers' => $chapterMarkers,
            ],
            $userId,
            $this->loadedCanonicalRevision,
            $this->loadedCanonicalHash,
        );

        if (! $result->applied) {
            $this->error($result->reason);

            return;
        }

        $this->churchService = ChurchService::query()
            ->whereKey($result->churchService->getKey())
            ->withOrderedItems(withSong: true)
            ->firstOrFail();
        $this->seedEvidenceReview();
        $this->success(
            $result->churchService->needs_review
                ? 'Selected evidence saved. Remaining proposals still need review.'
                : 'Selected evidence reviewed. Source records and proposal history were preserved.',
        );
    }

    public function retryRecording(int $processingLogId, RetryFailedRecording $retryFailedRecording): void
    {
        $this->authorizeAdmin();

        $processingLog = MediaProcessingLog::query()->find($processingLogId);

        if (! $processingLog instanceof MediaProcessingLog || ! $this->processingLogMatchesService($processingLog)) {
            $this->error('This recording does not belong to this service.');

            return;
        }

        $result = $retryFailedRecording->execute($processingLog, (int) Auth::id());

        if ($result->success) {
            $this->success('Processing has started again.');
        } else {
            $this->error($result->message);
        }
    }

    public function deleteUpload(int $processingLogId): Redirector|RedirectResponse|null
    {
        $this->authorizeAdmin();

        $processingLog = MediaProcessingLog::query()->find($processingLogId);
        if (! $processingLog instanceof MediaProcessingLog) {
            $this->error('Processing run not found.');

            return null;
        }

        if (! $this->processingLogMatchesService($processingLog)) {
            $this->error('Selected run does not belong to this service.');

            return null;
        }

        Log::warning('Media processing log deleted by admin', [
            'admin_id' => auth()->id(),
            'processing_log_id' => $processingLogId,
            'church_service_id' => $this->churchService->id,
        ]);

        try {
            $result = app(DeleteLivestreamUpload::class)->execute($processingLog);
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return null;
        }

        if (in_array($this->churchService->id, $result['deleted_service_ids'], true)) {
            return $this->success(
                'Broken livestream upload deleted. The empty projected service was removed too.',
                route('admin.services.index')
            );
        }

        $this->churchService = $this->churchService->fresh([
            'items' => fn ($query) => $query
                ->with('song:id,title')
                ->orderBy('position')
                ->orderBy('id'),
        ]) ?? $this->churchService;

        $sermonLabel = $result['deleted_sermons'] === 1 ? 'sermon' : 'sermons';
        $itemLabel = $result['deleted_projected_items'] === 1 ? 'projected item' : 'projected items';

        $this->success(sprintf(
            'Broken livestream upload deleted. Removed %d %s and %d %s.',
            $result['deleted_sermons'],
            $sermonLabel,
            $result['deleted_projected_items'],
            $itemLabel,
        ));

        return null;
    }

    public function confirmNoSermon(int $processingLogId): void
    {
        $this->authorizeAdmin();

        $log = MediaProcessingLog::query()->findOrFail($processingLogId);

        if (! $this->processingLogMatchesService($log)) {
            abort(404);
        }

        try {
            app(ConfirmNoSermon::class)->execute($log, $this->noSermonExplanation[$processingLogId] ?? '', (int) Auth::id());
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return;
        }

        unset($this->noSermonExplanation[$processingLogId]);
        $this->success('Recorded as a service with no sermon. The run is finishing.');
    }

    private function processingLogMatchesService(MediaProcessingLog $processingLog): bool
    {
        return app(ChurchServiceProcessingRunQuery::class)->matchesService($processingLog, $this->churchService);
    }

    private function seedEvidenceReview(): void
    {
        $proposals = $this->evidenceProposals();
        $latestProposal = $proposals->sortByDesc('id')->first();

        $this->loadedCanonicalRevision = $this->churchService->canonical_revision;
        $this->loadedCanonicalHash = $this->churchService->canonical_hash;
        $this->loadedProposalMaxId = (int) ($proposals->max('id') ?? 0);
        $this->selectedProposals = $proposals
            ->mapWithKeys(fn (ChurchServiceMergeProposal $proposal): array => [$proposal->id => true])
            ->all();
        $this->proposalResolutions = $proposals
            ->mapWithKeys(fn (ChurchServiceMergeProposal $proposal): array => [$proposal->id => null])
            ->all();

        $proposedItems = $latestProposal instanceof ChurchServiceMergeProposal
            ? $latestProposal->proposed_items
            : $this->churchService->items->map->toArray()->all();
        $assertions = $proposals
            ->flatMap(function (ChurchServiceMergeProposal $proposal) {
                $sourceRecord = $proposal->triggerSourceRecord;

                return $sourceRecord?->assertions->all() ?? [];
            })
            ->keyBy(fn (ChurchServiceItemAssertion $assertion): string => mb_strtolower($assertion->title));

        $this->evidenceReviewItems = [];

        foreach ($proposedItems as $item) {
            $assertion = $assertions->get(mb_strtolower((string) ($item['title'] ?? '')));
            $this->evidenceReviewItems[] = [
                ...$item,
                'included' => true,
                'rationale' => '',
                'selected_assertion_id' => $assertion?->id,
            ];
        }
        $this->evidenceSummary = $this->churchService->summary ?? '';
        $this->evidenceNotices = json_encode($this->churchService->notices ?? [], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $this->evidenceChapterMarkers = json_encode(
            $this->churchService->chapter_markers ?? [],
            JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Only pending proposals: a stale one was superseded by a newer source revision, the review
     * action refuses it, and the inbox does not count it, so it has no question to ask here.
     *
     * @return Collection<int, ChurchServiceMergeProposal>
     */
    private function evidenceProposals(): Collection
    {
        return ChurchServiceMergeProposal::query()
            ->whereBelongsTo($this->churchService)
            ->where('status', ChurchServiceProposalStatus::Pending)
            ->with([
                'triggerSourceRecord.assertions' => fn ($query) => $query
                    ->with('song:id,title')
                    ->orderBy('source_position')
                    ->orderBy('id'),
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    protected function churchServiceForPlannedItems(): ?ChurchService
    {
        return $this->churchService;
    }

    protected function inboundEmailIdForPlannedItems(): ?int
    {
        return null;
    }

    protected function planKeyForPlannedItems(): ?string
    {
        return null;
    }

    protected function afterPlannedItemsSaved(ChurchService $churchService, bool $wasCreated): mixed
    {
        $this->churchService = ChurchService::query()
            ->whereKey($churchService->getKey())
            ->withOrderedItems(withSong: true)
            ->firstOrFail();

        $this->form->setChurchService($this->churchService);
        $this->edit = false;
        $this->success('Service updated');

        return null;
    }
}
