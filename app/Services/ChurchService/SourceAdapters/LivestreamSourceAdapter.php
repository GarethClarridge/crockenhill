<?php

declare(strict_types=1);

namespace App\Services\ChurchService\SourceAdapters;

use App\Data\ChurchServiceSourceRevision;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceSource;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
use App\Services\ChurchService\ChurchServiceProjector;
use App\Support\CanonicalJson;

class LivestreamSourceAdapter
{
    public const int FORMAT_VERSION = 1;

    public const string WITHDRAWAL_FORMAT = 'livestream-withdrawal';

    public function __construct(
        private readonly ChurchServiceAssertionNormalizer $normalizer,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>|null  $serviceContent
     */
    public function adapt(
        MediaProcessingLog $processingLog,
        array $items,
        ?array $serviceContent,
    ): ChurchServiceSourceRevision {
        $assertions = $this->normalizer->normalize($items, ChurchServiceEvidenceKind::Observed);

        return new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Livestream,
            sourceKey: $processingLog->processing_id.'|v'.self::FORMAT_VERSION,
            inputHash: CanonicalJson::hash([
                'assertions' => $assertions,
                'service_content' => $serviceContent,
            ]),
            assertions: $assertions,
            processingFingerprint: [
                'format' => 'livestream-projection',
                'version' => self::FORMAT_VERSION,
                'processing_id' => $processingLog->processing_id,
                ...$this->corroborationFingerprint($processingLog),
                ...$this->corpusRoundFingerprint($processingLog),
            ],
            serviceContent: $serviceContent,
            capturedAt: $processingLog->completed_at ?? $processingLog->updated_at ?? now(),
        );
    }

    /**
     * A recompose round legitimately observes its provisional payload again before song
     * refinement. Keep that new observation distinct from the previous round's superseded
     * payload, while retries within the same round retain an identical revision identity.
     *
     * @return array<string, mixed>
     */
    private function corpusRoundFingerprint(MediaProcessingLog $processingLog): array
    {
        $round = $processingLog->latestCorpusRerunDetection();

        if ($round === null) {
            return [];
        }

        return [
            'corpus_rerun_round' => [
                'snapshot_file_sha256' => $round['snapshot_file_sha256'] ?? null,
                'dispatched_at' => $round['dispatched_at'] ?? null,
            ],
        ];
    }

    /**
     * The completeness facts {@see ChurchServiceProjector} needs to decide what this recording may
     * corroborate (plan §2.5, §0.1 slice 3).
     *
     * - `transcript_unobservable_windows` is where the transcript could not be heard, on any recording.
     *   A weekly recording that was heard throughout leaves the key out, so its revision is unchanged.
     * - `historic_import` marks the revision as coming from the archive rather than the weekly
     *   upload. It is derived here from the processing log itself, not accepted from a caller, so an
     *   archive recording cannot reach the projector looking ordinary.
     * - `corroboration_grade` is the operator-approved grade carried down from the manifest. It is
     *   deliberately allowed to be null: an archive recording whose grade never arrived must be
     *   treated as unproven, and a null the projector fails closed on is safer than a default.
     *
     * These are provenance fields. The revision's `inputHash` is computed from assertions and
     * service content only, so recording them changes no content hash and cannot invalidate an
     * approved proposal or an exported bundle.
     *
     * @return array<string, mixed>
     */
    private function corroborationFingerprint(MediaProcessingLog $processingLog): array
    {
        $windows = $processingLog->serviceTranscriptUnobservableWindows();
        $historic = ($processingLog->processing_metadata?->toArray() ?? [])['historic_import'] ?? null;

        if (! is_array($historic)) {
            return $windows === [] ? [] : ['transcript_unobservable_windows' => $windows];
        }

        $grade = $historic['corroboration_grade'] ?? null;

        return [
            'historic_import' => true,
            'corroboration_grade' => is_string($grade) ? $grade : null,
            'transcript_unobservable_windows' => $windows,
        ];
    }

    /**
     * The revision that withdraws a retired run's evidence under one of its source keys: no
     * assertions and no service content, so the service projects as if the run never reported.
     */
    public function withdrawal(MediaProcessingLog $processingLog, string $sourceKey): ChurchServiceSourceRevision
    {
        return new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Livestream,
            sourceKey: $sourceKey,
            inputHash: CanonicalJson::hash(['withdrawn' => $sourceKey]),
            assertions: [],
            processingFingerprint: [
                'format' => self::WITHDRAWAL_FORMAT,
                'version' => 1,
                'processing_id' => $processingLog->processing_id,
                'reason' => 'retired',
            ],
            capturedAt: now(),
        );
    }
}
