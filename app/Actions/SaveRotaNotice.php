<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\NoticeEvent;
use App\Data\SundayNotice;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Models\RotaChange;
use App\Models\RotaNotice;
use App\Models\RotaSunday;
use App\Models\User;
use App\Services\Rota\SundayNotices;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Saves an admin's change to a Sunday's notices and records it.
 *
 * The Sunday is locked and the notice found again by its token, so a notice that somebody else or the
 * calendar has changed since it was shown is refused, not overwritten.
 */
class SaveRotaNotice
{
    private const string REMOVED = 'Removed';

    public function __construct(
        private readonly SundayNotices $notices,
    ) {}

    public function add(RotaSunday $sunday, string $text, User $user): void
    {
        DB::transaction(function () use ($sunday, $text, $user): void {
            RotaNotice::query()->create(['rota_sunday_id' => $sunday->id, 'text' => $text]);
            $this->record($sunday, $user, null, $text);
        });
    }

    /**
     * Saving the same words again says they still hold, whatever has changed in the calendar.
     *
     * @return bool Whether anything changed
     *
     * @throws RotaEntryChangedElsewhere
     */
    public function reword(RotaSunday $sunday, string $token, string $text, User $user): bool
    {
        return $this->change($sunday, $token, $user, function (SundayNotice $notice, RotaNotice $change) use ($text): string|false {
            if ($text === $notice->text && ! $notice->isOutOfDate) {
                return false;
            }

            $change->fill(['text' => $text, 'events' => $this->eventsOf($notice)]);

            return $text;
        });
    }

    /**
     * Removing one that is already removed says it should stay out, whatever has changed in the calendar.
     *
     * @throws RotaEntryChangedElsewhere
     */
    public function remove(RotaSunday $sunday, string $token, User $user): void
    {
        $this->change($sunday, $token, $user, function (SundayNotice $notice, RotaNotice $change): string {
            // Words written before the calendar changed are not kept to be put back.
            $text = $notice->isOutOfDate || ! $notice->isReworded ? null : $notice->text;
            $change->fill(['text' => $text, 'events' => $this->eventsOf($notice), 'is_removed' => true]);

            return self::REMOVED;
        });
    }

    /** @throws RotaEntryChangedElsewhere */
    public function putBack(RotaSunday $sunday, string $token, User $user): void
    {
        $this->change($sunday, $token, $user, function (SundayNotice $notice, RotaNotice $change): string {
            $change->is_removed = false;

            return $notice->text;
        });
    }

    /** @throws RotaEntryChangedElsewhere */
    public function useCalendarWords(RotaSunday $sunday, string $token, User $user): void
    {
        $this->change($sunday, $token, $user, function (SundayNotice $notice, RotaNotice $change): ?string {
            $change->text = null;

            return $notice->calendarText;
        });
    }

    /**
     * @param  Closure(SundayNotice, RotaNotice): (string|false|null)  $edit  Changes the row and gives the notice's new words for the history, or false for no change
     *
     * @throws RotaEntryChangedElsewhere
     */
    private function change(RotaSunday $sunday, string $token, User $user, Closure $edit): bool
    {
        return DB::transaction(function () use ($sunday, $token, $user, $edit): bool {
            RotaSunday::query()->whereKey($sunday->id)->lockForUpdate()->firstOrFail();
            $notice = array_find($this->notices->for($sunday), fn (SundayNotice $notice): bool => $notice->token === $token);

            if ($notice === null) {
                throw new RotaEntryChangedElsewhere;
            }

            $change = $notice->id === null ? new RotaNotice(['rota_sunday_id' => $sunday->id]) : RotaNotice::query()->findOrFail($notice->id);
            $before = $notice->isRemoved ? self::REMOVED : $notice->text;
            $after = $edit($notice, $change);

            if ($after === false) {
                return false;
            }

            // With no words of its own and not removed, it is the calendar's notice again.
            if ($change->text === null && (! $change->is_removed || $change->events === null)) {
                $change->delete();
            } else {
                $change->version += $change->exists ? 1 : 0;
                $change->save();
            }

            $this->record($sunday, $user, $before, $after === $before ? "{$after} (kept after the calendar changed)" : $after);

            return true;
        });
    }

    /** @return list<array<string, mixed>>|null Null once a notice has no events, when it is simply an admin's own */
    private function eventsOf(SundayNotice $notice): ?array
    {
        return $notice->events === [] ? null : array_map(fn (NoticeEvent $event): array => $event->toArray(), $notice->events);
    }

    private function record(RotaSunday $sunday, User $user, ?string $from, ?string $to): void
    {
        RotaChange::query()->create([
            'rota_sunday_id' => $sunday->id,
            'is_notice' => true,
            'user_id' => $user->id,
            'user_name' => $user->name,
            'changes' => [['field' => 'Notice', 'from' => $from, 'to' => $to]],
        ]);
    }
}
