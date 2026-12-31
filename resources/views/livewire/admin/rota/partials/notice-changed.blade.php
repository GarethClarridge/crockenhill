{{-- Printed too, and before the words themselves, so that nobody reads out an event that has moved or been called off. --}}
@if($notice->isOutOfDate)
    <x-alert type="warning" class="mb-2" title="Check before reading out: the calendar has changed since this notice was {{ $notice->isRemoved ? 'left out' : 'reworded' }}" data-notice-changed>
        <p>{{ $notice->calendarText === null ? 'The calendar no longer has this in these dates.' : "The calendar now says: {$notice->calendarText}" }}</p>
    </x-alert>
@endif
