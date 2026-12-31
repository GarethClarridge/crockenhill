{{-- On paper the notices have a page of their own, large enough to read out from. --}}
<section
    id="notices"
    class="scroll-mt-4 print:break-before-page"
    aria-labelledby="notices-heading"
    data-rota-notices
    x-data="{ editing: '' }"
    x-effect="
        const closed = editing !== '' && $wire.editing === '';
        editing = $wire.editing;
        closed && setTimeout(() => document.activeElement === document.body && $refs.heading.focus(), 100);
    "
>
    <x-card>
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 id="notices-heading" tabindex="-1" x-ref="heading" class="rounded font-display text-2xl text-gray-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal">
                    Notices<span class="hidden print:inline">, {{ $sunday->date->format('l j F Y') }}</span>
                </h2>
                <p class="text-sm text-gray-600">
                    {{ $sunday->date->format('j F') }} to {{ $lastDay->format('j F Y') }}, for both services.
                    <span data-print-hide>{{ $isComing ? 'They follow the church calendar, and your own changes are kept.' : 'As they were when this Sunday passed.' }}</span>
                </p>
            </div>
            @if($isComing && $editing === '')
                <x-form-button type="button" variant="outline" icon="plus" wire:click="addNotice" data-print-hide>Add a notice</x-form-button>
            @endif
        </div>

        @if($calendarWarning)
            <x-alert type="warning" class="mt-3" data-notices-warning>{{ $calendarWarning }}</x-alert>
        @endif

        @if($editing === 'new')
            @include('livewire.admin.rota.partials.notice-form', ['label' => 'New notice'])
        @elseif($hasLostNotice)
            <x-alert type="error" class="mt-3" title="This notice has changed since you opened it">
                <p>Your words are not saved. Copy them if you need them, then edit the notice again. You wrote:</p>
                <p class="mt-1 font-semibold">{{ $text }}</p>
                <x-form-button type="button" variant="outline" size="sm" class="mt-2 min-h-11 lg:min-h-0" wire:click="closeNotice">Close</x-form-button>
            </x-alert>
        @endif

        @if($shown->isEmpty())
            <p class="mt-3 text-gray-600">
                {{ match (true) {
                    ! $isComing => 'No notices were kept for this Sunday.',
                    $removed->isNotEmpty() => 'Every notice has been left out.',
                    default => 'No notices yet.',
                } }}
            </p>
        @else
            <ul class="mt-3 divide-y divide-gray-200 print:divide-y-0" data-notices-list>
                @foreach($shown as $notice)
                    <li wire:key="notice-{{ $notice->token }}" class="break-inside-avoid py-3 print:py-1.5">
                        @include('livewire.admin.rota.partials.notice-changed')
                        @if($editing === $notice->token)
                            @include('livewire.admin.rota.partials.notice-form', ['label' => 'Notice'])
                            {{-- The form is not printed, so the saved words are. --}}
                            <p class="hidden print:block print:text-[15pt] print:leading-snug">{{ $notice->text }}</p>
                        @else
                            <div class="flex flex-col gap-x-4 gap-y-1 sm:flex-row sm:items-start sm:justify-between">
                                <div class="min-w-0">
                                    <p class="wrap-break-word text-lg text-gray-900 print:text-[15pt] print:leading-snug">{{ $notice->text }}</p>
                                    @if($notice->hasUnnamedPlace())
                                        <p class="text-sm text-gray-600">The calendar gives a place, not shown here in case it is somebody’s home.</p>
                                    @endif
                                    @if($notice->isAdded)
                                        <p class="text-sm text-gray-600" data-print-hide>Added by hand</p>
                                    @elseif($notice->isReworded && ! $notice->isOutOfDate)
                                        <p class="text-sm text-gray-600" data-print-hide>Reworded by hand</p>
                                    @endif
                                </div>
                                @if($isComing && $editing === '')
                                    <div class="-ml-3 flex shrink-0 flex-wrap gap-1 sm:ml-0" data-print-hide>
                                        <x-form-button type="button" variant="ghost" size="sm" class="min-h-11 underline lg:min-h-0" wire:click="editNotice('{{ $notice->token }}')">
                                            Edit<span class="sr-only">: {{ $notice->text }}</span>
                                        </x-form-button>
                                        @if($notice->isReworded && $notice->calendarText)
                                            <x-form-button type="button" variant="ghost" size="sm" class="min-h-11 underline lg:min-h-0" wire:click="useCalendarWords('{{ $notice->token }}')">
                                                Use the calendar’s words<span class="sr-only">: {{ $notice->calendarText }}</span>
                                            </x-form-button>
                                        @endif
                                        <x-form-button type="button" variant="ghost" size="sm" class="min-h-11 underline lg:min-h-0" wire:click="removeNotice('{{ $notice->token }}')">
                                            Leave out<span class="sr-only">: {{ $notice->text }}</span>
                                        </x-form-button>
                                    </div>
                                @endif
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if($removed->isNotEmpty())
            <details class="mt-3 border-t border-gray-200 pt-3" data-print-hide data-notices-removed @if($removed->contains('isOutOfDate', true)) open @endif>
                <summary class="min-h-11 cursor-pointer py-2 text-sm font-semibold">Left out ({{ $removed->count() }})</summary>
                <ul class="space-y-3">
                    @foreach($removed as $notice)
                        <li wire:key="notice-removed-{{ $notice->token }}">
                            @include('livewire.admin.rota.partials.notice-changed')
                            <p class="wrap-break-word text-gray-700">{{ $notice->text }}</p>
                            @if($isComing && $editing === '')
                                <div class="-ml-3 flex flex-wrap gap-1">
                                    <x-form-button type="button" variant="ghost" size="sm" class="min-h-11 underline lg:min-h-0" wire:click="putBackNotice('{{ $notice->token }}')">
                                        Put back<span class="sr-only">: {{ $notice->text }}</span>
                                    </x-form-button>
                                    @if($notice->isOutOfDate)
                                        <x-form-button type="button" variant="ghost" size="sm" class="min-h-11 underline lg:min-h-0" wire:click="removeNotice('{{ $notice->token }}')">
                                            Still leave out<span class="sr-only">: {{ $notice->text }}</span>
                                        </x-form-button>
                                    @endif
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif

        @if($history->isNotEmpty())
            <details class="mt-3 border-t border-gray-200 pt-3" data-print-hide data-notices-history>
                <summary class="min-h-11 cursor-pointer py-2 text-sm font-semibold">History · last changed by {{ $history->first()->byline() }}</summary>
                @include('livewire.admin.rota.partials.history-list')
            </details>
        @endif
    </x-card>
</section>
