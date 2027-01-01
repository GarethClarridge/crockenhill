<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Contracts\ServiceTranscriptionInterface;
use App\Exceptions\DenoiserUnavailableException;
use App\Exceptions\TranscriptionCapabilityUnavailable;
use App\Jobs\ClassifyServiceAudio;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\Media\Audio\DeepFilterDenoiser;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Media\Audio\ServiceAudioWindowExtractor;
use App\Services\Processing\StorageAdapterHelper;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Support\MediaProcessingVersion;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The join check, recorded on the run (audio-only plan §14.5b, J5): for each place two parts of the output meet,
 * how much of the time kept there holds no voice, and whether a cut falls inside one.
 *
 * Each cut gets a stretch of {@see self::REACH} seconds either side. The stretch is decoded for words and
 * measured for denoised levels ({@see JoinDenoisedLevels}), both banked on the run so a replay or a capture finds
 * them. They are banked under their own artifact kinds, never `edge-words-`: the song-end rules read every wide edge
 * decode, and a measure that is only recorded must not be able to move a cut.
 *
 * It is recorded only (D2). A failed decode or denoise is written as a failure, never as an empty stretch, and
 * nothing here holds a run. The joins are those of the plan {@see SermonExtractionPlanResolver::resolve()}
 * returns, so the extraction's own late trims of an outer edge are not in it.
 */
class JoinSpeechEvidence
{
    public const string RULE = 'join-check-v1';

    public const string METADATA_KEY = 'join_check';

    public const float REACH = 35.0;

    public function __construct(
        private readonly ServiceTranscriptionInterface $transcription,
        private readonly ServiceAudioWindowExtractor $extractor,
        private readonly ServiceArtifactStorage $artifacts,
        private readonly StorageAdapterHelper $storage,
        private readonly JoinDenoisedLevels $levels,
        private readonly OutputEdgeWordTimings $edgeWords,
        private readonly DeepFilterDenoiser $denoiser,
    ) {}

    /**
     * Where one span ends and the next begins, in plan order.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments
     * @return list<array{end: float, start: float, touching: bool}>
     */
    public static function joins(array $segments): array
    {
        $joins = [];
        for ($index = 1; $index < count($segments); $index++) {
            $end = (float) $segments[$index - 1]['end_time'];
            $start = (float) $segments[$index]['start_time'];
            $joins[] = ['end' => $end, 'start' => $start, 'touching' => abs($end - $start) < 0.001];
        }

        return $joins;
    }

    /**
     * The plan's spans as they stood before J4 split a join: each pair of spans whose adjoining edges the audit says were
     * placed as a split join goes back to the one cut they were split from. The check records the join the plan was
     * OFFERED. Recording the split join instead would leave the next plan no touching join to split, so a re-cut would
     * come out whole and the one after split again.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments
     * @param  list<array<string, mixed>>  $audit  The plan's `cue_edge_widening`
     * @return list<array{start_time: float, end_time: float}>
     */
    public static function withSplitsRestored(array $segments, array $audit): array
    {
        // Re-measuring the shortened opening would lose the evidence for shortening it on the next pass.
        foreach ($audit as $entry) {
            if (($entry['reason'] ?? null) !== EdgeReason::DenoisedOpening->value || ($entry['edge'] ?? null) !== 'start') {
                continue;
            }
            $index = $entry['span_index'] ?? null;
            if (is_int($index) && isset($segments[$index],$entry['original_time'],$entry['time'])
                && abs($segments[$index]['start_time'] - (float) $entry['time']) < 0.001) {
                $segments[$index]['start_time'] = (float) $entry['original_time'];
            }
        }

        $split = static fn (string $edge, float $time): ?int => array_find_key(
            $audit,
            static fn (array $entry): bool => ($entry['reason'] ?? null) === EdgeReason::SplitJoinEdge->value && ($entry['edge'] ?? null) === $edge
                && abs((float) ($entry['time'] ?? -1.0) - $time) < 0.001,
        );
        /** @var array<int, float> $endsAt index of the span whose end goes back to the cut */
        $endsAt = [];
        foreach ($segments as $index => $segment) {
            $next = $segments[$index + 1] ?? null;
            $endEntry = $split('end', (float) $segment['end_time']);
            $startEntry = $next === null ? null : $split('start', (float) $next['start_time']);
            if ($endEntry !== null && $startEntry !== null
                && abs((float) $audit[$endEntry]['original_time'] - (float) $audit[$startEntry]['original_time']) < 0.001) {
                $endsAt[$index] = (float) $audit[$endEntry]['original_time'];
            }
        }

        return array_map(static fn (array $segment, int $index): array => [
            'start_time' => $endsAt[$index - 1] ?? (float) $segment['start_time'],
            'end_time' => $endsAt[$index] ?? (float) $segment['end_time'],
        ], $segments, array_keys($segments));
    }

    /**
     * Banks what a join's cuts need and records the measures on the run.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments
     * @return array{joins: int, decoded: int, measured: int, failures: list<array{window: string, reason: string}>}
     */
    public function record(MediaProcessingLog $run, array $segments): array
    {
        $joins = self::joins($segments);
        /** @var array{joins: int, decoded: int, measured: int, failures: list<array{window: string, reason: string}>} $summary */
        $summary = ['joins' => count($joins), 'decoded' => 0, 'measured' => 0, 'failures' => []];
        if ($joins === []) {
            $this->expire($run);

            return $summary;
        }
        $windows = [];
        foreach ($joins as $join) {
            foreach ([$join['end'], $join['start']] as $cut) {
                $window = $this->window($cut, $run->duration);
                $windows[$window['start'].'|'.$window['end']] = $window;
            }
        }
        $pending = array_filter($windows, fn (array $window): bool => $this->bankedWords($run, $window) === null || $this->bankedLevels($run, $window) === null);
        if ($pending !== []) {
            $this->bank($run, $pending, $summary);
            $run->refresh();
        }
        $recorded = [];
        foreach ($joins as $join) {
            $recorded[] = $this->measureJoin($run, $join, $summary);
        }
        $run->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata, self::METADATA_KEY => [
            'rule' => self::RULE, 'reach_seconds' => self::REACH, 'recorded_at' => now()->toIso8601String(), 'joins' => $recorded,
        ]]);

        return $summary;
    }

    /**
     * Withdraw a check the run can no longer stand behind: its plan no longer joins, or its refresh failed. A run that
     * never had one is left without one, unless a check was owed and could not be taken. Review finding 4
     * (2026-11-23): an old check left in place was matched by cut time alone, so J4 could split on a summary the current
     * plan was never measured for.
     */
    public function expire(MediaProcessingLog $run, ?string $reason = null, bool $evenIfNeverRecorded = false): void
    {
        if (! $evenIfNeverRecorded && ! is_array($run->processing_metadata?->raw[self::METADATA_KEY] ?? null)) {
            return;
        }
        $run->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata, self::METADATA_KEY => array_filter([
            'rule' => self::RULE, 'reach_seconds' => self::REACH, 'recorded_at' => now()->toIso8601String(), 'joins' => [], 'error' => $reason,
        ], static fn (mixed $value): bool => $value !== null)]);
    }

    /**
     * The join recorded at a cut, only while the check was made under this rule and from the evidence the run would
     * bank now. A check measured on other words or levels (another media-processing version, decoder or denoiser, or a
     * refresh that died after banking) answers nothing.
     *
     * @return array<string, mixed>|null
     */
    public function recordedJoinAt(MediaProcessingLog $run, float $cut, ?float $previousEnd = null): ?array
    {
        $recorded = $run->processing_metadata?->raw[self::METADATA_KEY] ?? null;
        if (! is_array($recorded) || ($recorded['rule'] ?? null) !== self::RULE) {
            return null;
        }
        $join = $previousEnd === null ? JoinSplit::recordedAt($recorded, $cut)
            : array_find($recorded['joins'] ?? [], static fn (array $item): bool => ($item['touching'] ?? true) === false && abs(($item['start'] ?? -1) - $cut) < 0.001 && abs(($item['end'] ?? -1) - $previousEnd) < 0.001);
        if ($join === null || ! is_string($join['evidence_identity'] ?? null)) {
            return null;
        }

        return hash_equals($this->evidenceIdentity($run, (float) $join['end'], (float) $join['start']), $join['evidence_identity']) ? $join : null;
    }

    /** The banked words and levels a join between these cuts is measured from, as one digest. */
    public function evidenceIdentity(MediaProcessingLog $run, float $end, float $start): string
    {
        $kinds = [];
        foreach ([$end, $start] as $cut) {
            $window = $this->window($cut, $run->duration);
            $kinds[$window['start'].'|'.$window['end']] = [$this->kind('words', $this->wordsIdentity($run, $window)), $this->kind('levels', $this->levelsIdentity($run, $window))];
        }

        return hash('sha256', json_encode(array_values($kinds), JSON_THROW_ON_ERROR));
    }

    /** @return array{start: float, end: float} */
    public function window(float $cut, ?float $duration): array
    {
        return ['start' => round(max(0.0, $cut - self::REACH), 3), 'end' => round(min($duration ?? INF, $cut + self::REACH), 3)];
    }

    /**
     * The words the join check banked around a cut, or null when they were never banked for this run's code.
     *
     * @return list<array{start: float, end: float, word: string}>|null
     */
    public function wordsAround(MediaProcessingLog $run, float $cut): ?array
    {
        return $this->bankedWords($run, $this->window($cut, $run->duration));
    }

    /**
     * @param  array<string, array{start: float, end: float}>  $pending
     * @param  array{joins: int, decoded: int, measured: int, failures: list<array{window: string, reason: string}>}  $summary
     */
    private function bank(MediaProcessingLog $run, array $pending, array &$summary): void
    {
        $audio = ClassifyServiceAudio::recordedAudio($run);
        if ($audio === null) {
            foreach ($pending as $window) {
                $summary['failures'][] = ['window' => $this->label($window), 'reason' => 'no archived service audio'];
            }

            return;
        }
        $local = $this->storage->downloadToTemp($audio['path'], $audio['disk'], 'local', 'temp/join-check');
        try {
            foreach ($pending as $window) {
                if ($this->bankedWords($run, $window) === null) {
                    $this->bankWords($run, $window, $local, $summary);
                }
                if ($this->bankedLevels($run, $window) === null) {
                    $this->bankLevels($run, $window, $local, $summary);
                }
            }
        } finally {
            if ($this->storage->isS3CompatibleDisk(Storage::disk($audio['disk']))) {
                $this->storage->cleanupTempFile($local);
            }
        }
    }

    /**
     * @param  array{start: float, end: float}  $window
     * @param  array{joins: int, decoded: int, measured: int, failures: list<array{window: string, reason: string}>}  $summary
     */
    private function bankWords(MediaProcessingLog $run, array $window, string $local, array &$summary): void
    {
        $clip = $this->extractor->extract($local, $window['start'], $window['end'], $run->processing_id);
        try {
            $words = $this->transcription->transcribeEdgeWindow($clip);
        } catch (TranscriptionCapabilityUnavailable|\RuntimeException $failure) {
            $summary['failures'][] = ['window' => $this->label($window), 'reason' => 'decode: '.$failure->getMessage()];
            Log::warning('Join check decode failed', ['processing_id' => $run->processing_id, 'start' => $window['start'], 'end' => $window['end'], 'reason' => $failure->getMessage()]);

            return;
        } finally {
            $this->extractor->delete($clip);
        }
        foreach ($words as &$word) {
            $word['start'] += $window['start'];
            $word['end'] += $window['start'];
        }
        unset($word);
        $identity = $this->wordsIdentity($run, $window);
        $this->artifacts->putJson($run->processing_id, $this->kind('words', $identity), ['identity' => $identity, 'words' => $words,
            'recorded_at' => now()->toIso8601String()], ['model' => $identity['model']]);
        $summary['decoded']++;
    }

    /**
     * @param  array{start: float, end: float}  $window
     * @param  array{joins: int, decoded: int, measured: int, failures: list<array{window: string, reason: string}>}  $summary
     */
    private function bankLevels(MediaProcessingLog $run, array $window, string $local, array &$summary): void
    {
        try {
            $measured = $this->levels->measure($local, $window['start'], $window['end']);
        } catch (DenoiserUnavailableException $failure) {
            $summary['failures'][] = ['window' => $this->label($window), 'reason' => 'denoise: '.$failure->getMessage()];
            Log::warning('Join check denoise failed', ['processing_id' => $run->processing_id, 'start' => $window['start'], 'end' => $window['end'], 'reason' => $failure->getMessage()]);

            return;
        }
        $identity = $this->levelsIdentity($run, $window);
        $this->artifacts->putJson($run->processing_id, $this->kind('levels', $identity), ['identity' => $identity, 'gain_db' => $measured['gain_db'],
            'loudness_lufs' => $measured['loudness_lufs'], 'levels' => $measured['levels'], 'recorded_at' => now()->toIso8601String()]);
    }

    /**
     * @param  array{end: float, start: float, touching: bool}  $join
     * @param  array{joins: int, decoded: int, measured: int, failures: list<array{window: string, reason: string}>}  $summary
     * @return array<string, mixed>
     */
    private function measureJoin(MediaProcessingLog $run, array $join, array &$summary): array
    {
        $stretches = [];
        $missing = [];
        $seen = [];
        foreach ([$join['end'], $join['start']] as $cut) {
            $window = $this->window($cut, $run->duration);
            $key = $window['start'].'|'.$window['end'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $words = $this->bankedWords($run, $window);
            $levels = $this->bankedLevels($run, $window);
            if ($words === null || $levels === null) {
                $missing[] = ($words === null ? 'decode' : 'denoise').' '.$this->label($window);

                continue;
            }
            $stretches[] = [...$window, 'levels' => $levels['levels'], 'words' => $words];
        }
        $entry = ['end' => $join['end'], 'start' => $join['start'], 'touching' => $join['touching']];
        if ($missing !== []) {
            return [...$entry, 'evidence' => 'missing', 'missing' => $missing];
        }
        $summary['measured']++;

        return [...$entry, 'evidence' => 'complete', 'evidence_identity' => $this->evidenceIdentity($run, $join['end'], $join['start']),
            ...JoinSpeechMeasure::measure($join['end'], $join['start'], $stretches)];
    }

    /**
     * @param  array{start: float, end: float}  $window
     * @return list<array{start: float, end: float, word: string}>|null
     */
    private function bankedWords(MediaProcessingLog $run, array $window): ?array
    {
        $identity = $this->wordsIdentity($run, $window);
        $payload = $this->payload($run, $this->kind('words', $identity), $identity);

        if (! is_array($payload) || ! is_array($payload['words'] ?? null)) {
            return null;
        }
        $words = [];
        foreach ($payload['words'] as $word) {
            if (is_array($word) && is_numeric($word['start'] ?? null) && is_numeric($word['end'] ?? null) && is_string($word['word'] ?? null)) {
                $words[] = ['start' => (float) $word['start'], 'end' => (float) $word['end'], 'word' => $word['word']];
            }
        }

        return $words;
    }

    /**
     * @param  array{start: float, end: float}  $window
     * @return array{levels: list<array{0: float, 1: float}>}|null
     */
    private function bankedLevels(MediaProcessingLog $run, array $window): ?array
    {
        $identity = $this->levelsIdentity($run, $window);
        $payload = $this->payload($run, $this->kind('levels', $identity), $identity);

        if (! is_array($payload) || ! is_array($payload['levels'] ?? null)) {
            return null;
        }
        $levels = [];
        foreach ($payload['levels'] as $frame) {
            if (is_array($frame) && is_numeric($frame[0] ?? null) && is_numeric($frame[1] ?? null)) {
                $levels[] = [(float) $frame[0], (float) $frame[1]];
            }
        }

        return count($levels) >= 2 ? ['levels' => $levels] : null;
    }

    /**
     * @param  array<string, mixed>  $identity
     * @return array<string, mixed>|null
     */
    private function payload(MediaProcessingLog $run, string $kind, array $identity): ?array
    {
        foreach (ServiceArtifactStorage::recordedFor($run) as $entry) {
            if ($entry['kind'] !== $kind) {
                continue;
            }
            try {
                $raw = Storage::disk($entry['disk'])->get($entry['path']);
            } catch (\Throwable) {
                $raw = null;
            }
            $payload = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($payload) && ($payload['identity'] ?? null) == $identity && MediaProcessingVersion::matches($payload['identity']['media_processing'] ?? null)) {
                return $payload;
            }
        }

        return null;
    }

    /**
     * @param  array{start: float, end: float}  $window
     * @return array<string, mixed>
     */
    private function wordsIdentity(MediaProcessingLog $run, array $window): array
    {
        return $this->edgeWords->identity($run, [...$window, 'window_rule' => self::RULE]);
    }

    /**
     * The binary's digest is part of it, so a different model never answers for another's levels.
     *
     * @param  array{start: float, end: float}  $window
     * @return array<string, mixed>
     */
    private function levelsIdentity(MediaProcessingLog $run, array $window): array
    {
        return ['processing_id' => $run->processing_id, ...$window, 'rule' => self::RULE, 'deep_filter' => $this->denoiser->binarySha256(),
            'target_lufs' => JoinDenoisedLevels::TARGET_LUFS, 'media_processing' => MediaProcessingVersion::signature()];
    }

    /** @param array<string, mixed> $identity */
    private function kind(string $what, array $identity): string
    {
        return 'join-check-'.$what.'-'.hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @param array{start: float, end: float} $window */
    private function label(array $window): string
    {
        return sprintf('%.1f–%.1f', $window['start'], $window['end']);
    }
}
