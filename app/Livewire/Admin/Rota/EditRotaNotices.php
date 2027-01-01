<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Rota;

use App\Actions\SaveRotaNotice;
use App\Data\RotaDateRange;
use App\Data\SundayNotice;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithNotifications;
use App\Models\CalendarSync;
use App\Models\RotaChange;
use App\Models\RotaNoticeCalendar;
use App\Models\RotaSunday;
use App\Models\User;
use App\Services\Rota\SundayNotices;
use Closure;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** The notices on a Sunday's own page (#1586). They can be changed until the Sunday has passed. */
class EditRotaNotices extends Component
{
    use WithAdminAuthorization, WithNotifications;

    private const string NEW = 'new';

    #[Locked]
    public int $sundayId;

    /** The token of the notice whose form is open, `new` for one being added, or blank. */
    #[Locked]
    public string $editing = '';

    public string $text = '';

    public function mount(int $sundayId): void
    {
        $this->sundayId = $sundayId;
    }

    public function addNotice(): void
    {
        $this->closeNotice();
        $this->editing = self::NEW;
    }

    public function editNotice(string $token): void
    {
        $this->closeNotice();
        $notice = array_find(app(SundayNotices::class)->for($this->sunday()), fn (SundayNotice $notice): bool => $notice->token === $token);

        if ($notice === null) {
            $this->sayItHasChanged();

            return;
        }

        $this->editing = $token;
        $this->text = $notice->text;
    }

    public function closeNotice(): void
    {
        $this->reset('editing', 'text');
        $this->resetErrorBag();
    }

    public function saveNotice(SaveRotaNotice $save): void
    {
        $this->authorizeAdmin();

        if ($this->editing === '') {
            return;
        }

        $this->text = trim((string) preg_replace('/\s+/u', ' ', $this->text));
        $this->validate(['text' => ['required', 'string', 'max:1000']], ['text.required' => 'Write the notice first.'], ['text' => 'notice']);

        $isSaved = $this->change(fn (RotaSunday $sunday, User $user) => $this->editing === self::NEW
            ? $save->add($sunday, $this->text, $user)
            : $save->reword($sunday, $this->editing, $this->text, $user));

        if ($isSaved) {
            $this->closeNotice();
            $this->success('Notice saved');
        }
    }

    public function removeNotice(string $token, SaveRotaNotice $save): void
    {
        $this->authorizeAdmin();

        if ($this->change(fn (RotaSunday $sunday, User $user) => $save->remove($sunday, $token, $user))) {
            $this->success('Notice left out. It can be put back.');
        }
    }

    public function putBackNotice(string $token, SaveRotaNotice $save): void
    {
        $this->authorizeAdmin();

        if ($this->change(fn (RotaSunday $sunday, User $user) => $save->putBack($sunday, $token, $user))) {
            $this->success('Notice put back');
        }
    }

    public function useCalendarWords(string $token, SaveRotaNotice $save): void
    {
        $this->authorizeAdmin();

        if ($this->change(fn (RotaSunday $sunday, User $user) => $save->useCalendarWords($sunday, $token, $user))) {
            $this->success('Now in the calendar’s words');
        }
    }

    public function render(SundayNotices $notices): View
    {
        $sunday = $this->sunday();
        $all = collect($notices->for($sunday));
        [$removed, $shown] = $all->partition(fn (SundayNotice $notice): bool => $notice->isRemoved);

        return view('livewire.admin.rota.edit-rota-notices', [
            'sunday' => $sunday,
            'lastDay' => SundayNotices::lastDay($sunday),
            'isComing' => $this->isComing($sunday),
            'shown' => $shown,
            'removed' => $removed,
            'hasLostNotice' => ! in_array($this->editing, ['', self::NEW], true) && ! $all->contains('token', $this->editing),
            'history' => RotaChange::query()->where(['rota_sunday_id' => $sunday->id, 'is_notice' => true])->latest('id')->limit(50)->get(),
            'calendarWarning' => $this->isComing($sunday) ? $this->calendarWarning($sunday) : null,
        ]);
    }

    /**
     * @param  Closure(RotaSunday, User): mixed  $change
     * @return bool Whether it was allowed, even if nothing differed
     */
    private function change(Closure $change): bool
    {
        $sunday = $this->sunday();
        $user = auth()->user();

        if (! $user instanceof User || ! $this->isComing($sunday)) {
            $this->error('This Sunday has passed, so its notices can’t be changed.');

            return false;
        }

        try {
            $change($sunday, $user);
        } catch (RotaEntryChangedElsewhere) {
            $this->sayItHasChanged();

            return false;
        }

        return true;
    }

    private function sayItHasChanged(): void
    {
        $this->error('That notice has just changed, so nothing was saved. The page now shows the latest.');
    }

    private function sunday(): RotaSunday
    {
        return RotaSunday::query()->findOrFail($this->sundayId);
    }

    private function isComing(RotaSunday $sunday): bool
    {
        return $sunday->date->toDateString() >= RotaDateRange::today()->toDateString();
    }

    /** Why the notices may be missing something, or null when a recent sync copied the whole calendar. */
    private function calendarWarning(RotaSunday $sunday): ?string
    {
        $copy = RotaNoticeCalendar::query()->where('rota_sunday_id', $sunday->id)->first();

        if ($copy === null) {
            return 'These notices are not filled in from the church calendar yet. It is copied a year ahead, every few hours.';
        }

        if ($copy->read_at === null) {
            return 'The church calendar has not been copied in full yet, so check these against it.';
        }

        // No record at all means the last sync could not tell which days it left something out on.
        $sync = CalendarSync::query()->first();
        if ($sync === null || $sync->failedBetween($sunday->date->toDateString(), SundayNotices::lastDay($sunday)->toDateString())) {
            return 'This month’s events could not all be copied from the church calendar, so check these against it.';
        }

        return $copy->read_at->gte(now()->subHours(CalendarSync::TRUSTED_HOURS))
            ? null
            : "The church calendar was last copied in full on {$copy->read_at->copy()->setTimezone('Europe/London')->format('j F \a\t g:ia')}. Check these against it, as something may have changed.";
    }
}
