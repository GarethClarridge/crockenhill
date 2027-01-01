<?php

declare(strict_types=1);

namespace App\Data;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\ComparesCastableAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * @implements CastsAttributes<list<PlannedServiceItem>|null, list<PlannedServiceItem>|null>
 */
class PlannedServiceItemsCast implements CastsAttributes, ComparesCastableAttributes
{
    /** @return list<PlannedServiceItem>|null */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        $items = is_string($value) ? json_decode($value, true) : null;

        return is_array($items) ? array_values(array_filter(array_map(PlannedServiceItem::fromArray(...), $items))) : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null
            ? null
            : json_encode(array_map(static fn (PlannedServiceItem $item): array => $item->toArray(), $value), JSON_THROW_ON_ERROR);
    }

    /** By what the items say, as MySQL gives JSON back with its keys in another order. */
    public function compare(Model $model, string $key, mixed $firstValue, mixed $secondValue): bool
    {
        return $this->get($model, $key, $firstValue, []) == $this->get($model, $key, $secondValue, []);
    }
}
