<?php

declare(strict_types=1);

namespace App\Data;

final readonly class TalkSpeakerMetadata extends JsonData
{
    /**
     * @param  array<string, mixed>|null  $predicted
     * @param  array<string, mixed>|null  $reviewed
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public ?array $predicted = null,
        public ?array $reviewed = null,
        public array $raw = [],
    ) {}

    public static function fromArray(mixed $value): ?self
    {
        if (! is_array($value)) {
            return null;
        }

        $predicted = $value['predicted'] ?? null;
        $reviewed = $value['reviewed'] ?? null;

        return new self(
            predicted: is_array($predicted) ? $predicted : null,
            reviewed: is_array($reviewed) ? $reviewed : null,
            raw: $value,
        );
    }

    /**
     * @return array{preacher_id:int|null,preacher_name:string,source:string,confidence:float|null}|null
     */
    public function publicationSpeaker(): ?array
    {
        if (! is_array($this->reviewed)) {
            return null;
        }

        $name = self::stringOrNull($this->reviewed['preacher_name'] ?? null);

        if ($name === null) {
            return null;
        }

        $source = self::stringOrNull($this->reviewed['source'] ?? null) ?? 'manual';

        return [
            'preacher_id' => self::intOrNull($this->reviewed['preacher_id'] ?? null),
            'preacher_name' => $name,
            'source' => $source,
            'confidence' => self::floatOrNull($this->reviewed['confidence'] ?? null),
        ];
    }

    /**
     * The speakers worth offering a reviewer: those the service's own text named, and any voice at
     * or above the naming bar. A weaker voice-only score is not offered, since no known visitor has
     * scored above 0.58 and a 0.24 guess read as a suggestion (V4, 17 December 2026). Voice matches
     * come first, closest first; then text matches in the order the naming step gave them.
     *
     * @return list<array{preacher_id: int, preacher_name: string, basis: 'voice'|'name'}>
     */
    public function suggestedSpeakers(float $voiceBar): array
    {
        $predicted = $this->predicted ?? [];
        $candidates = is_array($predicted['candidates'] ?? null) ? $predicted['candidates'] : [];
        $naming = is_array($predicted['naming'] ?? null) ? $predicted['naming'] : [];
        $named = is_array($naming['proposals'] ?? null)
            ? array_map('intval', array_filter($naming['proposals'], 'is_numeric'))
            : [];
        $voice = [];
        $voiceScores = [];
        $text = [];

        foreach ($candidates as $candidate) {
            $id = is_array($candidate) ? self::intOrNull($candidate['preacher_id'] ?? null) : null;
            $name = is_array($candidate) ? self::stringOrNull($candidate['preacher_name'] ?? null) : null;

            if ($id === null || $name === null) {
                continue;
            }

            $score = self::floatOrNull($candidate['score'] ?? null);

            if ($score !== null && $score >= $voiceBar) {
                $voice[] = ['preacher_id' => $id, 'preacher_name' => $name, 'basis' => 'voice'];
                $voiceScores[] = $score;
            } elseif (in_array($id, $named, true)) {
                $text[] = ['preacher_id' => $id, 'preacher_name' => $name, 'basis' => 'name'];
            }
        }

        array_multisort($voiceScores, SORT_DESC, $voice);

        return [...$voice, ...$text];
    }

    /**
     * Names the service's text gives for this talk that match no speaker record.
     *
     * @return list<string>
     */
    public function unmatchedWrittenNames(): array
    {
        $names = $this->predicted['naming']['unresolved_names'] ?? null;

        return is_array($names)
            ? array_values(array_filter(array_map(self::stringOrNull(...), $names)))
            : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = $this->raw;

        if ($this->predicted !== null) {
            $data['predicted'] = $this->predicted;
        }

        if ($this->reviewed !== null) {
            $data['reviewed'] = $this->reviewed;
        }

        return $data;
    }
}
