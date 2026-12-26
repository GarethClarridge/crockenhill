<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\ChurchService\OutputEdges\SongEnds\VoiceLeftAtEnd;
use App\Services\ChurchService\OutputEdges\SpokenEnds\SentenceStop;
use App\Services\ChurchService\OutputEdges\WordEdges\SmearedStart;
use App\Services\ChurchService\SongEndOutro;
use App\Support\CodeRevision;
use RuntimeException;

/** Opt-in, one immutable result per capture. Use a fresh EDGE_REPLAY_RUN for each planner revision. */
final class EdgeReplayReport
{
    public const array VARIANTS = [
        'voice' => [VoiceLeftAtEnd::class, OutroVoiceCandidate::class],
        'speech' => [SmearedStart::class, SpokenStartCandidate::class],
        'search' => [SongEndOutro::class, OutroSearchCandidate::class],
        'ending' => [SentenceStop::class, SpokenEndCandidate::class],
    ];

    /** @param array<string, mixed>|null $plan */
    private static function missingReason(?array $plan): ?string
    {
        if ($plan === null) {
            return 'absent';
        }
        $reason = $plan['metadata']['reason'] ?? $plan['reason'] ?? null;

        return $plan['refused'] ?? ($reason === 'edge_word_timings_missing' ? $reason : null);
    }

    /**
     * @param  array<string, mixed>  $recorded
     * @param  array<string, mixed>  $actual
     * @return array<string, mixed>
     */
    public static function compare(array $recorded, array $actual): array
    {
        $missing = [];
        $review = [];
        $changes = [];
        foreach (array_unique([...array_keys($recorded), ...array_keys($actual)]) as $key) {
            $before = $recorded[$key] ?? null;
            $after = $actual[$key] ?? null;
            $reasons = ['baseline' => self::missingReason($before), 'candidate' => self::missingReason($after)];
            if ($reasons['baseline'] !== null || $reasons['candidate'] !== null) {
                $missing[$key] = $reasons;
            }
            if ($before === $after) {
                continue;
            }
            $differences = RuledEndingPlanSnapshots::differences([$key => $before], [$key => $after]);
            if ($differences === []) {
                continue;
            }
            $changes[$key] = $differences;
            if (! isset($missing[$key]) && (($before['segments'] ?? []) !== [] || ($after['segments'] ?? []) !== [])) {
                $review[] = $key;
            }
        }

        return ['outputs' => count($actual), 'missing' => $missing, 'changes' => $changes, 'listen' => $review];
    }

    /**
     * @param  array<string, mixed>  $recorded
     * @param  array<string, mixed>  $actual
     * @param  array<string, mixed>  $experiment
     */
    public static function export(string $path, int $runId, array $recorded, array $actual, float $seconds, array $experiment): void
    {
        $run = getenv('EDGE_REPLAY_RUN');
        if ($run === false || $run === '') {
            return;
        }
        if (! preg_match('/\A[a-zA-Z0-9_-]+\z/', $run) || RuledEndingPlanSnapshots::updating()) {
            throw new RuntimeException('Use a simple replay name and read-only snapshots.');
        }
        $capture = basename($path, '.json.gz');
        $directory = storage_path('scratch/edge-replays/'.$run);
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create replay directory');
        }
        $json = json_encode([
            'capture' => $capture, 'run_id' => $runId,
            'revision' => CodeRevision::current() ?? throw new RuntimeException('Unknown revision'),
            'evidence_sha256' => hash_file('sha256', $path),
            'snapshot_sha256' => hash_file('sha256', RuledEndingPlanSnapshots::path($capture)),
            'seconds' => $seconds,
            ...$experiment,
            ...self::compare($recorded, $actual),
        ], JSON_THROW_ON_ERROR);
        $file = fopen($directory.'/'.$capture.'.json', 'xb');
        if (! $file) {
            throw new RuntimeException('Cannot create a fresh replay result');
        }
        try {
            if (fwrite($file, $json) !== strlen($json)) {
                throw new RuntimeException('Incomplete replay result');
            }
        } finally {
            fclose($file);
        }
    }
}
