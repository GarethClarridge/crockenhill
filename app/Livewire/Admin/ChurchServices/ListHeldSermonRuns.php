<?php

declare(strict_types=1);

namespace App\Livewire\Admin\ChurchServices;

use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithFilterableListing;
use App\Livewire\Traits\WithSortableListing;
use App\Models\MediaProcessingLog;
use App\Queries\ReviewInboxQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Every run held for sermon review, oldest service first. The hub's inbox shows only the newest
 * {@see ReviewInboxQuery::SOURCE_CAP} of each source, so older held runs were unreachable until
 * newer ones were resolved (service review backlog plan, slice 1).
 */
class ListHeldSermonRuns extends Component
{
    use WithAdminAuthorization;
    use WithFilterableListing;
    use WithPagination;
    use WithSortableListing;

    public const PER_PAGE = 25;

    protected const DEFAULT_SORT_COLUMN = 'extracted_date';

    protected const DEFAULT_SORT_DIRECTION = 'asc';

    protected const ALLOWED_SORT_COLUMNS = ['extracted_date', 'updated_at'];

    /** Short names for the hold reasons; any other code is shown humanised. */
    private const REASON_LABELS = [
        'sermon_composition_review' => 'Sermon composition',
        MediaProcessingLog::EXCLUSION_REASON_SOURCE_AUDIO_SILENT => 'Silent recording',
        MediaProcessingLog::REVIEW_REASON_SERMON_REPLACEMENT => 'Service already has a recording',
        'service_structure_ensemble_review' => 'Ensemble disagreement',
        'llm_structure_validation_failed' => 'Structure failed validation',
        'sermon_section_content_held' => 'Sermon section held',
        'unplaced_content_hold' => 'Unplaced content hold',
        'sermon_recut_much_shorter' => 'Re-cut much shorter',
        'multiple_qualifying_speech_blocks' => 'Several sermon-length speech blocks',
        'no_qualifying_speech_block' => 'No sermon-length speech block',
    ];

    /** The stored reason, read without hydrating the run's metadata, which can exceed the sort buffer. */
    private const REASON_CODE_SQL = "JSON_UNQUOTE(JSON_EXTRACT(processing_metadata, '$.manual_review.reason_code'))";

    private const REASON_MESSAGE_SQL = "JSON_UNQUOTE(JSON_EXTRACT(processing_metadata, '$.manual_review.reason_message'))";

    #[Url(except: '')]
    public string $reasonFilter = '';

    public string $sortBy = self::DEFAULT_SORT_COLUMN;

    public string $sortDirection = self::DEFAULT_SORT_DIRECTION;

    /**
     * @return array<string, mixed>
     */
    protected function filterProperties(): array
    {
        return ['reasonFilter' => ''];
    }

    public function render(): View
    {
        $this->sanitizeSorting();
        $this->computeHasFilters();

        $runs = $this->held()
            ->select(['id', 'processing_id', 'church_service_id', 'extracted_date', 'extracted_service', 'error_message', 'updated_at'])
            ->selectRaw(self::REASON_CODE_SQL.' as reason_code')
            ->selectRaw(self::REASON_MESSAGE_SQL.' as reason_message')
            ->when($this->reasonFilter !== '', fn (Builder $query): Builder => $query->whereRaw(self::REASON_CODE_SQL.' = ?', [$this->reasonFilter]))
            ->orderBy($this->sortBy, $this->sortDirection === 'desc' ? 'desc' : 'asc')
            ->orderBy('extracted_service')
            ->orderBy('id')
            ->paginate(self::PER_PAGE);

        /**
         * Only these runs have a segment to choose; every other hold is answered on its service
         * page, so its row sends the reviewer there rather than to a page with no button.
         */
        $choiceRunIds = MediaProcessingLog::query()
            ->offeringSermonSegmentChoice()
            ->whereIn('id', $runs->getCollection()->modelKeys())
            ->pluck('id')
            ->all();

        $runs->getCollection()->each(function (MediaProcessingLog $run) use ($choiceRunIds): void {
            $run->setAttribute('offers_segment_choice', in_array($run->id, $choiceRunIds, true));
        });

        $reasonCounts = $this->held()
            ->toBase()
            ->selectRaw(self::REASON_CODE_SQL.' as reason_code, count(*) as runs')
            ->groupBy('reason_code')
            ->orderByDesc('runs')
            ->pluck('runs', 'reason_code')
            ->map(fn (mixed $runs): int => (int) $runs)
            ->all();

        return view('livewire.admin.church-services.list-held-sermon-runs', [
            'runs' => $runs,
            'total' => array_sum($reasonCounts),
            'reasonOptions' => collect($reasonCounts)
                ->map(fn (int $runs, string $code): array => ['id' => $code, 'name' => self::reasonLabel($code)." ({$runs})"])
                ->values()
                ->all(),
            'headers' => [
                ['key' => 'extracted_date', 'label' => 'Service', 'sortable' => true],
                ['key' => 'reason', 'label' => 'Why it is held', 'sortable' => false],
                ['key' => 'updated_at', 'label' => 'Run last changed', 'sortable' => true],
            ],
        ])->layout('layouts.admin', ['title' => 'Held for sermon review', 'heading' => 'Held for sermon review']);
    }

    public static function reasonLabel(?string $code): string
    {
        if ($code === null || $code === '') {
            return 'Held (older run)';
        }

        return self::REASON_LABELS[$code] ?? Str::ucfirst(str_replace('_', ' ', $code));
    }

    /** @return Builder<MediaProcessingLog> */
    private function held(): Builder
    {
        return MediaProcessingLog::query()->awaitingManualSermonReview();
    }
}
