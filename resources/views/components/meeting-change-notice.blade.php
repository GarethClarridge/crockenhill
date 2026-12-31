@props([
    'meeting',
])

@inject('meetingChangeNotices', \App\Services\Calendar\MeetingChangeNotices::class)

@php $notice = $meetingChangeNotices->forMeeting($meeting); @endphp

@if ($notice !== null)
    <x-alert type="warning" data-seasonal data-meeting-change-notice="{{ $meeting }}" {{ $attributes->merge(['class' => 'not-prose text-left']) }}>
        <p class="text-base font-semibold">{{ $notice->message }}</p>
    </x-alert>
@endif
