<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\CalendarSyncFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What the last finished calendar sync could not copy. There is one row at most, and none when the
 * sync has not run or left out an event without knowing its day.
 *
 * @property int $id
 * @property Carbon $synced_at
 * @property list<string> $skipped_dates UK days, as Y-m-d, with an event the sync left out
 */
class CalendarSync extends Model
{
    /** @use HasFactory<CalendarSyncFactory> */
    use HasFactory;

    /** The sync runs every four hours. After this long without one, the calendar may have changed. */
    public const int TRUSTED_HOURS = 24;

    public $timestamps = false;

    protected $fillable = ['synced_at', 'skipped_dates'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'synced_at' => 'datetime',
            'skipped_dates' => 'array',
        ];
    }

    public function skipped(string $date): bool
    {
        return in_array($date, $this->skipped_dates, true);
    }
}
