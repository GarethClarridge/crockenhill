<?php

declare(strict_types=1);

namespace App\Services\Monitoring\Checks;

use App\Services\Monitoring\EmailDelivery;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * Fails while the mail service refuses the website's email. Failing also makes `health:check` try a
 * warning email every hour, and the first one accepted clears it.
 */
class EmailDeliveryCheck extends Check
{
    public function run(): Result
    {
        $refusedSince = app(EmailDelivery::class)->refusedSince();

        if ($refusedSince === null) {
            return Result::make()->ok()->shortSummary('No refusals');
        }

        return Result::make()
            ->failed("Emails have been refused since {$refusedSince->format('j F Y, H:i')}, so the website cannot send email. If this reached you as an email, sending works again.")
            ->shortSummary('Refused');
    }
}
