<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What one operation did to one service or one series item, as column values that can be put back.
 *
 * {@see RotaChange} is the same change to a service in words, for people to read.
 *
 * @property int $id
 * @property int $rota_operation_id
 * @property int|null $rota_service_plan_id Set for a service
 * @property int|null $rota_series_item_id Set for a series item
 * @property int|null $rota_change_id The service's own history line
 * @property array<string, mixed> $before Only the columns that changed. Empty for a service whose item changed and whose words did not
 * @property array<string, mixed> $after
 * @property int|null $version_after The service's version once saved. Any other version means somebody has edited it since
 * @property-read RotaOperation $operation
 */
class RotaOperationChange extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'rota_operation_id',
        'rota_service_plan_id',
        'rota_series_item_id',
        'rota_change_id',
        'before',
        'after',
        'version_after',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rota_operation_id' => 'integer',
            'rota_service_plan_id' => 'integer',
            'rota_series_item_id' => 'integer',
            'rota_change_id' => 'integer',
            'before' => 'array',
            'after' => 'array',
            'version_after' => 'integer',
        ];
    }

    /** @return BelongsTo<RotaOperation, $this> */
    public function operation(): BelongsTo
    {
        return $this->belongsTo(RotaOperation::class, 'rota_operation_id');
    }
}
