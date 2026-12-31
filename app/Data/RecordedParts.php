<?php

declare(strict_types=1);

namespace App\Data;

/**
 * The files of one service's recording, in the order they were recorded, and how that order is known.
 */
final readonly class RecordedParts
{
    public const string ORDER_FROM_TIMES = 'recording_times';

    public const string ORDER_FROM_NAMES = 'part_numbers';

    public const string ORDER_FROM_OPERATOR = 'operator';

    /** Two readings of a clock may put the end of one part this far past the start of the next. */
    public const float OVERLAP_TOLERANCE_SECONDS = 5.0;

    /** Parts further apart than this are not taken to be one service on their times alone. */
    public const float LONGEST_GAP_SECONDS = 7200.0;

    /**
     * @param  non-empty-list<RecordedPart>  $parts  in playing order
     * @param  string|null  $order  how the order is known; null when nothing settles it and a person must
     * @param  string|null  $problem  why nothing settles it
     * @param  bool  $joined  whether the run's recording is now the joined one
     */
    public function __construct(
        public array $parts,
        public ?string $order,
        public ?string $problem = null,
        public bool $joined = false,
    ) {}

    /**
     * The time missing before each part after the first, in seconds. Null where it is not known.
     *
     * @return list<float|null>
     */
    public function gaps(): array
    {
        $gaps = [];

        foreach (array_slice($this->parts, 1) as $index => $part) {
            $before = $this->parts[$index];
            $gap = $part->startedAt !== null && $before->startedAt !== null && $part->startSource === $before->startSource
                ? $before->startedAt->diffInMilliseconds($part->startedAt, false) / 1000 - $before->durationSeconds
                : null;

            $gaps[] = $gap !== null && $gap >= -self::OVERLAP_TOLERANCE_SECONDS && $gap <= self::LONGEST_GAP_SECONDS ? max(0.0, $gap) : null;
        }

        return $gaps;
    }

    /**
     * What a person is told about the join before a part.
     */
    public static function describeGap(?float $seconds): string
    {
        return match (true) {
            $seconds === null => 'It is not known how much was missed here.',
            $seconds < self::OVERLAP_TOLERANCE_SECONDS => 'Almost nothing was missed here.',
            $seconds < 90 => sprintf('About %d seconds were missed here.', (int) round($seconds)),
            default => sprintf('About %d minutes were missed here.', (int) round($seconds / 60)),
        };
    }

    public function totalBytes(): int
    {
        return array_sum(array_map(static fn (RecordedPart $part): int => $part->bytes, $this->parts));
    }

    /** @return list<string> */
    public function paths(): array
    {
        return array_map(static fn (RecordedPart $part): string => $part->path, $this->parts);
    }

    /** Whether the parts' packets can be laid end to end as they are, with the sound and picture still in step after each join. */
    public function canBeCopied(): bool
    {
        $formats = array_unique(array_map(static fn (RecordedPart $part): string => $part->format, $this->parts));

        return count($formats) === 1
            && array_all(array_slice($this->parts, 0, -1), static fn (RecordedPart $part): bool => $part->streamsEndTogether);
    }

    public function withMoved(int $index, int $by): self
    {
        $parts = $this->parts;
        $other = $index + $by;

        if (! isset($parts[$index], $parts[$other]) || $by === 0) {
            return $this;
        }

        [$parts[$index], $parts[$other]] = [$parts[$other], $parts[$index]];

        return new self(array_values($parts), null, 'You have changed the order.');
    }

    public function confirmedByOperator(): self
    {
        return new self($this->parts, self::ORDER_FROM_OPERATOR, null, $this->joined);
    }

    /** @param  list<string>  $paths  one for each part, in the same order */
    public function at(array $paths): self
    {
        return new self(
            array_map(static fn (RecordedPart $part, string $path): RecordedPart => $part->at($path), $this->parts, $paths),
            $this->order,
            $this->problem,
            $this->joined,
        );
    }

    public function asJoined(): self
    {
        return new self($this->parts, $this->order, $this->problem, true);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'parts' => array_map(static fn (RecordedPart $part): array => $part->toArray(), $this->parts),
            'order' => $this->order,
            'problem' => $this->problem,
            'joined' => $this->joined,
        ];
    }

    public static function fromArray(mixed $value): ?self
    {
        if (! is_array($value) || ! is_array($value['parts'] ?? null) || $value['parts'] === []) {
            return null;
        }

        return new self(
            array_map(static fn (array $part): RecordedPart => RecordedPart::fromArray($part), array_values($value['parts'])),
            isset($value['order']) ? (string) $value['order'] : null,
            isset($value['problem']) ? (string) $value['problem'] : null,
            (bool) ($value['joined'] ?? false),
        );
    }
}
