<?php

declare(strict_types=1);

namespace App\Services\Preacher;

use App\Enums\PreacherSource;
use App\Models\Sermon;
use App\Models\SpeakerEmbedding;

/**
 * The reference library of confirmed voices (video plan §4.1f W12 step 4; register P9).
 *
 * A recording belongs to the library only when its preacher's name was confirmed: read from
 * an ID3 tag or set by hand (production's hand-entered names arrive as the latter). A model's
 * guess, a placeholder and a historic-video name are not evidence of whose voice this is, and
 * the operator treats the last as wrong (10-23). Nor is a recording that is mostly silence.
 *
 * Matching is cosine similarity to each speaker's closest recording. A recording from the
 * subject's own day is skipped: a morning and evening pair share a preacher, so one cannot
 * vouch for the other.
 */
class SpeakerVoiceLibrary
{
    /** @var list<array{sermon_id: int, preacher_id: int, date: string, vector: list<float>}>|null */
    private ?array $entries = null;

    /**
     * Confirmed speakers ranked by their closest recording to the subject's voice.
     *
     * `recordings` is how many confirmed recordings the speaker has, which is how common they
     * are; the subject never counts toward its own speaker. `excludingPreacherId` ranks as if that speaker were absent from the library, the
     * open-set question: how would someone the library had never heard be matched?
     *
     * @return list<array{preacher_id: int, similarity: float, recordings: int}>
     */
    public function rank(SpeakerEmbedding $subject, int $limit = 5, ?int $excludingPreacherId = null): array
    {
        $vector = $subject->embedding;
        $subjectSermon = $subject->sermon;

        if ($vector === null || ($subjectSermon === null && $subject->service_section_id === null)) {
            return [];
        }

        // A talk is a different recording from any sermon that day, so nothing is skipped for it.
        $subjectDate = $subjectSermon?->date->toDateString();
        $best = [];
        $counts = [];

        foreach ($this->entries() as $entry) {
            if ($entry['sermon_id'] !== $subjectSermon?->id) {
                $counts[$entry['preacher_id']] = ($counts[$entry['preacher_id']] ?? 0) + 1;
            }

            if ($entry['date'] === $subjectDate || $entry['preacher_id'] === $excludingPreacherId) {
                continue;
            }

            $similarity = $this->cosine($vector, $entry['vector']);

            if ($similarity > ($best[$entry['preacher_id']] ?? -2.0)) {
                $best[$entry['preacher_id']] = $similarity;
            }
        }

        arsort($best);

        $ranked = [];
        foreach (array_slice($best, 0, $limit, preserve_keys: true) as $preacherId => $similarity) {
            $ranked[] = ['preacher_id' => $preacherId, 'similarity' => $similarity, 'recordings' => $counts[$preacherId]];
        }

        return $ranked;
    }

    /** With no confirmed voice at all, nobody can be named or proposed from a voice. */
    public function isEmpty(): bool
    {
        return $this->entries() === [];
    }

    /**
     * @return list<array{sermon_id: int, preacher_id: int, date: string, vector: list<float>}>
     */
    private function entries(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }

        $entries = [];

        SpeakerEmbedding::query()
            ->where('status', SpeakerEmbedding::STATUS_EMBEDDED)
            ->where('model_version', EcapaSpeakerIdentificationService::MODEL_VERSION)
            // A mostly silent reference would attract every mostly silent recording; unmeasured is excluded too.
            ->where('audible_share', '>=', (float) config('media-processing.speaker_identification.naming.reference_min_audible_share', 0.70))
            ->whereHas('sermon', fn ($query) => $query
                ->whereNotNull('preacher_id')
                ->whereIn('preacher_source', [PreacherSource::Id3->value, PreacherSource::Manual->value]))
            ->with('sermon:id,date,preacher_id')
            ->lazyById(200)
            ->each(function (SpeakerEmbedding $row) use (&$entries): void {
                $sermon = $row->sermon;
                $vector = $row->embedding;

                if ($sermon instanceof Sermon && $sermon->preacher_id !== null && $vector !== null) {
                    $entries[] = [
                        'sermon_id' => $sermon->id,
                        'preacher_id' => $sermon->preacher_id,
                        'date' => $sermon->date->toDateString(),
                        'vector' => $vector,
                    ];
                }
            });

        return $this->entries = $entries;
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private function cosine(array $a, array $b): float
    {
        $dot = $normA = $normB = 0.0;

        foreach ($a as $i => $value) {
            $other = $b[$i] ?? 0.0;
            $dot += $value * $other;
            $normA += $value * $value;
            $normB += $other * $other;
        }

        return $normA > 0.0 && $normB > 0.0 ? $dot / (sqrt($normA) * sqrt($normB)) : 0.0;
    }
}
