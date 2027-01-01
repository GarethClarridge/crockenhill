<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Rota\BankHolidays;
use Illuminate\Console\Command;
use Throwable;

/**
 * Brings the bank holidays on the Sunday rota up to date. The dates are part of the code, so run it in
 * a local checkout and commit the file: a change made on the live site would go with the next release.
 */
class RefreshBankHolidaysCommand extends Command
{
    protected $signature = 'rota:refresh-bank-holidays';

    protected $description = 'Update resources/bank-holidays.json from GOV.UK, to be committed';

    public function handle(BankHolidays $bankHolidays): int
    {
        if ($this->laravel->environment('production')) {
            $this->error('Run this in a local checkout and commit the file. Nothing has changed here.');

            return self::FAILURE;
        }

        try {
            $years = $bankHolidays->refresh();
        } catch (Throwable $exception) {
            $this->error("The bank holidays were not updated, and the ones already stored are kept. {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Bank holidays stored for {$years}. Check the change to resources/bank-holidays.json and commit it.");

        return self::SUCCESS;
    }
}
