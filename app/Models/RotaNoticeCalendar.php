<?php

declare(strict_types=1);

namespace App\Models;

use App\Data\NoticeEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What the church calendar held for one Sunday's notices when `FillRotaNotices` last read it. The
 * Sunday's own copy, so a bad sync cannot empty it, and a past Sunday keeps what it had.
 *
 * @phpstan-import-type NoticeEventArray from NoticeEvent
 *
 * @property int $id
 * @property int $rota_sunday_id
 * @property list<NoticeEventArray> $events
 * @property Carbon|null $read_at When the calendar was last read in full, or null if it never was
 */
class RotaNoticeCalendar extends Model
{
    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['rota_sunday_id', 'events', 'read_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rota_sunday_id' => 'integer',
            'events' => 'array',
            'read_at' => 'datetime',
        ];
    }

    /** @return list<NoticeEvent> */
    public function noticeEvents(): array
    {
        return array_map(NoticeEvent::fromArray(...), $this->events);
    }
}
