<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\RotaRole;

/**
 * Who is down for one role at a service, and whether they were named for it or do it as usual.
 */
final readonly class RotaDuty
{
    /**
     * @param  RotaRole|null  $inheritedFrom  The role whose person does this one too, or null when somebody was named for it or nobody is down
     */
    public function __construct(public ?string $person, public ?RotaRole $inheritedFrom = null) {}

    public function isInherited(): bool
    {
        return $this->inheritedFrom !== null;
    }

    /** The name, with why it is them when nobody was named: “David (leading the service)”. */
    public function label(): ?string
    {
        return $this->inheritedFrom === null ? $this->person : "{$this->person} ({$this->inheritedFrom->doing()})";
    }
}
