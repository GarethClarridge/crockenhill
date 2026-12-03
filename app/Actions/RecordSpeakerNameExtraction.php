<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\SpeakerNameDocument;
use App\Data\SpeakerNameReading;
use App\Models\SpeakerNameExtraction;
use App\Services\Preacher\SpeakerNameMentionResolver;
use Illuminate\Support\Facades\DB;

/**
 * Stores one reading of one document's named speakers (W12 step 3, P9). Assigns nothing.
 *
 * A reading of an unchanged document (same input hash, which covers the extractor versions)
 * is `unchanged`; a new one supersedes the current extraction instead of overwriting it.
 */
class RecordSpeakerNameExtraction
{
    public function __construct(private readonly SpeakerNameMentionResolver $resolver) {}

    /**
     * Whether a completed extraction already exists for this exact document.
     */
    public function isCurrent(SpeakerNameDocument $document): bool
    {
        return SpeakerNameExtraction::query()->current()
            ->where('source_type', $document->sourceType)
            ->where('source_id', $document->sourceId)
            ->where('input_hash', $document->inputHash())
            ->where('status', 'completed')
            ->exists();
    }

    /**
     * @return 'stored'|'unchanged'
     */
    public function record(SpeakerNameDocument $document, SpeakerNameReading $reading): string
    {
        return DB::transaction(function () use ($document, $reading): string {
            $current = SpeakerNameExtraction::query()->current()
                ->where('source_type', $document->sourceType)
                ->where('source_id', $document->sourceId)
                ->lockForUpdate()
                ->get();

            $sameInput = $current->first(fn (SpeakerNameExtraction $extraction): bool => $extraction->input_hash === $document->inputHash()
                && $extraction->status === 'completed');
            if ($sameInput instanceof SpeakerNameExtraction) {
                return 'unchanged';
            }

            SpeakerNameExtraction::query()->whereKey($current->modelKeys())->update(['superseded_at' => now()]);

            $extraction = SpeakerNameExtraction::query()->create([
                'source_type' => $document->sourceType,
                'source_id' => $document->sourceId,
                'input_hash' => $document->inputHash(),
                'extractor_version' => (string) ($document->versions['extractor'] ?? 'unknown'),
                'document_date' => $document->date,
                'document_service' => $document->service,
                'status' => $reading->status,
                'mention_count' => count($reading->mentions),
                'provenance' => [
                    'document' => $document->provenance,
                    'versions' => $document->versions,
                    'reading' => $reading->provenance,
                    'reason' => $reading->reason,
                ],
            ]);

            foreach ($reading->mentions as $mention) {
                $target = $this->resolver->target($document->date, $document->service, $mention['service_reference']);
                $name = $this->resolver->preacher($mention['name']);

                $extraction->mentions()->create([
                    'target_date' => $target['date'],
                    'target_service' => $target['service'],
                    'service_reference' => $mention['service_reference'],
                    'role' => $mention['role'],
                    'spoken_name' => $mention['name'],
                    'organisation' => $mention['organisation'],
                    'quote' => $mention['quote'],
                    'cue_start' => $document->passages[$mention['passage']]['start'] ?? null,
                    'resolution' => $name['resolution'],
                    'preacher_id' => $name['preacher_id'],
                    'candidate_preacher_ids' => $name['candidate_preacher_ids'],
                ]);
            }

            return 'stored';
        });
    }
}
