<?php

declare(strict_types=1);

namespace App\Services\Preacher;

use App\Enums\PreacherSource;
use App\Enums\ServiceSectionType;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\SpeakerEmbedding;
use Illuminate\Database\Eloquent\Builder;

/**
 * The reference library of confirmed voices (video plan §4.1f W12 step 4; register P9).
 *
 * A recording belongs to the library only when its preacher's name was confirmed: read from
 * an ID3 tag or set by hand (production's hand-entered names arrive as the latter). A model's
 * guess, a placeholder and a historic-video name are not evidence of whose voice this is, and
 * the operator treats the last as wrong (10-23). Nor is a recording that is mostly silence.
 * A talk named by hand is a reference on the same terms (P15, 12-16): sermons are one kind of talk.
 *
 * Matching is cosine similarity to each speaker's closest recording. A recording from the
 * subject's own day is skipped: a morning and evening pair share a preacher, so one cannot
 * vouch for the other.
 */
class SpeakerVoiceLibrary
{
    /** @var list<array{sermon_id: int|null, section_id: int|null, preacher_id: int, date: string|null, vector: list<float>}>|null */
    private ?array $entries = null;

    public function fingerprint(): string
    {
        $hash = hash_init('sha256');
        foreach ($this->entries() as $entry) {
            hash_update($hash, serialize($entry));
        }

        return hash_final($hash);
    }

    /**
     * Confirmed speakers ranked by their closest recording to the subject's voice.
     *
     * `recordings` is how many confirmed recordings the speaker has, which is how common they
     * are; the subject never counts toward its own speaker. `excludingPreacherId` ranks as if that speaker were absent from the library, the
     * open-set question: how would someone the library had never heard be matched? `named_talk` says the
     * speaker's closest recording is a talk the operator named in review, which P16 lets name an uncommon speaker.
     *
     * @return list<array{preacher_id: int, similarity: float, recordings: int, named_talk: bool}>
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
        $bestIsTalk = [];
        $counts = [];

        foreach ($this->entries() as $entry) {
            $itself = ($entry['sermon_id'] !== null && $entry['sermon_id'] === $subjectSermon?->id)
                || ($entry['section_id'] !== null && $entry['section_id'] === $subject->service_section_id);
            if ($itself) {
                continue;
            }
            $counts[$entry['preacher_id']] = ($counts[$entry['preacher_id']] ?? 0) + 1;

            if (($subjectDate !== null && $entry['date'] === $subjectDate) || $entry['preacher_id'] === $excludingPreacherId) {
                continue;
            }

            $similarity = $this->cosine($vector, $entry['vector']);

            if ($similarity > ($best[$entry['preacher_id']] ?? -2.0)) {
                $best[$entry['preacher_id']] = $similarity;
                $bestIsTalk[$entry['preacher_id']] = $entry['section_id'] !== null;
            }
        }

        arsort($best);

        $ranked = [];
        foreach (array_slice($best, 0, $limit, preserve_keys: true) as $preacherId => $similarity) {
            $ranked[] = ['preacher_id' => $preacherId, 'similarity' => $similarity, 'recordings' => $counts[$preacherId], 'named_talk' => $bestIsTalk[$preacherId]];
        }

        return $ranked;
    }

    /**
     * With no confirmed voice at all, nobody can be named or proposed from a voice.
     *
     * Asked on every review page, so it looks for one recording rather than loading them all.
     */
    public function isEmpty(): bool
    {
        if ($this->entries !== null) {
            return $this->entries === [];
        }

        return $this->sermonReferences()->doesntExist() && $this->talkReferences()->doesntExist();
    }

    /**
     * @return list<array{sermon_id: int|null, section_id: int|null, preacher_id: int, date: string|null, vector: list<float>}>
     */
    private function entries(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }

        $entries = [];

        $this->sermonReferences()
            ->with('sermon:id,date,preacher_id')
            ->lazyById(200)
            ->each(function (SpeakerEmbedding $row) use (&$entries): void {
                $sermon = $row->sermon;
                $vector = $row->embedding;

                if ($sermon instanceof Sermon && $sermon->preacher_id !== null && $vector !== null) {
                    $entries[] = [
                        'sermon_id' => $sermon->id,
                        'section_id' => null,
                        'preacher_id' => $sermon->preacher_id,
                        'date' => $sermon->date->toDateString(),
                        'vector' => $vector,
                    ];
                }
            });

        $this->talkReferences()
            ->with('serviceSection.processingLog:id,extracted_date')
            ->lazyById(200)
            ->each(function (SpeakerEmbedding $row) use (&$entries): void {
                $section = $row->serviceSection;
                $preacherId = $section?->publicationTalkSpeaker()['preacher_id'] ?? null;
                $vector = $row->embedding;

                if ($section instanceof ServiceSection && is_numeric($preacherId) && $vector !== null) {
                    $entries[] = [
                        'sermon_id' => null,
                        'section_id' => $section->id,
                        'preacher_id' => (int) $preacherId,
                        'date' => $section->processingLog->extracted_date?->toDateString(),
                        'vector' => $vector,
                    ];
                }
            });

        return $this->entries = $entries;
    }

    /**
     * @return Builder<SpeakerEmbedding>
     */
    private function sermonReferences(): Builder
    {
        return $this->audibleEmbeddings()
            ->whereHas('sermon', fn ($query) => $query
                ->whereNotNull('preacher_id')
                ->whereIn('preacher_source', [PreacherSource::Id3->value, PreacherSource::Manual->value]));
    }

    /**
     * P15 (12-16): talks and sermons are one kind of recording. A talk named by hand is a reference as a
     * sermon with a hand-set preacher is; an automatic name, by voice or written evidence, is not.
     *
     * @return Builder<SpeakerEmbedding>
     */
    private function talkReferences(): Builder
    {
        return $this->audibleEmbeddings()
            ->whereHas('serviceSection', fn ($query) => $query
                ->where('section_type', ServiceSectionType::ShortTalk->value)
                ->where('metadata->talk_speaker->reviewed->source', PreacherSource::Manual->value)
                ->whereNotNull('metadata->talk_speaker->reviewed->preacher_id'));
    }

    /**
     * A mostly silent reference would attract every mostly silent recording; unmeasured is excluded too.
     *
     * @return Builder<SpeakerEmbedding>
     */
    private function audibleEmbeddings(): Builder
    {
        return SpeakerEmbedding::query()
            ->where('status', SpeakerEmbedding::STATUS_EMBEDDED)
            ->where('model_version', EcapaSpeakerIdentificationService::MODEL_VERSION)
            ->where('audible_share', '>=', (float) config('media-processing.speaker_identification.naming.reference_min_audible_share', 0.70));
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
