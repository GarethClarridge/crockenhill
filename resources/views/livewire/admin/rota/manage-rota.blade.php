@php
    use App\Enums\RotaRole;
    use App\Models\RotaServicePlan;
@endphp

<x-admin.page
    title="Sunday rota"
    description="Who is leading, preaching and reading each Sunday. Only admins can see this."
    :show-heading="false"
>
    {{-- On paper, only the table: the site's own furniture is hidden while this page is open. --}}
    <style>
        @media print {
            @page { size: A4 landscape; margin: 10mm; }
            body { background: #fff !important; }
            .site-header, .site-footer, .fixed, [data-print-hide],
            #main-content :not([data-rota-print], [data-rota-print] *, :has([data-rota-print])) { display: none !important; }
            #main-content, #main-content * { box-shadow: none !important; }
        }
    </style>

    <x-slot:actions>
        <div class="flex flex-wrap gap-2" data-print-hide>
            @if($missingDates)
                <x-form-button type="button" variant="primary" icon="plus" wire:click="addSundays" loading-label="Adding...">
                    Add the missing {{ $missingSundays ? 'Sundays' : 'services' }}, {{ $missingDates }}
                </x-form-button>
            @endif
            <x-form-button type="button" variant="outline" icon="printer" x-on:click="window.print()">Print</x-form-button>
        </div>
    </x-slot:actions>

    @include('livewire.admin.rota.partials.choose-dates')

    @if($calendarWarnings !== [])
        <x-alert type="warning" title="The rota and the church calendar disagree" data-print-hide>
            <ul class="mt-1 list-disc space-y-1 pl-5">
                @foreach($comingSundays as $sunday)
                    @foreach($sunday->servicePlans as $plan)
                        @isset($calendarWarnings[$plan->id])
                            <li wire:key="rota-warning-{{ $plan->id }}">
                                {{ $plan->service->label() }}, {{ $sunday->date->format('j F') }}: {{ $calendarWarnings[$plan->id] }}
                                @unless($sundays->contains($sunday))
                                    <x-form-button type="button" variant="ghost" size="sm" class="min-h-11 underline lg:min-h-0" wire:click="revealSunday({{ $sunday->id }})">
                                        Show this Sunday<span class="sr-only">, {{ $sunday->date->format('j F Y') }}</span>
                                    </x-form-button>
                                @endunless
                            </li>
                        @endisset
                    @endforeach
                @endforeach
            </ul>
        </x-alert>
    @endif

    @include('livewire.admin.rota.partials.waiting-series')

    <div data-rota-print>
        <h2 class="hidden font-display text-2xl print:block">Sunday rota, {{ $datesInWords }}</h2>
        <p class="hidden text-[8pt] print:block">
            @if($gaps) Only coming Sundays with a gap. @endif
            {{-- The page may have been open since yesterday, so the date is set again as it prints. --}}
            Printed <span wire:ignore x-data x-on:beforeprint.window="$el.textContent = new Date().toLocaleDateString('en-GB', { timeZone: 'Europe/London', day: 'numeric', month: 'long', year: 'numeric' })">{{ now('Europe/London')->format('j F Y') }}</span>
        </p>

        @if(! $hasDates)
            <x-empty-state title="No Sundays in these dates" :description="'There is no Sunday from '.$datesInWords.'.'" />
        @elseif(! $hasSundays)
            <x-empty-state :title="'Nothing on the rota, '.$datesInWords"
                :description="$missingDates ? 'Add the missing Sundays, then fill in each service.' : 'These Sundays have passed, and nothing was planned here for them.'" />
        @elseif($gaps)
            @include('livewire.admin.rota.partials.coverage')
        @endif

        @if($sundays->isNotEmpty())
            {{-- Said once, so the rows need not repeat the leader's name for each of these. --}}
            <p class="mb-3 text-sm text-gray-600 print:mb-1 print:text-[8pt]">
                Where nobody else is named, the leader also reads the Bible, and whoever leads communion also prays. In the evening they distribute it too.
            </p>
            {{-- Only one of the two layouts is on screen. A Sunday opened from a calendar warning takes the focus. --}}
            <div>
                <div class="hidden rounded-lg border border-gray-300 bg-white shadow lg:block print:block print:rounded-none" data-rota-table>
                    <table class="w-full table-fixed text-left text-sm wrap-break-word print:text-[8pt]">
                        <colgroup>
                            {{-- A morning has more slots to show than an evening. --}}
                            <col class="w-[12.5%]">
                            <col class="w-[8.5%]"><col class="w-[9%]"><col>
                            <col class="w-[8.5%]"><col class="w-[9%]"><col class="w-[22.5%]">
                        </colgroup>
                        {{-- The headings stay in view, as the list is longer than the screen. --}}
                        <thead class="sticky top-0 z-10 bg-gray-50 text-gray-700 shadow-sm print:static print:shadow-none">
                            <tr>
                                <th scope="col" rowspan="2" class="rounded-tl-lg px-3 py-1 align-bottom font-semibold print:px-1">Sunday</th>
                                @foreach(RotaServicePlan::SERVICES as $service)
                                    <th scope="colgroup" colspan="3" class="border-l border-gray-300 px-3 pt-1 font-semibold text-gray-900 last:rounded-tr-lg print:px-1">{{ $service->label() }}</th>
                                @endforeach
                            </tr>
                            <tr>
                                @foreach(RotaServicePlan::SERVICES as $service)
                                    @foreach(['Leader', 'Preacher', 'Details'] as $column)
                                        <th scope="col" @class(['px-3 pb-1 font-medium print:px-1', 'border-l border-gray-300' => $loop->first])>{{ $column }}</th>
                                    @endforeach
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($sundays as $sunday)
                                <tr
                                    wire:key="rota-row-{{ $sunday->id }}"
                                    @if($sunday->id === end($revealedSundays)) tabindex="-1" x-init="$nextTick(() => $el.offsetParent && ($el.scrollIntoView({ block: 'center' }), $el.focus({ preventScroll: true })))" @endif
                                    @class(['break-inside-avoid border-t border-gray-300 align-top', 'bg-cbc-teal/5' => $sunday->id === $comingId])
                                >
                                    <th scope="row" class="px-3 py-1.5 font-normal print:px-1 print:py-0.5">
                                        <span class="mr-2 whitespace-nowrap font-semibold text-gray-900">{{ $sunday->date->format($loop->first || $sunday->date->isSameYear($shownBefore) ? 'j M' : 'j M Y') }}</span>
                                        @php($shownBefore = $sunday->date)
                                        @include('livewire.admin.rota.partials.note-button')
                                        @if($sunday->notes)<p class="text-gray-700">{{ $sunday->notes }}</p>@endif
                                    </th>
                                    @foreach(RotaServicePlan::SERVICES as $service)
                                        @php($plan = $sunday->planFor($service))
                                        @if($plan === null)
                                            <td colspan="3" class="border-l border-gray-300 px-3 py-1.5 text-gray-600 print:px-1 print:py-0.5">Not on the rota yet</td>
                                            @continue
                                        @endif
                                        @unless($plan->not_held_here)
                                            @foreach(RotaRole::required() as $role)
                                                <td @class(['px-3 py-1.5 print:px-1 print:py-0.5', 'border-l border-gray-300' => $loop->first])>
                                                    @include('livewire.admin.rota.partials.role')
                                                </td>
                                            @endforeach
                                        @endunless
                                        <td
                                            @class(['px-3 py-1.5 print:px-1 print:py-0.5', 'border-l border-gray-300' => $plan->not_held_here])
                                            @if($plan->not_held_here) colspan="3" @endif
                                        >
                                            <div class="float-right ml-2">
                                                @include('livewire.admin.rota.partials.edit-service-button', ['nameShown' => false])
                                            </div>
                                            @if($plan->not_held_here)
                                                <p class="text-gray-700">{{ $plan->notHeldLabel() }}</p>
                                            @else
                                                {{-- The details run on, so a full service takes as few lines as it can. --}}
                                                <dl class="text-[0.8125rem]/4.5 print:text-[7.5pt]/[1.3] [&>div]:mr-2 [&>div]:inline">
                                                    @include('livewire.admin.rota.partials.service-details', ['without' => RotaRole::required()])
                                                </dl>
                                            @endif
                                            @include('livewire.admin.rota.partials.calendar-warning')
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{-- A blank slot is left out, unless it is one every service must have. --}}
                <ul class="divide-y divide-gray-300 rounded-lg border border-gray-300 bg-white text-sm shadow lg:hidden print:hidden" data-rota-cards>
                    @foreach($sundays as $sunday)
                        <li
                            wire:key="rota-card-{{ $sunday->id }}"
                            @if($sunday->id === end($revealedSundays)) tabindex="-1" x-init="$nextTick(() => $el.offsetParent && ($el.scrollIntoView({ block: 'center' }), $el.focus({ preventScroll: true })))" @endif
                            @class([
                                'grid gap-x-6 px-4 py-1 md:grid-cols-[9rem_1fr_1fr]',
                                'bg-cbc-teal/5' => $sunday->id === $comingId,
                            ])
                        >
                            <div class="flex flex-wrap items-center gap-x-3 md:block md:pt-3">
                                @include('livewire.admin.rota.partials.sunday-details')
                            </div>
                            @foreach(RotaServicePlan::SERVICES as $service)
                                @if($plan = $sunday->planFor($service))
                                    <section class="flex gap-3" aria-label="{{ $service->label() }}">
                                        <div class="w-26 shrink-0 py-2">
                                            @include('livewire.admin.rota.partials.edit-service-button')
                                        </div>
                                        <div class="min-w-0 flex-1 pb-2 pt-3">
                                            @if($plan->not_held_here)
                                                <p>{{ $plan->notHeldLabel() }}</p>
                                            @else
                                                <dl>
                                                    @include('livewire.admin.rota.partials.service-details', ['without' => [], 'showOmitted' => true])
                                                </dl>
                                            @endif
                                            @include('livewire.admin.rota.partials.calendar-warning')
                                            @if($plan->latestChange)
                                                <p class="mt-1 text-xs text-gray-600">Changed by {{ $plan->latestChange->byline() }}</p>
                                            @endif
                                        </div>
                                    </section>
                                @else
                                    <p class="py-2 text-gray-600">{{ $service->label() }}: not on the rota yet</p>
                                @endif
                            @endforeach
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </div>

    @if($editingService || $editingSunday)
        @include('livewire.admin.rota.partials.editor')
    @endif
    @if($planningPlan)
        <livewire:admin.rota.plan-series :plan="$planningPlan" :material="$planningMaterial" :key="'plan-series-'.$planningPlan->id.'-'.$planningMaterial" />
    @endif
    @if($openSeries)
        @include('livewire.admin.rota.partials.series')
    @endif
</x-admin.page>
