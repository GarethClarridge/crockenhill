<?php

declare(strict_types=1);

namespace App\Models;

use App\Data\NoticeEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An admin's change to one Sunday's notices: a notice added, reworded or removed. The calendar's own
 * notices have no row. `SaveRotaNotice` writes these, and `SundayNotices` puts the two together.
 *
 * @phpstan-import-type NoticeEventArray from NoticeEvent
 *
 * @property int $id
 * @property int $rota_sunday_id
 * @property string|null $text Null while the words are still the calendar's
 * @property list<NoticeEventArray>|null $events The calendar events it is about, as they were when it was changed. Null for one an admin added.
 * @property bool $is_removed
 * @property int $version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class RotaNotice extends Model
{
    /** @var array<string, mixed> */
    protected $attributes = [
        'is_removed' => false,
        'version' => 1,
    ];

    /** @var list<string> */
    protected $fillable = ['rota_sunday_id', 'text', 'events', 'is_removed'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rota_sunday_id' => 'integer',
            'events' => 'array',
            'is_removed' => 'boolean',
            'version' => 'integer',
        ];
    }

    /** @return list<NoticeEvent> */
    public function noticeEvents(): array
    {
        return array_map(NoticeEvent::fromArray(...), $this->events ?? []);
    }
}
