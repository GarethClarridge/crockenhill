<?php

declare(strict_types=1);

namespace App\Services\Members;

use App\Data\MemberListPlan;
use App\Enums\MemberEmailSource;
use App\Models\MemberEmail;
use Illuminate\Support\Collection;

/**
 * Compares a pasted copy of the contact list's email column with the members' list.
 */
class MemberListPlanner
{
    /**
     * @param  list<string>  $confirmedShared  Addresses listed twice that the administrator has said to add.
     * @param  Collection<int, MemberEmail>|null  $current
     */
    public function plan(string $pasted, array $confirmedShared = [], ?Collection $current = null): MemberListPlan
    {
        $current ??= MemberEmail::query()->get();
        $sources = $current->mapWithKeys(fn (MemberEmail $entry): array => [$entry->email => $entry->source])->all();

        [$counts, $invalid] = $this->read($pasted);

        $added = [];
        $adopted = [];
        $shared = [];

        foreach ($counts as $email => $count) {
            $source = $sources[$email] ?? null;

            if ($source === MemberEmailSource::Approved) {
                $adopted[] = $email;
            }

            if ($source !== null) {
                continue;
            }

            if ($count > 1) {
                $shared[] = $email;
            }

            if ($count === 1 || in_array($email, $confirmedShared, true)) {
                $added[] = $email;
            }
        }

        $fromContactList = array_keys(array_filter(
            $sources,
            static fn (MemberEmailSource $source): bool => $source === MemberEmailSource::ContactList,
        ));

        return new MemberListPlan(
            added: self::sorted($added),
            removed: self::sorted(array_diff($fromContactList, array_keys($counts))),
            adopted: self::sorted($adopted),
            shared: self::sorted($shared),
            invalid: $invalid,
            addressCount: count($counts),
            currentCount: count($fromContactList),
        );
    }

    /**
     * Blank cells and a heading are passed over, as a spreadsheet column has both.
     *
     * @return array{array<string, int>, list<string>} How often each address appears, and what is not one.
     */
    private function read(string $pasted): array
    {
        $counts = [];
        $invalid = [];

        foreach (preg_split('/[\r\n,;\t]+/', $pasted) ?: [] as $cell) {
            $cell = preg_replace('/^[\s\p{Z}\p{Cf}"\']+|[\s\p{Z}\p{Cf}"\']+$/u', '', $cell) ?? $cell;

            if ($cell === '' || preg_match('/^e-?mail( address(es)?)?$/i', $cell) === 1) {
                continue;
            }

            $email = MemberEmail::normalise($cell);

            if (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $invalid[] = $cell;

                continue;
            }

            $counts[$email] = ($counts[$email] ?? 0) + 1;
        }

        return [$counts, $invalid];
    }

    /**
     * @param  array<int, string>  $emails
     * @return list<string>
     */
    private static function sorted(array $emails): array
    {
        sort($emails);

        return $emails;
    }
}
