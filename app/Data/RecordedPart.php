<?php

declare(strict_types=1);

namespace App\Data;

use Carbon\CarbonImmutable;

/**
 * One file of a service whose recording was stopped and started again, as it was measured when it arrived.
 */
final readonly class RecordedPart
{
    public const string TIME_FROM_NAME = 'filename';

    public const string TIME_FROM_FILE = 'creation_time';

    public function __construct(
        public string $name,
        public string $path,
        public string $sha256,
        public int $bytes,
        public float $durationSeconds,
        /** Everything about its streams that must match for its packets to be joined to another part's. */
        public string $format,
        /** The size and shape of its picture, or null for sound alone. */
        public ?string $picture,
        /** False when its sound or picture stops well before the other, which copied packets would carry past the join. */
        public bool $streamsEndTogether,
        public ?CarbonImmutable $startedAt = null,
        /** Where the start came from; two parts are compared only when theirs came from the same place. */
        public ?string $startSource = null,
        /** The number its name gives it: "part 2", "side B". */
        public ?int $number = null,
    ) {}

    public function endedAt(): ?CarbonImmutable
    {
        return $this->startedAt?->addMilliseconds((int) round($this->durationSeconds * 1000));
    }

    public function at(string $path): self
    {
        return self::fromArray(['path' => $path] + $this->toArray());
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'path' => $this->path,
            'sha256' => $this->sha256,
            'bytes' => $this->bytes,
            'duration_seconds' => $this->durationSeconds,
            'format' => $this->format,
            'picture' => $this->picture,
            'streams_end_together' => $this->streamsEndTogether,
            'started_at' => $this->startedAt?->toIso8601String(),
            'start_source' => $this->startSource,
            'number' => $this->number,
        ];
    }

    /** @param  array<string, mixed>  $value */
    public static function fromArray(array $value): self
    {
        return new self(
            name: (string) ($value['name'] ?? ''),
            path: (string) ($value['path'] ?? ''),
            sha256: (string) ($value['sha256'] ?? ''),
            bytes: (int) ($value['bytes'] ?? 0),
            durationSeconds: (float) ($value['duration_seconds'] ?? 0),
            format: (string) ($value['format'] ?? ''),
            picture: isset($value['picture']) ? (string) $value['picture'] : null,
            streamsEndTogether: (bool) ($value['streams_end_together'] ?? false),
            startedAt: isset($value['started_at']) ? CarbonImmutable::parse((string) $value['started_at']) : null,
            startSource: isset($value['start_source']) ? (string) $value['start_source'] : null,
            number: isset($value['number']) ? (int) $value['number'] : null,
        );
    }
}
