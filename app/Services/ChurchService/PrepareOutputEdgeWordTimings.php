<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Contracts\ServiceTranscriptionInterface;
use App\Data\ChurchServiceTranscript;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Exceptions\TranscriptionCapabilityUnavailable;
use App\Jobs\ClassifyServiceAudio;
use App\Models\MediaProcessingLog;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Media\Audio\ServiceAudioWindowExtractor;
use App\Services\Processing\StorageAdapterHelper;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class PrepareOutputEdgeWordTimings
{
    public function __construct(
        private OutputEdgeWordTimings $evidence,
        private ServiceTranscriptionInterface $transcription,
        private ServiceAudioWindowExtractor $extractor,
        private ServiceArtifactStorage $artifacts,
        private StorageAdapterHelper $storage,
    ) {}

    /**
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  array<string, array{start: float, end: float, window_rule?: string, word_timing?: string}>  $extraWindows  Decoded with the spans' own, keyed by kind (a spoken start's lead-in, J2)
     * @return array{windows: int, decoded: int, compute_seconds: float}
     */
    public function prepare(MediaProcessingLog $log, array $spans, ?ChurchServiceTranscript $transcript = null, array $extraWindows = []): array
    {
        return $this->prepareWindows($log, [...$this->windows($log, $spans, $transcript), ...$extraWindows]);
    }

    /**
     * @param  array<string, array{start: float, end: float, window_rule?: string, word_timing?: string}>  $windows
     * @return array{windows: int, decoded: int, compute_seconds: float, unavailable?: list<array{window: string, provider: string, reason: string}>}
     *                                                                                                                                                A window the provider cannot decode as asked is listed under `unavailable` and left unbanked, which every reader already treats as missing evidence.
     */
    public function prepareWindows(MediaProcessingLog $log, array $windows): array
    {
        $pending = [];
        foreach ($windows as $kind => $window) {
            try {
                $this->evidence->read($log, $window);
            } catch (OutputEdgeTimingsMissing) {
                $pending[$kind] = $window;
            }
        }
        $summary = ['windows' => count($windows), 'decoded' => count($pending), 'compute_seconds' => 0.0];
        if ($pending === []) {
            return $summary;
        }
        $audio = ClassifyServiceAudio::recordedAudio($log);
        if ($audio === null) {
            throw new RuntimeException('edge_word_timings_source_missing: no archived service audio');
        }
        $local = $this->storage->downloadToTemp($audio['path'], $audio['disk'], 'local', 'temp/output-edge-words');
        try {
            foreach ($pending as $kind => $window) {
                $started = microtime(true);
                try {
                    [$words, $clipStart, $unusable] = $this->decode($local, $log->processing_id, $window);
                } catch (TranscriptionCapabilityUnavailable $refusal) {
                    $summary['unavailable'][] = ['window' => $kind, 'provider' => $refusal->provider, 'reason' => $refusal->getMessage()];
                    Log::warning('Edge window unavailable: the transcription provider cannot decode it as asked', [
                        'processing_id' => $log->processing_id, 'window' => $kind, 'start' => $window['start'], 'end' => $window['end'],
                        'provider' => $refusal->provider, 'reason' => $refusal->getMessage()]);

                    continue;
                }
                foreach ($words as &$word) {
                    $word['start'] += $clipStart;
                    $word['end'] += $clipStart;
                    if (isset($word['aligned_end'])) {
                        $word['aligned_end'] += $clipStart;
                    }
                }
                unset($word);
                $compute = microtime(true) - $started;
                $identity = $this->evidence->identity($log, $window);
                $this->artifacts->putJson($log->processing_id, $kind, ['identity' => $identity, 'words' => $words,
                    'clip_start' => $clipStart, 'unusable' => $unusable,
                    'compute_seconds' => $compute, 'recorded_at' => now()->toIso8601String()], ['model' => $identity['model']]);
                $summary['compute_seconds'] += $compute;
            }
        } finally {
            if ($this->storage->isS3CompatibleDisk(Storage::disk($audio['disk']))) {
                $this->storage->cleanupTempFile($local);
            }
        }

        return $summary;
    }

    /**
     * Change the context on each retry. The cache key remains the requested window. When no retry passes, the first
     * decode is kept and marked, so that a cut its bad times could not have placed is not held for them.
     *
     * @param  array{start:float,end:float,window_rule?:string,word_timing?:string,spoken_start?:bool,cues?:list<array{text:string}>}  $window
     * @return array{list<array{start:float,end:float,word:string,aligned_end?:float}>,float,bool}
     */
    private function decode(string $local, string $processingId, array $window): array
    {
        $start = $window['start'];
        $retry = ($window['window_rule'] ?? null) === OutputEdgeWordTimings::SPOKEN_RETRY;
        $original = [];
        foreach ($retry ? [3, 6, 9] : [0, 3, 6, 9] as $shift) {
            // At the beginning of a recording add context on the right instead.
            $from = max(0.0, $start - $shift);
            $until = $window['end'] + max(0.0, $shift - $start);
            $clip = $this->extractor->extract($local, $from, $until, $processingId);
            try {
                $words = isset($window['word_timing'])
                    ? $this->transcription->transcribeEdgeWindow($clip, aligned: true)
                    : $this->transcription->transcribeEdgeWindow($clip);
            } finally {
                $this->extractor->delete($clip);
            }
            if ($shift === 0) {
                if (! OutputEdgeWordTimings::impossibleOpening($words, retry: true)) {
                    return [$words, $start, false];
                }
                // Spoken openings use a separate retry so the sound check can guard a later start.
                if ($window['spoken_start'] ?? false) {
                    return [$words, $start, true];
                }
                $original = $words;

                continue;
            }
            $overlap = array_values(array_filter($words, static fn (array $word): bool => $word['end'] >= $start - $from && $word['start'] <= $window['end'] - $from));
            if (OutputEdgeWordTimings::impossibleOpening($overlap, retry: true)) {
                continue;
            }
            $inside = array_values(array_filter($words, static fn (array $word): bool => $word['start'] >= $start - $from && $word['end'] <= $window['end'] - $from));
            // For other edges require the same tokens, including sound descriptions.
            $retained = $retry
                ? OutputEdgeWordTimings::retainsOpening($inside, $window['cues'][0]['text'] ?? '')
                : array_column($inside, 'word') === array_column($original, 'word');
            if ($retained) {
                return [$inside, $from, false];
            }
        }

        return [$original, $start, true];
    }

    /** @param list<array{start_time: float, end_time: float}> $spans
     * @return array<string, array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, between?: true}>
     */
    public function windows(MediaProcessingLog $log, array $spans, ?ChurchServiceTranscript $transcript = null): array
    {
        $cues = $transcript->cues ?? $this->evidence->cues($log);
        $levels = app(OutputEdgeDecodeWindow::class)->levels($log);
        $windows = [];
        foreach ($spans as $span) {
            foreach ($span as $edge) {
                foreach ([$this->evidence->timingWindow($cues, $edge, $log->duration),
                    $this->evidence->window($cues, $edge, $log->duration, $log, $levels)] as $window) {
                    if ($window !== null) {
                        $windows[$this->evidence->kind($this->evidence->identity($log, $window))] = $window;
                    }
                }
            }
        }

        return $windows;
    }
}
