<?php

declare(strict_types=1);

namespace App\Queries;

use App\Enums\ProcessingStatus;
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
                        in_array($run->status, [ProcessingStatus::Pending, ProcessingStatus::Started], true) => 'Waiting to be processed',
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
            ->get(['id', 'title', 'livestream_processing_id', 'audio_file_path', 'video_file_path']);
    }

    /**
     * A sermon cut from a whole service names its run. Any other holds a file that its run holds too, whether or
     * not that run finished. An old one whose files have moved is taken to come from the last run to make it.
     */
    private function sermonRunId(Sermon $sermon): ?int
    {
        if (filled($sermon->livestream_processing_id)) {
            return MediaProcessingLog::query()->where('processing_id', $sermon->livestream_processing_id)->value('id');
        }

        $runs = MediaProcessingLog::query()->where('sermon_id', $sermon->id)->latest('id')
            ->get(['id', 'source_file_path', 'audio_file_path', 'video_file_path']);
        $files = array_filter([$sermon->audio_file_path, $sermon->video_file_path]);

        return ($runs->first(fn (MediaProcessingLog $run): bool => array_intersect(
            $files,
            array_filter([$run->source_file_path, $run->audio_file_path, $run->video_file_path]),
        ) !== []) ?? $runs->first())?->id;
    }
}
