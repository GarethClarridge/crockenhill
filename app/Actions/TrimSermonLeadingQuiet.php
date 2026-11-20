<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\MediaProcessingLog;
use App\Services\Media\Audio\LeadingQuietAssessment;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\Media\Audio\RmsAnalysisService;
use App\Support\ServiceArtifactDisk;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * A cut that opens on many near-silent seconds starts just ahead of the voice instead. The start is moved only
 * here, after the plan is final, and the finding is recorded on the run as `leading_quiet` either way.
 * The sibling of {@see FlagSermonRunsIntoRecordingEnd}, which does the same at the other end.
 */
class TrimSermonLeadingQuiet
{
    public function __construct(
        private readonly LeadingQuietAssessment $assessment,
        private readonly RmsAnalysisService $levels,
        private readonly OutputEdgeWordTimings $transcript,
    ) {}

    /**
     * @param  list<array{start_time: float, end_time: float}>  $segments  the plan's spans, in cut order
     * @return float|null the first span's new start, or null to leave the plan as it is
     */
    public function __invoke(MediaProcessingLog $run, array $segments): ?float
    {
        $first = $segments[0] ?? null;
        $rms = $this->rms($run);

        if ($first === null || $rms === null) {
            return null;
        }

        $assessment = $this->assessment->assess($rms, (float) $first['start_time'], (float) $first['end_time'], $this->cues($run));

        $run->writeProcessingMetadata(static function (array $metadata) use ($assessment): array {
            $metadata['leading_quiet'] = $assessment;

            return $metadata;
        });

        return $assessment['decision'] === 'trimmed' ? $assessment['new_start'] : null;
    }

    /** @return list<array{time: float, rms: float}>|null */
    private function rms(MediaProcessingLog $run): ?array
    {
        $path = $run->rms_log_path;

        if (! is_string($path) || $path === '') {
            return null;
        }

        try {
            $content = Storage::disk(ServiceArtifactDisk::for($path))->get($path);
        } catch (Throwable) {
            return null;
        }

        return is_string($content) ? $this->levels->extractRmsData($content) : null;
    }

    /** @return list<array{start: float, end: float, text: string}> */
    private function cues(MediaProcessingLog $run): array
    {
        try {
            return $this->transcript->cues($run);
        } catch (Throwable) {
            // With no readable words the level alone decides, and the stretch kept ahead of the voice is a second.
            return [];
        }
    }
}
