<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Data\PortableChurchServiceSourceRevision;
use App\Enums\ChurchServiceSource;
use App\Enums\SermonService;
use App\Models\ChurchService;
use App\Models\ChurchServiceSourceRecord;
use App\Services\ChurchService\ChurchServiceEvidenceSet;
use App\Services\ChurchService\ChurchServiceIdentityResolver;
use App\Services\ChurchService\SourceAdapters\LivestreamSourceAdapter;
use App\Services\HistoricMedia\HistoricProcessingResultBundle;
use App\Services\Import\HistoricImportProductionGuard;
use App\Support\CanonicalJson;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Delete at IC8 once the historic video convergence rounds and their audits are complete.
 */
class PrepareHistoricServiceIdentitiesCommand extends Command
{
    protected $signature = 'service-tracking:prepare-historic-service-identities
        {media-bundle : Private Bundle A JSON file}
        {--apply : Create the missing recording-only identities}
        {--plan-hash= : Exact plan hash printed by the dry run}
        {--operation-id= : Operation identifier from the approved round}';

    protected $description = 'Prepare missing church-service identities whose only evidence is the recording in Bundle A';

    public function handle(
        HistoricProcessingResultBundle $bundles,
        ChurchServiceEvidenceSet $evidenceSet,
        ChurchServiceIdentityResolver $identities,
        HistoricImportProductionGuard $guard,
    ): int {
        try {
            $path = (string) $this->argument('media-bundle');
            if (! is_file($path) || ! is_readable($path)) {
                throw new RuntimeException("Bundle file is missing or unreadable: {$path}");
            }

            $bundle = $bundles->decode((string) file_get_contents($path));
            $services = $this->classify($bundle['services'], $evidenceSet);
            $planHash = CanonicalJson::hash([
                'format' => 'crockenhill-historic-service-identity-plan',
                'bundle_hash' => $bundle['bundle_hash'],
                'identities' => array_keys(array_filter($services, static fn (array $service): bool => $service['recording_only'])),
            ]);
            $apply = (bool) $this->option('apply');
            if ($apply) {
                $provided = $this->option('plan-hash');
                if (! is_string($provided) || ! hash_equals($planHash, $provided)) {
                    throw new RuntimeException('Apply requires the exact plan hash from the dry run.');
                }

                $operation = $this->option('operation-id');
                $refusal = $guard->refusalFor(
                    'service-tracking:prepare-historic-service-identities --apply',
                    is_string($operation) ? $operation : null,
                    roundCorpusHash: $bundle['batch_hash'],
                    planHash: $planHash,
                );
                if ($refusal !== null) {
                    throw new RuntimeException($refusal);
                }
            }

            $results = DB::transaction(function () use ($services, $identities, $apply): array {
                $results = [];
                foreach ($services as $identity => $service) {
                    $existing = $identities->resolve($service['date'], $service['slot']);
                    if ($existing instanceof ChurchService) {
                        $results[] = [$identity, 'Already present'];
                    } elseif (! $service['recording_only']) {
                        $results[] = [$identity, 'Missing source-lane prerequisite'];
                    } elseif ($apply) {
                        $row = new ChurchService([
                            'date' => $service['date'],
                            'service' => $service['slot'],
                            'source' => ChurchServiceSource::Livestream->value,
                            'needs_review' => false,
                        ]);
                        if (! $row->saveQuietly()) {
                            throw new RuntimeException("Could not create church-service identity {$identity}.");
                        }
                        $results[] = [$identity, 'Created'];
                    } else {
                        $results[] = [$identity, 'Would create'];
                    }
                }

                return $results;
            }, attempts: 3);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(['Identity', 'Result'], $results);
        $this->line("Plan hash: {$planHash}");

        return self::SUCCESS;
    }

    /**
     * @param  list<array<string, mixed>>  $services
     * @return array<string, array{date: string, slot: SermonService, recording_only: bool}>
     */
    private function classify(array $services, ChurchServiceEvidenceSet $evidenceSet): array
    {
        $identities = [];
        foreach ($services as $service) {
            $date = $service['date'];
            $slot = SermonService::tryFrom($service['service']);
            if ($slot === null || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) {
                throw new RuntimeException("Invalid church-service identity {$date}|{$service['service']}.");
            }

            $revision = $service['livestream_source_revision'];
            $run = $service['media_graph']['processing_key'];
            $fingerprint = $revision['processing_fingerprint'] ?? null;
            $recordingOnly = false;
            if (PortableChurchServiceSourceRevision::verify(ChurchServiceSource::Livestream, $revision) !== null
                && ($revision['payload_complete'] ?? null) === true
                && ($revision['source_key'] ?? null) === $run.'|v'.LivestreamSourceAdapter::FORMAT_VERSION
                && is_array($fingerprint)
                && ($fingerprint['format'] ?? null) === 'livestream-projection'
                && ($fingerprint['processing_id'] ?? null) === $run) {
                $record = (new ChurchServiceSourceRecord)->forceFill([
                    'id' => -1,
                    'source' => ChurchServiceSource::Livestream,
                    'source_key' => $revision['source_key'],
                    'revision_hash' => $revision['revision_hash'],
                    'processing_fingerprint' => $fingerprint,
                ]);
                $recordingOnly = hash_equals($service['evidence_set_hash'], $evidenceSet->hash(collect([$record])));
            }

            $identities[$date.'|'.$slot->value] = ['date' => $date, 'slot' => $slot, 'recording_only' => $recordingOnly];
        }

        ksort($identities);

        return $identities;
    }
}
