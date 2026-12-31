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
 * @property list<string>|null $failed_dates Those of them on which it should have copied the event, so an earlier copy may be out of date
 */
class CalendarSync extends Model
{
    /** @use HasFactory<CalendarSyncFactory> */
    use HasFactory;

    /** The sync runs every four hours. After this long without one, the calendar may have changed. */
    public const int TRUSTED_HOURS = 24;

    public $timestamps = false;

    protected $fillable = ['synced_at', 'skipped_dates', 'failed_dates'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'synced_at' => 'datetime',
            'skipped_dates' => 'array',
            'failed_dates' => 'array',
        ];
    }

    public function failedBetween(string $first, string $last): bool
    {
        return array_any($this->failed_dates ?? [], fn (string $date): bool => $date >= $first && $date <= $last);
    }

    public function skipped(string $date): bool
    {
        return in_array($date, $this->skipped_dates, true);
    }

    /** Whether the sync left out an event on any of these days, the last included. */
    public function skippedBetween(string $first, string $last): bool
    {
        return array_any($this->skipped_dates, static fn (string $date): bool => $date >= $first && $date <= $last);
    }
}
