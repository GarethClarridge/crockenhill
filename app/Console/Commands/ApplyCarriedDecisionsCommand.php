<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\HistoricMedia\CarriedRunDecisions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use JsonException;
use Throwable;

/**
 * Applies decisions saved from retired historic runs to the runs that replaced them
 * ({@see CarriedRunDecisions}, #1467). It only reports unless given --apply.
 *
 * Deletion trigger: delete once the §4.9 re-cut batch is finished and every service in its
 * decisions file has been applied or settled by hand.
 *
 * @phpstan-import-type Decisions from CarriedRunDecisions
 */
class ApplyCarriedDecisionsCommand extends Command
{
    protected $signature = 'historic-import:apply-carried-decisions
        {file : JSON list of saved decisions, one entry a service, with times on the new recording}
        {--item=* : Only these manifest item keys}
        {--user= : ID of the user who made the decisions; required with --apply}
        {--apply : Write the decisions (default: report only)}';

    protected $description = 'Put hand-made decisions from retired historic runs back onto the runs that replaced them';

    public function handle(CarriedRunDecisions $decisions): int
    {
        $apply = (bool) $this->option('apply');
        $user = is_numeric($this->option('user')) ? User::query()->find((int) $this->option('user')) : null;

        if ($apply && ! $user instanceof User) {
            $this->error('--apply needs --user, the person who made these decisions. Nothing was written.');

            return self::FAILURE;
        }

        try {
            $entries = $this->entries();
        } catch (JsonException $exception) {
            $this->error("The decisions file cannot be read: {$exception->getMessage()}. Nothing was written.");

            return self::FAILURE;
        }

        /** @var list<string> $wanted */
        $wanted = (array) $this->option('item');
        $unknown = array_diff($wanted, array_column($entries, 'item_key'));

        if ($entries === [] || $unknown !== []) {
            $this->error($unknown === [] ? 'The decisions file is missing or empty.' : 'Not in the decisions file: '.implode(', ', $unknown).'. Nothing was written.');

            return self::FAILURE;
        }

        $rows = [];
        $refused = 0;

        foreach ($entries as $entry) {
            if ($wanted !== [] && ! in_array($entry['item_key'], $wanted, true)) {
                continue;
            }

            try {
                $outcomes = DB::transaction(fn (): array => $decisions->carry($entry, $user->id ?? 0, $apply));
            } catch (Throwable $exception) {
                $outcomes = [['item_key' => $entry['item_key'], 'decision' => 'all', 'outcome' => 'refused', 'detail' => $exception->getMessage()]];
            }

            foreach ($outcomes as $outcome) {
                $refused += (int) ($outcome['outcome'] === 'refused');
                $rows[] = [$outcome['item_key'], $outcome['decision'], $outcome['outcome'], $outcome['detail']];
            }
        }

        $this->table(['Service', 'Decision', 'Outcome', 'Detail'], $rows);
        $this->line($apply ? 'Rows marked “look” are shown for a person to compare; nothing is written for them.' : 'DRY RUN: nothing was written.');

        return $refused === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return list<Decisions>
     *
     * @throws JsonException
     */
    private function entries(): array
    {
        $file = (string) $this->argument('file');
        $path = is_file($file) ? $file : base_path($file);

        if (! is_file($path)) {
            throw new JsonException("there is no file at {$file}");
        }

        /** @var list<Decisions> $entries */
        $entries = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return $entries;
    }
}
