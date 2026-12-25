<?php

declare(strict_types=1);

namespace App\Data;

use ArrayAccess;
use Illuminate\Contracts\Support\Arrayable;
use LogicException;

/**
 * @implements ArrayAccess<int|string, mixed>
 * @implements Arrayable<string, mixed>
 */
final readonly class SermonAnalysis implements Arrayable, ArrayAccess
{
    public const MAX_TITLE_WORDS = 12;

    public const MAX_TITLE_CHARACTERS = 60;

    /**
     * @param  array<int, string>  $points
     */
    public function __construct(
        public string $title,

        public ?string $series,

        public ?string $reference,

        public array $points,

        public ?string $summary,

        public string $transcript,
    ) {}

    /**
     * Create SermonAnalysis with validation
     *
     * @param  array<int, string>  $points
     */
    public static function create(
        string $title,
        ?string $series,
        ?string $reference,
        array $points,
        ?string $summary,
        string $transcript
    ): self {
        // Validate and truncate title to max words
        $validatedTitle = self::truncateTitle($title);

        return new self(
            title: $validatedTitle,
            series: $series,
            reference: $reference,
            points: $points,
            summary: $summary,
            transcript: $transcript
        );
    }

    /**
     * Validate title length and truncate to max words if necessary
     */
    public static function truncateTitle(string $title): string
    {
        $words = explode(' ', trim($title));

        if (count($words) > self::MAX_TITLE_WORDS) {
            $words = array_slice($words, 0, self::MAX_TITLE_WORDS);
        }

        return implode(' ', $words);
    }

    /**
     * Get the title word count
     */
    public function getTitleWordCount(): int
    {
        return count(explode(' ', trim($this->title)));
    }

    /**
     * Check if the title is within the word limit
     */
    public function isTitleValid(): bool
    {
        return $this->getTitleWordCount() <= self::MAX_TITLE_WORDS;
    }

    /**
     * Transform points array to JSON format for database storage
     */
    public function getPointsAsJson(): string
    {
        $json = json_encode($this->points);

        return $json === false ? '[]' : $json;
    }

    /**
     * Create from raw AI analysis data with validation.
     *
     * @param  array{
     *     title?: string,
     *     series?: string|null,
     *     reference?: string|null,
     *     points?: list<string>,
     *     summary?: string|null,
     *     transcript?: string,
     * }  $analysisData
     */
    public static function fromAiAnalysis(array $analysisData): self
    {
        $title = $analysisData['title'] ?? 'Untitled Sermon';
        $series = filled($analysisData['series'] ?? null) ? $analysisData['series'] : null;
        $reference = filled($analysisData['reference'] ?? null) ? $analysisData['reference'] : null;
        $points = $analysisData['points'] ?? [];
        $summary = filled($analysisData['summary'] ?? null) ? $analysisData['summary'] : null;
        $transcript = $analysisData['transcript'] ?? '';

        return self::create($title, $series, $reference, $points, $summary, $transcript);
    }

    /**
     * Transform the analysis for database insertion.
     *
     * @return array{
     *     title: string,
     *     series: string|null,
     *     reference: string|null,
     *     points: string,
     *     summary: string|null,
     * }
     */
    public function toSermonAttributes(): array
    {
        return [
            'title' => $this->title,
            'series' => $this->series,
            'reference' => $this->reference,
            'points' => $this->getPointsAsJson(),
            'summary' => $this->summary,
        ];
    }

    /**
     * Validate that the transcript contains meaningful content
     */
    public function hasValidTranscript(): bool
    {
        $cleanTranscript = trim(strip_tags($this->transcript));

        return strlen($cleanTranscript) > 100; // Minimum 100 characters for meaningful content
    }

    /**
     * Get a summary of the analysis for logging/debugging.
     *
     * @return array{
     *     title: string,
     *     title_word_count: int,
     *     series: string,
     *     reference: string,
     *     points_count: int,
     *     transcript_length: int,
     *     has_valid_transcript: bool,
     * }
     */
    public function getSummary(): array
    {
        return [
            'title' => $this->title,
            'title_word_count' => $this->getTitleWordCount(),
            'series' => $this->series ?? 'None',
            'reference' => $this->reference ?? 'None',
            'points_count' => count($this->points),
            'transcript_length' => strlen($this->transcript),
            'has_valid_transcript' => $this->hasValidTranscript(),
        ];
    }

    /**
     * The form stored in `media_processing_logs.ai_analysis`.
     *
     * @return array{
     *     title: string,
     *     series: string|null,
     *     reference: string|null,
     *     points: array<int, string>,
     *     summary: string|null,
     *     transcript: string,
     * }
     */
    public function toArray(): array
    {
        return [
            'title' => $this->title,
            'series' => $this->series,
            'reference' => $this->reference,
            'points' => $this->points,
            'summary' => $this->summary,
            'transcript' => $this->transcript,
        ];
    }

    public function offsetExists(mixed $offset): bool
    {
        return array_key_exists($offset, $this->toArray());
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->toArray()[$offset] ?? null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new LogicException('Sermon analysis data is read-only.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new LogicException('Sermon analysis data is read-only.');
    }
}
