<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\HistoricImportOperation;
use App\Services\HistoricMedia\HistoricAudioServiceDispatcher;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Dispatch named 2003–2013 audio-only services from the approved identity
 * bindings under a historic import operation (audio-only plan §12.1 item 1).
 *
 * Delete alongside the other historic import tooling at the historic plan's closeout
 * (IC8), once every audio-only service has been released or ruled out.
 */
class DispatchHistoricAudioServicesCommand extends Command
{
    protected $signature = 'historic-import:dispatch-audio-services
        {bindings : The approved identity-bindings JSON; its sha256 must be the operation plan hash}
        {--operation= : Historic import operation id the runs belong to}
        {--occasion=* : Occasion key to dispatch (repeat for each); the whole corpus is never the default}
        {--dry-run : Check every named service and report, dispatching nothing}';

    protected $description = 'Dispatch named audio-only historic services as whole services recorded as sound';

    public function handle(HistoricAudioServiceDispatcher $dispatcher): int
    {
        $operation = HistoricImportOperation::query()->where('operation_id', (string) $this->option('operation'))->first();

        if (! $operation instanceof HistoricImportOperation) {
            $this->error('Name an existing historic import operation with --operation.');

            return self::FAILURE;
        }

        /** @var list<string> $occasions */
        $occasions = array_values(array_filter((array) $this->option('occasion'), 'is_string'));

        try {
            $results = $dispatcher->dispatch((string) $this->argument('bindings'), $operation, $occasions, (bool) $this->option('dry-run'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(['Occasion', 'Outcome', 'Processing id', 'Detail'], array_map(
            static fn (array $result): array => [$result['occasion_key'], $result['outcome'], $result['processing_id'] ?? '', $result['detail'] ?? ''],
            $results,
        ));

        return in_array('refused', array_column($results, 'outcome'), true) ? self::FAILURE : self::SUCCESS;
    }
}
