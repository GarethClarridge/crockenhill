@props(['sermon'])

{{-- R2: a confirmed talk whose recording is lost or unusable keeps its page, so its series shows the gap. --}}
@if ($sermon->hasNoRecording())
    <p {{ $attributes->merge(['class' => 'flex items-start gap-2 rounded-xl border border-gray-200 bg-white px-6 py-4 text-sm text-gray-600 shadow-sm']) }}>
        <x-heroicon-o-information-circle class="mt-0.5 h-4 w-4 flex-shrink-0 text-cbc-teal" aria-hidden="true" />
        <span>No recording is available for this {{ Str::lower($sermon->content_type->label()) }}.</span>
    </p>
@endif
