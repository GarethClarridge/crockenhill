<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Community meetings the church no longer advertises (#1557). Their addresses lead to /community
 * and they are kept off public lists, whether or not their page and meeting records still exist.
 *
 * The "Family Talk" children's talk in services is unrelated and is not affected.
 *
 * To bring a hidden meeting back: take it out of HIDDEN, then set its page's `admin` to `no`.
 */
final class WithdrawnMeetings
{
    /**
     * Finished for good, so their addresses redirect permanently.
     *
     * @var list<string>
     */
    public const array RETIRED = ['family-talk', 'adventurers', '1150', 'messy-church'];

    /**
     * May run again, so the page and records are kept and the redirects are temporary. Each lists
     * its older addresses, which go straight to /community.
     *
     * @var array<string, list<string>>
     */
    public const array HIDDEN = [
        'buzz-club' => ['buzz-club', 'whats-on/buzz-club', 'whatson/buzzclub'],
    ];

    /**
     * @return list<string>
     */
    public static function slugs(): array
    {
        return [...self::RETIRED, ...array_keys(self::HIDDEN)];
    }
}
