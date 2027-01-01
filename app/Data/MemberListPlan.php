<?php

declare(strict_types=1);

namespace App\Data;

/**
 * What a new copy of the contact list would do to the members' list.
 */
final readonly class MemberListPlan
{
    /**
     * @param  list<string>  $added
     * @param  list<string>  $removed  Addresses from an earlier copy that this one no longer has.
     * @param  list<string>  $adopted  Addresses approved by themselves that the contact list now has too.
     * @param  list<string>  $shared  New addresses that appear more than once.
     * @param  list<string>  $invalid
     */
    public function __construct(
        public array $added,
        public array $removed,
        public array $adopted,
        public array $shared,
        public array $invalid,
        public int $addressCount,
        public int $currentCount,
    ) {}

    public function changesNothing(): bool
    {
        return $this->added === [] && $this->removed === [] && $this->adopted === [];
    }

    /**
     * Why this copy cannot be used, if it cannot.
     */
    public function problem(): ?string
    {
        if ($this->invalid !== []) {
            return 'Some entries are not email addresses. Paste only the email column, and correct or remove these entries.';
        }

        if ($this->addressCount === 0) {
            return 'There are no email addresses here.';
        }

        return null;
    }

    /**
     * A copy with many addresses missing is more likely to be incomplete than right.
     */
    public function looksIncomplete(): bool
    {
        return count($this->removed) * 4 > $this->currentCount;
    }

    /**
     * Ties an approval to the changes that were on the screen.
     */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([$this->added, $this->removed, $this->adopted, $this->invalid]));
    }
}
