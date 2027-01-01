<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Support\Carbon;

/**
 * One saved change to the rota: who made it, when, and each field before and after.
 *
 * The name is kept as it was, so the history still reads after an account is removed.
 *
 * @property int $id
 * @property int $rota_sunday_id
 * @property int|null $rota_service_plan_id Null for the Sunday's own details
 * @property bool $is_notice Whether it is about one of the Sunday's notices
 * @property int|null $user_id
 * @property string $user_name
 * @property list<array{field: string, from: string|null, to: string|null}> $changes
 * @property Carbon $created_at
 * @property-read RotaOperation|null $operation The change to several services that this was part of
 */
class RotaChange extends Model
{
    public const null UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [
        'rota_sunday_id',
        'rota_service_plan_id',
        'is_notice',
        'user_id',
        'user_name',
        'changes',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rota_sunday_id' => 'integer',
            'rota_service_plan_id' => 'integer',
            'is_notice' => 'boolean',
            'user_id' => 'integer',
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return HasOneThrough<RotaOperation, RotaOperationChange, $this> */
    public function operation(): HasOneThrough
    {
        return $this->hasOneThrough(RotaOperation::class, RotaOperationChange::class, 'rota_change_id', 'id', 'id', 'rota_operation_id');
    }

    /** Who and when, in UK time. */
    public function byline(): string
    {
        return $this->user_name.', '.$this->created_at->copy()->setTimezone('Europe/London')->format('j M Y, H:i');
    }
}
