<?php

declare(strict_types=1);

namespace App\Data;

use InvalidArgumentException;

/**
 * Where each part of a service's recording sits on the one time axis the
 * pipeline analyses, and where the parts join.
 *
 * A join is a break in the recording, not in the service: what was said either
 * side may run on, but nothing about the audio may be inferred across it. So no
 * silence run, dropout, edge search or excision may span a join, and a cut that
 * crosses one is made as two pieces meeting exactly at it.
 *
 * Positions are integer samples at the axis rate; seconds are derived.
 */
final readonly class ServiceSourceMap
{
    public const int SCHEMA_VERSION = 1;

    /**
     * @param  list<array{ordinal: int, source_key: string, sha256: string, bytes: int, decoded_samples: int, trimmed_head_samples?: int, trimmed_tail_samples?: int, source_sample_rate: int|null, axis_start_sample: int, axis_end_sample: int}>  $parts
     */
    public function __construct(
        public array $parts,
        public int $sampleRate,
        public int $channels,
        public int $totalSamples,
        public ?string $workingSha256,
        public ?int $workingBytes,
    ) {
        if ($parts === [] || $sampleRate <= 0) {
            throw new InvalidArgumentException('A source map needs at least one part and a positive sample rate.');
        }

        $expectedStart = 0;

        foreach ($parts as $index => $part) {
            if ($part['ordinal'] !== $index + 1 || $part['axis_start_sample'] !== $expectedStart || $part['axis_end_sample'] < $part['axis_start_sample']) {
                throw new InvalidArgumentException('Source map parts must be contiguous and in ordinal order.');
            }

            $expectedStart = $part['axis_end_sample'];
        }

        if ($expectedStart !== $totalSamples) {
            throw new InvalidArgumentException('Source map parts must cover the whole axis.');
        }
    }

    public function hasJoins(): bool
    {
        return count($this->parts) > 1;
    }

    /**
     * @return list<float>
     */
    public function joinSeconds(): array
    {
        $joins = [];

        foreach (array_slice($this->parts, 1) as $part) {
            $joins[] = (float) $part['axis_start_sample'] / $this->sampleRate;
        }

        return $joins;
    }

    public function durationSeconds(): float
    {
        return (float) $this->totalSamples / $this->sampleRate;
    }

    /**
     * Split a span at every join inside it, so each piece lies within one part.
     *
     * @return list<array{0: float, 1: float}>
     */
    public function splitSpan(float $start, float $end): array
    {
        if ($end <= $start) {
            return [];
        }

        $pieces = [];
        $pieceStart = $start;

        foreach ($this->joinSeconds() as $join) {
            if ($join > $pieceStart && $join < $end) {
                $pieces[] = [$pieceStart, $join];
                $pieceStart = $join;
            }
        }

        $pieces[] = [$pieceStart, $end];

        return $pieces;
    }

    public function crossesJoin(float $start, float $end): bool
    {
        return count($this->splitSpan($start, $end)) > 1;
    }

    /**
     * The ordinal of the part that holds a moment; a moment exactly on a join
     * belongs to the later part, which starts there.
     */
    public function partAt(float $seconds): int
    {
        $sample = (int) floor($seconds * $this->sampleRate);

        foreach (array_reverse($this->parts) as $part) {
            if ($sample >= $part['axis_start_sample']) {
                return $part['ordinal'];
            }
        }

        return 1;
    }

    /**
     * The bounds, in seconds, of the part that holds a moment.
     *
     * @return array{0: float, 1: float}
     */
    public function partBoundsAt(float $seconds): array
    {
        $part = $this->parts[$this->partAt($seconds) - 1];

        return [(float) $part['axis_start_sample'] / $this->sampleRate, (float) $part['axis_end_sample'] / $this->sampleRate];
    }

    /**
     * Clamp a search window to the part holding its anchor, so evidence is never
     * gathered across a join.
     *
     * @return array{0: float, 1: float}
     */
    public function windowWithinPart(float $anchor, float $start, float $end): array
    {
        [$partStart, $partEnd] = $this->partBoundsAt($anchor);

        return [max($start, $partStart), min($end, $partEnd)];
    }

    /**
     * Identity of the axis: which bytes, in which order, decoded to how many
     * samples. Paths are custody, not identity, so they are left out.
     */
    public function sha256(): string
    {
        return hash('sha256', (string) json_encode([
            'schema_version' => self::SCHEMA_VERSION,
            'sample_rate' => $this->sampleRate,
            'channels' => $this->channels,
            'total_samples' => $this->totalSamples,
            'parts' => array_map(static fn (array $part): array => [
                $part['ordinal'], $part['sha256'], $part['bytes'], $part['decoded_samples'], $part['axis_start_sample'],
                // Only a trimmed join adds to the identity, so a map made before trimming keeps its hash.
                ...(($part['trimmed_head_samples'] ?? 0) + ($part['trimmed_tail_samples'] ?? 0) > 0
                    ? [$part['trimmed_head_samples'] ?? 0, $part['trimmed_tail_samples'] ?? 0]
                    : []),
            ], $this->parts),
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'source_map_sha256' => $this->sha256(),
            'parts' => $this->parts,
            'axis' => [
                'sample_rate' => $this->sampleRate,
                'channels' => $this->channels,
                'total_samples' => $this->totalSamples,
                'working_sha256' => $this->workingSha256,
                'working_bytes' => $this->workingBytes,
            ],
            'joins' => array_map(fn (array $part): array => [
                'sample' => $part['axis_start_sample'],
                'seconds' => (float) $part['axis_start_sample'] / $this->sampleRate,
                'left_ordinal' => $part['ordinal'] - 1,
                'right_ordinal' => $part['ordinal'],
            ], array_slice($this->parts, 1)),
        ];
    }

    public static function fromArray(mixed $value): ?self
    {
        if (! is_array($value) || ($value['schema_version'] ?? null) !== self::SCHEMA_VERSION || ! is_array($value['parts'] ?? null) || ! is_array($value['axis'] ?? null)) {
            return null;
        }

        $parts = [];

        foreach ($value['parts'] as $part) {
            if (! is_array($part)) {
                return null;
            }

            $entry = [
                'ordinal' => (int) ($part['ordinal'] ?? 0),
                'source_key' => (string) ($part['source_key'] ?? ''),
                'sha256' => (string) ($part['sha256'] ?? ''),
                'bytes' => (int) ($part['bytes'] ?? 0),
                'decoded_samples' => (int) ($part['decoded_samples'] ?? 0),
                'source_sample_rate' => isset($part['source_sample_rate']) ? (int) $part['source_sample_rate'] : null,
                'axis_start_sample' => (int) ($part['axis_start_sample'] ?? -1),
                'axis_end_sample' => (int) ($part['axis_end_sample'] ?? -1),
            ];

            // Kept only where the stored map has them, so a map made before trimming round-trips unchanged.
            if (array_key_exists('trimmed_head_samples', $part)) {
                $entry['trimmed_head_samples'] = (int) $part['trimmed_head_samples'];
            }

            if (array_key_exists('trimmed_tail_samples', $part)) {
                $entry['trimmed_tail_samples'] = (int) $part['trimmed_tail_samples'];
            }

            $parts[] = $entry;
        }

        $axis = $value['axis'];

        try {
            $map = new self(
                parts: $parts,
                sampleRate: (int) ($axis['sample_rate'] ?? 0),
                channels: (int) ($axis['channels'] ?? 0),
                totalSamples: (int) ($axis['total_samples'] ?? -1),
                workingSha256: isset($axis['working_sha256']) ? (string) $axis['working_sha256'] : null,
                workingBytes: isset($axis['working_bytes']) ? (int) $axis['working_bytes'] : null,
            );
        } catch (InvalidArgumentException) {
            return null;
        }

        return ($value['source_map_sha256'] ?? null) === $map->sha256() ? $map : null;
    }
}
