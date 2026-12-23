<?php

declare(strict_types=1);

namespace App\Services\Import;

use DateTimeImmutable;

/**
 * What a historic approval or round cover must say about the backup behind it: which dump, its
 * SHA-256, and the day that dump was last restored as a test (IR8).
 *
 * The dump sits outside the application, so this proves the receipt's shape and never the backup.
 * It carries no age limit: how old a tested dump may be is the signer's judgement.
 */
final class HistoricBackupReceipt
{
    /** What is wrong with the receipt, worded to follow "backup receipt", or null when it is usable. */
    public static function problem(mixed $receipt): ?string
    {
        if (! is_array($receipt)) {
            return 'must name dump, sha256 and test_restored_on';
        }

        $fields = array_keys($receipt);
        sort($fields);

        if ($fields !== ['dump', 'sha256', 'test_restored_on']) {
            return 'must hold exactly dump, sha256 and test_restored_on';
        }

        if (! is_string($receipt['dump']) || trim($receipt['dump']) === '') {
            return 'does not name its dump';
        }

        if (! is_string($receipt['sha256']) || preg_match('/\A[a-f0-9]{64}\z/', $receipt['sha256']) !== 1) {
            return 'has no valid SHA-256 for its dump';
        }

        $restoredOn = is_string($receipt['test_restored_on'])
            ? DateTimeImmutable::createFromFormat('!Y-m-d', $receipt['test_restored_on'])
            : false;

        if ($restoredOn === false || $restoredOn->format('Y-m-d') !== $receipt['test_restored_on']) {
            return 'has no valid test_restored_on date (YYYY-MM-DD)';
        }

        return $receipt['test_restored_on'] > now()->toDateString()
            ? 'has a test_restored_on date in the future'
            : null;
    }
}
