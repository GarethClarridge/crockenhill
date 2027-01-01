<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * A part of the Sunday rota that one person saves at a time: a service, or the Sunday's own details.
 *
 * @property int $version Goes up by one with each change, so a save made from an older copy is refused.
 */
interface RotaEntry
{
    /**
     * Every field as the change history shows it.
     *
     * @return array<string, string|null>
     */
    public function summary(): array;

    /**
     * What a blank means in the change history, for each field where it isn't simply blank.
     *
     * @return array<string, string>
     */
    public function meaningsOfBlank(): array;

    /** @return array{rota_sunday_id: int, rota_service_plan_id: int|null, is_notice?: false} */
    public function changeKeys(): array;
}
