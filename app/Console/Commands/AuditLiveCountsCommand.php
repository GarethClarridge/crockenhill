<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\ChurchServiceSource;
use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\TalkType;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\Sermon\SermonExposurePolicy;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Takes the live totals that open issues wait for (#1511, #1536, #1405, #1514, #1632, #1507).
 *
 * Read-only. It prints totals only, because its output lands in a public Actions log.
 *
 * Deletion trigger: delete once every one of those totals has been taken on production and
 * recorded on its issue, together with its option in .github/workflows/production-audit.yml.
 */
class AuditLiveCountsCommand extends Command
{
    /** The day the church PC began naming its OpenLP files by time (#1536). */
    private const string TIME_NAMED_FILES_FROM = '2026-10-04';

    protected $signature = 'audit:live-counts';

    protected $description = 'Print the read-only totals that open issues wait for; totals only, nothing is written';

    public function handle(SermonExposurePolicy $exposure): int
    {
        $public = $this->publiclyVisible($this->completedWithoutAudio(), $exposure)->count();

        $this->table(['Total', 'Value'], [
            ['#1511 emails stored as one flat list', (string) $this->flatEmails()],
            ['#1511 held recordings without a recorded status', (string) $this->heldWithoutStatus()],
            ['#1536 OpenLP services filed as other since '.self::TIME_NAMED_FILES_FROM, (string) $this->openLpServicesFiledAsOther()],
            ['#1405 public sermons, completed run and no audio', (string) $public],
            ['#1405 not public sermons, completed run and no audio', (string) ($this->completedWithoutAudio()->count() - $public)],
            ['#1514 services with two or more sermons', (string) $this->servicesWithSeveralSermons()],
            ['#1632 runs excluded as silent', (string) $this->runsExcludedAsSilent()],
            ['#1507 speaker naming', $this->speakerNaming()],
        ]);

        return self::SUCCESS;
    }

    private function flatEmails(): int
    {
        return DB::table('inbound_emails')
            ->whereRaw("JSON_TYPE(JSON_EXTRACT(processing_metadata,'$.parsing.items'))='ARRAY'")
            ->whereRaw("COALESCE(JSON_TYPE(JSON_EXTRACT(processing_metadata,'$.parsing.service_plans')),'NULL')<>'ARRAY'")
            ->count();
    }

    private function heldWithoutStatus(): int
    {
        return DB::table('media_processing_logs')
            ->whereNull('superseded_at')
            ->where('status', ProcessingStatus::Failed->value)
            ->where('current_step', 'manual_review_required')
            ->whereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(processing_metadata,'$.manual_review.status')),'null')='null'")
            ->count();
    }

    private function openLpServicesFiledAsOther(): int
    {
        return ChurchService::query()
            ->where('service', SermonService::Other)
            ->whereDate('date', '>=', self::TIME_NAMED_FILES_FROM)
            ->where(function (Builder $query): void {
                $query->where('source', ChurchServiceSource::OpenLp->value)
                    ->orWhere('original_filename', 'like', '%.osz')
                    ->orWhereHas('sourceRecords', fn (Builder $records): Builder => $records->where('source', ChurchServiceSource::OpenLp));
            })
            ->count();
    }

    /**
     * @return Builder<Sermon>
     */
    private function completedWithoutAudio(): Builder
    {
        $completed = fn (Builder $run): Builder => $run->where('status', ProcessingStatus::Completed);

        return Sermon::query()
            ->whereNull('audio_file_path')
            ->where(fn (Builder $query): Builder => $query
                ->whereHas('processingLogs', $completed)
                ->orWhereHas('livestreamProcessing', $completed));
    }

    /**
     * Published, and of a talk type the public may see: a published members-only talk is not public.
     *
     * @param  Builder<Sermon>  $query
     * @return Builder<Sermon>
     */
    private function publiclyVisible(Builder $query, SermonExposurePolicy $exposure): Builder
    {
        return $query
            ->where('publication_state', SermonPublicationState::Published)
            ->whereIn('content_type', array_filter(TalkType::cases(), $exposure->isTypePublic(...)));
    }

    private function servicesWithSeveralSermons(): int
    {
        $services = Sermon::query()
            ->toBase()
            ->select(['date', 'service'])
            ->where('content_type', TalkType::Sermon->value)
            ->whereNotNull('service')
            ->groupBy('date', 'service')
            ->havingRaw('COUNT(*) > 1');

        return DB::query()->fromSub($services, 'services')->count();
    }

    private function runsExcludedAsSilent(): int
    {
        return MediaProcessingLog::query()
            ->where('processing_metadata->exclusion->reason', MediaProcessingLog::EXCLUSION_REASON_SOURCE_AUDIO_SILENT)
            ->count();
    }

    /**
     * The code no longer has a naming mode, but the server's settings file may still carry one.
     * The config key is gone, so the container's own environment is asked too.
     */
    private function speakerNaming(): string
    {
        if (! (bool) config('media-processing.speaker_identification.enabled', false)) {
            return 'off';
        }

        $mode = config('media-processing.speaker_identification.mode') ?? getenv('SPEAKER_IDENTIFICATION_MODE');

        // Only known words are printed: this lands in a public log.
        return match ($mode) {
            'enforce', 'shadow' => $mode,
            false, '' => 'on, no mode set',
            default => 'on, unrecognised mode',
        };
    }
}
