<x-admin.list-shell
    title="Calendar events"
    description="Manage and categorise calendar events"
>
    <x-slot:actions>
        <x-form-button type="button" wire:click="syncCalendar" variant="secondary" icon="arrow-path"
            loading-label="Syncing...">
            Sync now
        </x-form-button>
    </x-slot:actions>

    <x-slot:filters>
        <details class="mb-4 rounded-lg border border-gray-200 bg-white" data-calendar-guide>
            <summary class="min-h-11 cursor-pointer px-4 py-3 text-sm font-semibold text-gray-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal">
                How to tell visitors that a service or meeting is off or has changed
            </summary>
            <div class="prose prose-sm max-w-none border-t border-gray-200 p-4">
                <h3>Sunday’s evening service</h3>
                <p>
                    Change that Sunday’s own event in the weekly “Sunday evening service” series in Google Calendar,
                    choosing “This event” when asked. The website then shows a notice from 8pm the Sunday before
                    until 8pm on the day.
                </p>
                <ul>
                    <li><strong>No service:</strong> delete that Sunday’s event, or rename it “No evening service”.</li>
                    <li><strong>Different time:</strong> change that event’s start and end times.</li>
                    <li>
                        <strong>Joint service at another church:</strong> put the other church’s name and address in that
                        event’s location, and change the time if it differs. You can rename it too. Or delete it, then add
                        a separate event called “Joint service” that starts at 5pm or later and has the location filled in.
                    </li>
                    <li>
                        <strong>Special service here at the usual time:</strong> rename the event. No notice is shown.
                        Leave the location empty, or as Crockenhill Baptist Church.
                    </li>
                </ul>
                <p>
                    Don’t add a “No evening service” or “Joint service” event and leave the weekly one as it was: the
                    calendar then says both, so the website shows no notice.
                </p>
                <p>
                    There is also no notice if anything that Sunday is private, all-day or titled “Busy”, if the service is
                    tentative, or if the calendar has not synced for a day. The website cannot tell what is happening then.
                    For a deleted event, that Sunday’s morning service and a later evening service must be in the calendar too.
                </p>
                <h3>The other weekly meetings</h3>
                <p>
                    The same works for the morning service, the prayer meeting, Bible study, Coffee Cup and Baby Talk. Change
                    that week’s own event in the weekly series. The notice shows from an hour after the last one ends until an
                    hour after this one normally ends.
                </p>
                <ul>
                    <li>
                        <strong>Off for a week, or for a holiday:</strong> delete those dates, or rename them “No Baby Talk”, for
                        example. The website says when it is back, as long as later dates are in the calendar.
                    </li>
                    <li><strong>Different day, time or place:</strong> change that week’s event. An empty location means the usual place.</li>
                    <li>
                        <strong>Bible study:</strong> keep “Group 1”, “Group 2” or “Group 3” in each title, so that the notice can
                        name the group.
                    </li>
                    <li>
                        <strong>A new day or time from now on:</strong> choose “This and following events”. No notice is shown,
                        as that becomes the normal time.
                    </li>
                </ul>
                <p>
                    There is no notice if that day has anything private, all-day or titled “Busy”, if the event is tentative, or
                    if its title is unclear, such as “Baby Talk cancelled?”. Nor is there one for a deleted date if another event
                    is on at that time, or mentions the meeting that week. Renaming it “No Baby Talk” is clearer.
                </p>
                <h3>When notices appear</h3>
                <p>The calendar syncs every four hours. Press “Sync now” to show a late change sooner.</p>
            </div>
        </details>

        <x-admin.filter-bar loading-target="search, meetingFilter, uncategorizedOnly, upcomingOnly, resetFilters">
            <x-input placeholder="Search events..." wire:model.live.debounce="search"
                icon="magnifying-glass" clearable class="w-64" shortcut="slash" />

            <x-select placeholder="All Meetings" wire:model.live="meetingFilter"
                :options="$meetings->map(fn($name, $slug) => ['id' => $slug, 'name' => $name])->values()->toArray()"
                class="w-48" />

            <x-toggle label="Uncategorised Only" wire:model.live="uncategorizedOnly" />
            <x-toggle label="Upcoming Only" wire:model.live="upcomingOnly" />
        </x-admin.filter-bar>
    </x-slot:filters>

    <x-slot:pagination>
        {{ $events->links(data: ['scrollTo' => '#admin-list-results']) }}
    </x-slot:pagination>

    <table class="min-w-full divide-y divide-gray-200">
        <thead class="bg-gray-50">
            <tr>
                @foreach($headers as $header)
                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                        {{ $header['label'] }}
                    </th>
                @endforeach
                <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
            </tr>
        </thead>
        <tbody class="bg-white divide-y divide-gray-200">
            @forelse($events as $event)
                <tr class="hover:bg-gray-50">
                    {{-- Title --}}
                    <td class="px-4 py-3">
                        <p class="font-medium">{{ $event->title }}</p>
                        @if($event->speaker)
                            <p class="text-sm text-gray-500">Speaker: {{ $event->speaker }}</p>
                        @endif
                    </td>
                    {{-- Date & Time --}}
                    <td class="px-4 py-3">
                        <p class="font-medium">{{ $event->start_datetime->format('j M Y') }}</p>
                        <p class="text-sm text-gray-500">
                            {{ $event->start_datetime->format('g:ia') }} - {{ $event->end_datetime->format('g:ia') }}
                        </p>
                    </td>
                    {{-- Meeting --}}
                    <td class="px-4 py-3">
                        @if($event->meeting_slug)
                            <div>
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">
                                    {{ $event->meeting->page?->heading ?? $event->meeting_slug }}
                                </span>
                                @if($event->is_categorized_automatically)
                                    <span class="text-xs text-gray-500">(auto)</span>
                                @endif
                            </div>
                        @else
                            <div class="flex gap-2 items-center">
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800">
                                    Uncategorised
                                </span>
                                <select wire:change="categorize({{ $event->id }}, $event.target.value)"
                                    aria-label="Categorise event: {{ $event->title }}"
                                    class="text-xs rounded-md border-gray-300 shadow-sm focus:border-cbc-teal focus:ring-cbc-teal focus-visible:ring-2 focus-visible:ring-cbc-teal focus-visible:ring-offset-2 w-40">
                                    <option value="">Categorise...</option>
                                    @foreach($meetings as $slug => $name)
                                        <option value="{{ $slug }}">{{ $name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                    </td>
                    {{-- Location --}}
                    <td class="px-4 py-3">
                        <span class="text-sm">{{ $event->location ?? '-' }}</span>
                    </td>
                    {{-- Status --}}
                    <td class="px-4 py-3">
                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium {{ $event->status->value === 'confirmed' ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-800' }}">
                            {{ $event->status->label() }}
                        </span>
                    </td>
                    {{-- Actions --}}
                    <td class="px-4 py-3 text-right">
                        <div class="flex gap-1 justify-end" role="group" aria-label="Actions for {{ $event->title }}">
                            <x-button link="{{ route('admin.calendar-events.edit', $event) }}" variant="ghost" size="xs" icon="pencil" inline aria-label="Edit event: {{ $event->title }}" />
                        </div>
                    </td>
                </tr>
            @empty
                <x-admin.empty-state
                    colspan="{{ count($headers) + 1 }}"
                    title="No events found"
                    :hasFilters="$hasFilters"
                >
                    @if(!$hasFilters)
                        <x-form-button type="button" wire:click="syncCalendar" variant="primary" icon="arrow-path"
                            loading-label="Syncing...">
                            Sync now
                        </x-form-button>
                    @endif
                </x-admin.empty-state>
            @endforelse
        </tbody>
    </table>
</x-admin.list-shell>
