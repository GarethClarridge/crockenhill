<?php

declare(strict_types=1);

namespace App\Queries;

use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Support\ChurchServiceRunMatcher;

/**
 * Every recording uploaded for a service, and what the service takes from each: its sermon, its songs or nothing.
 */
class ServiceRecordingsQuery
{
    public function __construct(
        private readonly ChurchServiceRunMatcher $runMatcher,
    ) {}

    /**
     * @return list<array{id: int, filename: string|null, uploaded: string|null, used_for: list<string>, unused: string|null}>
     */
    public function forService(ChurchService $service): array
    {
        $fallbackProcessingIds = $this->runMatcher->fallbackProcessingIdsForService($service);
        $sermonTitles = [];

        foreach ($this->sermons($service) as $sermon) {
            $runId = $this->sermonRunId($sermon);

            if ($runId !== null) {
                $sermonTitles[$runId][] = "The sermon “{$sermon->title}”";
            }
        }

        $songRuns = $service->items
            ->filter(fn (ChurchServiceItem $item): bool => $item->semanticSectionType() === ServiceSectionType::Song)
            ->pluck('livestream_processing_id')
            ->filter()
            ->countBy();

        return array_values(MediaProcessingLog::query()
            ->where(fn ($query) => $query
                ->where(fn ($query) => $this->runMatcher->applyMatchClauses($query, $service, $fallbackProcessingIds))
                ->orWhereIn('id', array_keys($sermonTitles)))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(function (MediaProcessingLog $run) use ($sermonTitles, $songRuns): array {
                $songs = (int) $songRuns->get($run->processing_id, 0);
                $usedFor = [
                    ...($sermonTitles[$run->id] ?? []),
                    ...($songs === 0 ? [] : [$songs === 1 ? '1 song' : "{$songs} songs"]),
                ];

                return [
                    'id' => $run->id,
                    'filename' => $run->original_filename,
                    'uploaded' => $run->created_at?->format('j F Y, H:i'),
                    'used_for' => $usedFor,
                    'unused' => match (true) {
                        $usedFor !== [] => null,
                        $run->status->isInProgress() => 'Still being processed',
                        $run->requiresManualSermonReview() => 'Waiting for your review',
                        default => 'Not used for the sermon or songs',
                    },
                ];
            })
            ->all());
    }

    /**
     * @return iterable<Sermon>
     */
    private function sermons(ChurchService $service): iterable
    {
        return Sermon::query()
            ->whereDate('date', $service->date)
            ->where('service', $service->service)
            ->where('content_type', TalkType::Sermon)
            ->orderBy('id')
            ->get(['id', 'title', 'livestream_processing_id']);
    }

    /**
     * A sermon from a video or a whole service names its run. One from a sound file does not, so it is the last
     * run to finish making it. A run that finished without replacing the sermon can only have been a video.
     */
    private function sermonRunId(Sermon $sermon): ?int
    {
        $runs = MediaProcessingLog::query();

        return filled($sermon->livestream_processing_id)
            ? $runs->where('processing_id', $sermon->livestream_processing_id)->value('id')
            : $runs->where('sermon_id', $sermon->id)->completed()->latest('id')->value('id');
    }
}
