<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\LeadingQuietAssessment;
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

        $assessment = $this->assessment->assess($rms, (float) $first['start_time'], (float) $first['end_time'], $this->cues($run), timeline: $this->timeline($run));

        $run->writeProcessingMetadata(static function (array $metadata) use ($assessment): array {
            $metadata['leading_quiet'] = $assessment;

            return $metadata;
        });

        return $assessment['decision'] === 'trimmed' ? $assessment['new_start'] : null;
    }

    /**
     * Every span is judged on its own opening, because a span after a join opens on the quiet between two
     * parts of the recording just as the first can (stage C canary, 2004-12-19: 25 s of room noise after the join).
     *
     * On video a span that starts where the one before it ends keeps its start (`kept_touching_seam`): parts that meet
     * stay whole in the picture (D1), and moving the start opened a gap there that the MP3's list could not match
     * (review finding 5, 2026-11-23). The quiet is still measured and recorded.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments  the plan's spans, in cut order
     * @param  bool  $keepTouchingStarts  the output has a picture, so a seam between parts that meet stays whole
     * @param  list<array{0: float, 1: float}>  $untranscribed  speech nobody could transcribe, which is never trimmed as quiet
     * @return array<int, float> the new start of each span that moves, by span index
     */
    public function forSpans(MediaProcessingLog $run, array $segments, bool $keepTouchingStarts = false, array $untranscribed = []): array
    {
        $rms = $this->rms($run);

        if ($segments === [] || $rms === null) {
            return [];
        }

        $cues = $this->cues($run);
        $timeline = $this->timeline($run);
        $assessments = array_map(function (array $span, int $index) use ($rms, $cues, $timeline, $segments, $keepTouchingStarts, $untranscribed): array {
            $assessment = $this->assessment->assess($rms, (float) $span['start_time'], (float) $span['end_time'], $cues, $untranscribed, $timeline);
            $meetsBefore = $index > 0 && abs((float) $segments[$index - 1]['end_time'] - (float) $span['start_time']) < 0.001;

            return $keepTouchingStarts && $meetsBefore && $assessment['decision'] === 'trimmed'
                ? [...$assessment, 'decision' => 'kept_touching_seam', 'new_start' => null]
                : $assessment;
        }, $segments, array_keys($segments));

        $run->writeProcessingMetadata(static function (array $metadata) use ($assessments): array {
            $metadata['leading_quiet'] = $assessments[0];
            $metadata['leading_quiet_spans'] = $assessments;

            return $metadata;
        });

        $starts = [];

        foreach ($assessments as $index => $assessment) {
            if ($assessment['decision'] === 'trimmed' && $assessment['new_start'] !== null) {
                $starts[$index] = $assessment['new_start'];
            }
        }

        return $starts;
    }

    private function timeline(MediaProcessingLog $run): ?AudioTimeline
    {
        return (new OutputEdgeEvidence($run, timings: $this->transcript))->timeline();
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
