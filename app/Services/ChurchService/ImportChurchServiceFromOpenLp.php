<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Data\OpenLpImportResult;
use App\Data\OpenLpParseResult;
use App\Enums\ChurchServiceItemSource;
use App\Enums\SermonService;
use App\Models\ChurchService;
use App\Services\ChurchService\SourceAdapters\OpenLpSourceAdapter;
use App\Services\Song\OpenLpServiceParser;
use App\Traits\SanitizesLogData;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class ImportChurchServiceFromOpenLp
{
    use SanitizesLogData;

    public function __construct(
        private readonly OpenLpServiceParser $parser,
        private readonly ChurchServiceSongLinker $songLinker,
        private readonly IngestChurchServiceSourceRevision $ingestSourceRevision,
        private readonly OpenLpSourceAdapter $sourceAdapter,
        private readonly ChurchServiceIdentityResolver $identityResolver,
    ) {}

    /**
     * A caller that resolves the date and service itself (a person's choice, or
     * a curation manifest) passes both; otherwise the filename must say.
     *
     * @throws ModelNotFoundException
     * @throws OpenLpServiceUnknownException
     */
    public function import(
        UploadedFile $uploadedFile,
        ?string $batchHash = null,
        ?string $resolvedDate = null,
        ?SermonService $resolvedService = null,
        ?string $approvedInputHash = null,
    ): OpenLpImportResult {
        $parsed = $this->parser->parse($uploadedFile);
        $parsed = $this->withManifestIdentity($parsed, $resolvedDate, $resolvedService);

        if (! $parsed->serviceKnown) {
            throw OpenLpServiceUnknownException::forDate($parsed->date);
        }

        $existingService = $this->identityResolver->resolve($parsed->date, $parsed->service);

        if ($existingService instanceof ChurchService) {
            return $this->importIntoExistingService($uploadedFile, $parsed, $existingService, $batchHash, $approvedInputHash);
        }

        return $this->importAsNewService($uploadedFile, $parsed, $batchHash, $approvedInputHash);
    }

    /**
     * @throws ModelNotFoundException
     */
    private function importIntoExistingService(
        UploadedFile $uploadedFile,
        OpenLpParseResult $parsed,
        ChurchService $existingService,
        ?string $batchHash,
        ?string $approvedInputHash,
    ): OpenLpImportResult {
        $linkResult = [
            'dry_run' => false,
            'processed' => 0,
            'matched' => 0,
            'unmatched' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'cleared' => 0,
            'match_types' => [],
        ];

        $churchService = DB::transaction(function () use ($uploadedFile, $parsed, $existingService, $batchHash, $approvedInputHash, &$linkResult): ChurchService {
            try {
                $existingMetadata = $existingService->import_metadata?->toArray() ?? [];
                $existingService->fill([
                    'original_filename' => $uploadedFile->getClientOriginalName(),
                    'import_metadata' => array_replace_recursive($existingMetadata, $parsed->importMetadata),
                ]);
                $existingService->save();
            } catch (UniqueConstraintViolationException) {
                $existingService = ChurchService::query()
                    ->where('date', $parsed->date)
                    ->where('service', $parsed->service->value)
                    ->firstOrFail();
            }

            /*
             * Every plan projects through the evidence projector; the compatibility structure
             * merge was retired on 2026-12-10 (service review backlog plan, slice 3). A plan that
             * would delete rows no evidence explains is staged as a merge proposal by the ingest.
             */
            $this->ingestSourceRevision->execute(
                $existingService,
                $this->sourceAdapter->adapt(
                    $uploadedFile,
                    $parsed,
                    $batchHash,
                    $approvedInputHash,
                ),
            );

            $churchService = $existingService->fresh(['items']) ?? $existingService;
            $linkResult = $this->songLinker->linkForService($churchService);

            return $churchService;
        });

        Log::warning('Church service imported from OpenLP (existing)', $this->sanitizeArrayForLog([
            'admin_id' => auth()->id(),
            'church_service_id' => $churchService->id,
            'filename' => $uploadedFile->getClientOriginalName(),
        ]));

        return new OpenLpImportResult(
            churchService: $churchService,
            parseResult: $parsed,
            wasCreated: false,
            syncResult: [],
            linkResult: $linkResult,
        );
    }

    private function withManifestIdentity(
        OpenLpParseResult $parsed,
        ?string $resolvedDate,
        ?SermonService $resolvedService,
    ): OpenLpParseResult {
        if ($resolvedDate === null && ! $resolvedService instanceof SermonService) {
            return $parsed;
        }

        if ($resolvedDate === null || ! $resolvedService instanceof SermonService) {
            throw new InvalidArgumentException('A resolved OpenLP identity must specify both date and service.');
        }

        return new OpenLpParseResult(
            date: $resolvedDate,
            service: $resolvedService,
            items: $parsed->items,
            needsReview: $parsed->needsReview,
            importMetadata: $parsed->importMetadata,
        );
    }

    /**
     * @throws ModelNotFoundException
     */
    private function importAsNewService(
        UploadedFile $uploadedFile,
        OpenLpParseResult $parsed,
        ?string $batchHash,
        ?string $approvedInputHash,
    ): OpenLpImportResult {
        $wasCreated = false;
        $linkResult = [
            'dry_run' => false,
            'processed' => 0,
            'matched' => 0,
            'unmatched' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'cleared' => 0,
            'match_types' => [],
        ];

        try {
            $churchService = DB::transaction(function () use ($uploadedFile, $parsed, $batchHash, $approvedInputHash, &$wasCreated, &$linkResult): ChurchService {
                $churchService = ChurchService::query()->firstOrNew([
                    'date' => $parsed->date,
                    'service' => $parsed->service->value,
                ]);

                $wasCreated = ! $churchService->exists;
                $existingMetadata = $churchService->import_metadata?->toArray() ?? [];

                $churchService->fill([
                    'source' => ChurchServiceItemSource::OpenLp->value,
                    'original_filename' => $uploadedFile->getClientOriginalName(),
                    'needs_review' => $parsed->needsReview,
                    'import_metadata' => array_replace_recursive($existingMetadata, $parsed->importMetadata),
                ]);
                $churchService->save();

                $this->ingestSourceRevision->execute(
                    $churchService,
                    $this->sourceAdapter->adapt($uploadedFile, $parsed, $batchHash, $approvedInputHash),
                );
                $linkResult = $this->songLinker->linkForService($churchService);

                return $churchService->fresh(['items']) ?? $churchService;
            });
        } catch (UniqueConstraintViolationException) {
            $churchService = ChurchService::query()
                ->where('date', $parsed->date)
                ->where('service', $parsed->service->value)
                ->firstOrFail();

            return $this->importIntoExistingService($uploadedFile, $parsed, $churchService, $batchHash, $approvedInputHash);
        }

        Log::warning('Church service imported from OpenLP (new)', $this->sanitizeArrayForLog([
            'admin_id' => auth()->id(),
            'church_service_id' => $churchService->id,
            'filename' => $uploadedFile->getClientOriginalName(),
        ]));

        return new OpenLpImportResult(
            churchService: $churchService,
            parseResult: $parsed,
            wasCreated: $wasCreated,
            syncResult: [],
            linkResult: $linkResult,
        );
    }
}
