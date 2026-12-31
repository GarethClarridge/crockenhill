<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\RotaDateRange;
use App\Enums\RecordingAvailability;
use App\Enums\SermonService;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Presenters\RotaServiceRecordPresenter;
use Illuminate\Database\Eloquent\Builder;

/**
 * The dates from today on that already have a recording of the morning or evening service, so that what
 * was planned for them stays put (#1604). In practice that is today. It finds the same recordings as
 * {@see RotaServiceRecordPresenter}, for every date at once.
 */
class RecordedRotaDates
{
    /** @return list<string> As Y-m-d */
    public function for(SermonService $service): array
    {
        $today = RotaDateRange::today()->toDateString();
        $sermons = Sermon::query()
            ->where('service', $service)
            ->whereDate('date', '>=', $today)
            ->where(fn (Builder $query) => $query->whereNull('recording_availability')->orWhere('recording_availability', '!=', RecordingAvailability::NoRecording))
            ->pluck('date');
        $uploads = MediaProcessingLog::query()
            ->where('extracted_service', $service)
            ->whereDate('extracted_date', '>=', $today)
            ->pluck('extracted_date');
        $services = ChurchService::query()
            ->where('service', $service)
            ->whereDate('date', '>=', $today)
            ->where(fn (Builder $query) => $query
                ->whereIn('id', MediaProcessingLog::query()->select('church_service_id')->whereNotNull('church_service_id'))
                ->orWhereNotNull('import_metadata->livestream_projection->processing_id')
                ->orWhereHas('items', fn (Builder $query) => $query->whereNotNull('livestream_processing_id')))
            ->pluck('date');

        return array_values($sermons->concat($uploads)->concat($services)->map(fn ($date): string => $date->toDateString())->unique()->all());
    }
}
