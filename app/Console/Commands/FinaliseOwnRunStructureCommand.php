<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\User;
use App\Services\ChurchService\OwnRunStructureFinalisation;
use Illuminate\Console\Command;
use Throwable;

/**
 * Register G19 (12-02): finalise services whose only machine evidence is our own runs to their latest
 * completed run's structure, so the historic export finds them finally reviewed. A dry run by default.
 *
 * Deletion trigger: delete with the historic import tooling at the programme's IC8 retirement.
 */
class FinaliseOwnRunStructureCommand extends Command
{
    protected $signature = 'services:finalise-own-run-structure
        {--service-ids= : Comma-separated church service ids}
        {--operation= : Every service of a completed run in this historic import operation}
        {--apply : Record the decisions; a dry run is the default}
        {--operator= : The admin user the decisions are recorded under (required with --apply)}';

    protected $description = 'Finalise own-run-only services to their latest completed run\'s structure (register G19)';

    public function handle(OwnRunStructureFinalisation $finalisation): int
    {
        $operator = $this->option('apply') ? User::query()->find((int) $this->option('operator')) : null;

        if ($this->option('apply') && ! $operator instanceof User) {
            $this->error('Pass --operator with the admin user the decisions are recorded under.');

            return self::FAILURE;
        }

        $ids = collect(explode(',', (string) $this->option('service-ids')))->map(static fn (string $id): int => (int) trim($id))->filter();

        if (is_string($this->option('operation')) && $this->option('operation') !== '') {
            $ids = $ids->merge(MediaProcessingLog::query()
                ->where('processing_metadata->historic_import->operation_id', $this->option('operation'))
                ->whereNotNull('church_service_id')
                ->pluck('church_service_id'));
        }

        $services = ChurchService::query()->whereIn('id', $ids->unique()->all())->orderBy('date')->orderBy('service')->get();

        if ($services->isEmpty()) {
            $this->error('No services selected: pass --service-ids or --operation.');

            return self::FAILURE;
        }

        $rows = [];
        $failed = false;

        foreach ($services as $service) {
            $plan = $finalisation->plan($service);
            $outcome = $plan['refusal'] === null ? "accept {$plan['accept']}, reject ".(implode(',', $plan['reject']) ?: 'none') : "left: {$plan['refusal']}";

            if ($operator instanceof User && $plan['refusal'] === null) {
                try {
                    $finalisation->apply($service, $plan, (int) $operator->id);
                    $outcome .= ' — applied';
                } catch (Throwable $exception) {
                    $failed = true;
                    $outcome .= ' — FAILED: '.$exception->getMessage();
                }
            }

            $rows[] = [$service->id, $service->date->toDateString(), $service->service->value, (string) $plan['processing_id'], $outcome];
        }

        $this->table(['Service', 'Date', 'Slot', 'Latest run', 'Outcome'], $rows);
        $this->line($operator instanceof User ? 'Applied as user '.$operator->id.'.' : 'Dry run: nothing recorded.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
