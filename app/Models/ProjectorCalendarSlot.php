<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $notice_slug
 * @property Carbon $start_datetime
 * @property Carbon $end_datetime
 */
class ProjectorCalendarSlot extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'start_datetime' => 'datetime',
            'end_datetime' => 'datetime',
        ];
    }
}
