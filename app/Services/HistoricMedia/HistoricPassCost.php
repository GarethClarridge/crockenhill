<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use App\Support\OpenAiUsageLogger;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * One pass's paid chat spend, totalled from the usage lines {@see OpenAiUsageLogger}
 * writes and priced from a dated snapshot (video plan §4.1f W6).
 *
 * This is reporting, not admission evidence: the log is not database-owned, and a call that
 * failed or returned no usage never reached it. What it cannot price or never saw is named in
 * the result rather than counted as free.
 */
final class HistoricPassCost
{
    private const MARKER = 'OpenAI chat completion usage ';

    /** Calls priced at the snapshot's listed rate; every other tier needs a stated multiplier. */
    private const STANDARD_TIERS = ['default', 'standard'];

    private const NOT_LOGGED = [
        'Calls that failed, timed out or were refused, and any call whose response carried no usage.',
        'Transcription: local Whisper costs nothing; a hosted transcription provider logs no usage line.',
        'Calls made by a process writing to a log file not named here.',
    ];

    /**
     * @param  list<string>  $logPaths
     * @param  array<string, mixed>  $prices  A `crockenhill-openai-price-snapshot`.
     * @param  list<string>  $processingIds  The pass's runs.
     * @param  Carbon  $from  The pass's start: a re-run keeps its run id, so earlier calls name it too.
     * @return array<string, mixed>
     */
    public function report(array $logPaths, array $prices, array $processingIds, Carbon $from, Carbon $to): array
    {
        $this->assertSnapshot($prices);

        if (count(array_unique($logPaths)) !== count($logPaths)) {
            throw new RuntimeException('A usage log is named twice; its calls would be counted twice.');
        }

        $pass = array_flip($processingIds);
        $groups = ['attributed' => [], 'unattributed' => []];
        $unpriced = [];
        $unreadable = 0;

        foreach ($logPaths as $path) {
            foreach ($this->usageLines($path) as $line) {
                $call = $this->parse($line);

                if ($call === null) {
                    $unreadable++;

                    continue;
                }

                [$at, $context] = $call;
                $id = $context['processing_id'] ?? null;

                if (($id !== null && ! isset($pass[$id])) || ! $at->betweenIncluded($from, $to)) {
                    continue;
                }

                $model = (string) ($context['requested_model'] ?? 'unknown');
                $tier = (string) ($context['service_tier'] ?? 'default');
                $usd = $this->price($context, $prices, $model, $tier);
                $operation = (string) ($context['operation'] ?? 'unknown');
                $key = "{$operation}|{$model}|{$tier}";
                $bucket = $usd === null ? 'unpriced' : ($id === null ? 'unattributed' : 'attributed');
                $row = $bucket === 'unpriced' ? $unpriced[$key] ?? null : $groups[$bucket][$key] ?? null;
                $row ??= ['operation' => $operation, 'model' => $model, 'tier' => $tier, 'calls' => 0, 'input_tokens' => 0, 'cached_input_tokens' => 0, 'output_tokens' => 0, 'usd' => 0.0];
                $row['calls']++;

                foreach (['input_tokens', 'cached_input_tokens', 'output_tokens'] as $tokens) {
                    $row[$tokens] += (int) ($context[$tokens] ?? 0);
                }

                $row['usd'] += $usd ?? 0.0;

                if ($bucket === 'unpriced') {
                    $unpriced[$key] = $row;
                } else {
                    $groups[$bucket][$key] = $row;
                }
            }
        }

        $attributed = $this->total($groups['attributed']);
        $unattributed = $this->total($groups['unattributed']);

        return [
            'prices_taken_at' => $prices['taken_at'] ?? null,
            'window' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
            'usage_logs' => $logPaths,
            'attributed' => $attributed,
            'unattributed' => $unattributed,
            'total_usd' => $attributed['usd'] + $unattributed['usd'],
            'unpriced' => array_values($unpriced),
            'unreadable_lines' => $unreadable,
            'not_logged' => self::NOT_LOGGED,
        ];
    }

    /** @param array<string, mixed> $prices */
    private function assertSnapshot(array $prices): void
    {
        if (($prices['format'] ?? null) !== 'crockenhill-openai-price-snapshot'
            || ($prices['unit'] ?? null) !== 'per_million_tokens'
            || ! is_array($prices['models'] ?? null)) {
            throw new RuntimeException('Not a per-million-token OpenAI price snapshot.');
        }
    }

    /** @return iterable<string> */
    private function usageLines(string $path): iterable
    {
        $handle = is_file($path) && is_readable($path) ? fopen($path, 'r') : false;

        if ($handle === false) {
            throw new RuntimeException("The usage log {$path} cannot be read.");
        }

        try {
            while (($line = fgets($handle)) !== false) {
                if (str_contains($line, self::MARKER)) {
                    yield $line;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /** @return array{Carbon, array<string, mixed>}|null */
    private function parse(string $line): ?array
    {
        if (preg_match('/^\[([^\]]+)\] [^:]+: '.self::MARKER.'(\{.*\})/', $line, $match) !== 1) {
            return null;
        }

        $context = json_decode($match[2], true);

        return is_array($context) ? [Carbon::parse($match[1], (string) config('app.timezone')), $context] : null;
    }

    /**
     * Null when the snapshot states no rate for this model or tier.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $prices
     */
    private function price(array $context, array $prices, string $model, string $tier): ?float
    {
        $rates = $prices['models'][$model] ?? null;
        $multiplier = in_array($tier, self::STANDARD_TIERS, true) ? 1.0 : ($prices['service_tier_multipliers'][$tier] ?? null);

        if (! is_array($rates) || ! isset($rates['input'], $rates['cached_input'], $rates['output']) || ! is_numeric($multiplier)) {
            return null;
        }

        $input = (int) ($context['input_tokens'] ?? 0);
        $cached = min($input, (int) ($context['cached_input_tokens'] ?? 0));

        return (float) $multiplier * (
            ($input - $cached) * (float) $rates['input']
            + $cached * (float) $rates['cached_input']
            + (int) ($context['output_tokens'] ?? 0) * (float) $rates['output']
        ) / 1_000_000;
    }

    /**
     * @param  array<string, array<string, mixed>>  $groups
     * @return array{calls: int, usd: float, groups: list<array<string, mixed>>}
     */
    private function total(array $groups): array
    {
        return [
            'calls' => (int) array_sum(array_column($groups, 'calls')),
            'usd' => (float) array_sum(array_column($groups, 'usd')),
            'groups' => array_values($groups),
        ];
    }
}
