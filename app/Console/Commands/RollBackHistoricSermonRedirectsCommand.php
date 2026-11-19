<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\HistoricImportOperation;
use App\Services\Import\HistoricSermonRedirects;
use Illuminate\Console\Command;

/**
 * The rollback of a release's absorbed sermons: each goes back to the state it had before the
 * batch absorbed it, and its URLs stop redirecting.
 *
 * Delete alongside {@see ReleaseHistoricImportBatchCommand} once the accepted public release and
 * rollback observation window have closed.
 */
class RollBackHistoricSermonRedirectsCommand extends Command
{
    protected $signature = 'historic-import:roll-back-sermon-redirects
        {operation : The historic import operation id}
        {batch : The release batch key whose absorbed sermons are restored}';

    protected $description = 'Restore the sermons a released batch absorbed and remove their redirects';

    public function handle(HistoricSermonRedirects $redirects): int
    {
        $operation = HistoricImportOperation::query()
            ->where('operation_id', (string) $this->argument('operation'))
            ->first();

        if (! $operation instanceof HistoricImportOperation) {
            $this->error('No historic import operation has that id.');

            return self::FAILURE;
        }

        $restored = $redirects->rollBack($operation, (string) $this->argument('batch'));
        $this->info("Restored {$restored} absorbed sermon(s).");

        return self::SUCCESS;
    }
}
