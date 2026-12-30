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
            @if($canAddYear)
                <x-form-button type="button" variant="primary" icon="plus" wire:click="addYear" loading-label="Adding...">
                    Add the Sundays in {{ $year }}
                </x-form-button>
            @endif
            <x-form-button type="button" variant="outline" icon="printer" x-on:click="window.print()">Print</x-form-button>
        </div>
    </x-slot:actions>

    <div class="flex flex-wrap items-end gap-x-6 gap-y-4" data-print-hide>
        <div class="w-32">
            <x-select label="Year" wire:model.live="year" :options="$yearOptions" />
        </div>
        <div class="pb-2">
            <x-checkbox label="Only show gaps" wire:model.live="gaps"
                hint="Coming services marked “needs cover”, or with no leader or preacher" />
        </div>
    </div>

    @if($calendarWarnings !== [])
        <x-alert type="warning" title="The rota and the church calendar disagree" data-print-hide>
            <ul class="mt-1 list-disc space-y-1 pl-5">
                @foreach($sundays as $sunday)
                    @foreach($sunday->servicePlans as $plan)
                        @isset($calendarWarnings[$plan->id])
                            <li>{{ $plan->service->label() }}, {{ $sunday->date->format('j F') }}: {{ $calendarWarnings[$plan->id] }}</li>
                        @endisset
                    @endforeach
                @endforeach
            </ul>
        </x-alert>
    @endif

    <div data-rota-print>
        <h2 class="hidden font-display text-2xl print:block">Sunday rota {{ $year }}</h2>

        @if($sundays->isEmpty())
            <x-empty-state
                :title="$gaps ? 'No gaps in '.$year : 'No Sundays in '.$year.' yet'"
                :description="$gaps ? 'Every coming service has a leader and a preacher, and nobody needs cover.' : 'Add the year’s Sundays, then fill in each service.'"
            />
        @else
            {{-- The rota opens at the coming Sunday, though a wide screen stays at the top when that is the year's first. Only one of the two layouts is on screen. --}}
            <div
                @unless($gaps)
                    x-init="$nextTick(() => {
                        const coming = [...$el.querySelectorAll('[data-coming]')].find((row) => row.offsetParent !== null);
                        if (coming?.dataset.coming === 'scroll' || coming?.matches('li')) coming.scrollIntoView({ block: 'start', behavior: 'instant' });
                    })"
                @endunless
            >
                <div class="hidden overflow-x-auto rounded-lg border border-gray-300 bg-white shadow lg:block print:block print:overflow-visible print:rounded-none" data-rota-table>
                    <table class="w-full text-left text-sm print:text-[9pt]">
                        <thead class="bg-gray-50 text-gray-700">
                            <tr>
                                @foreach(['Sunday', 'Service', 'Leader', 'Children’s talk', 'Mission slot', 'Bible reader', 'Preacher and sermon', 'Communion'] as $column)
                                    <th scope="col" class="px-3 py-2 font-semibold print:px-1 print:py-0.5">{{ $column }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        @foreach($sundays as $sunday)
                            <tbody
                                wire:key="rota-row-{{ $sunday->id }}"
                                class="scroll-mt-4 break-inside-avoid border-t-2 border-gray-300"
                                @if($sunday->id === $comingId) data-coming="{{ $loop->first ? 'first' : 'scroll' }}" @endif
                            >
                                @foreach(RotaServicePlan::SERVICES as $service)
                                    @php($plan = $sunday->planFor($service))
                                    <tr @class(['align-top', 'border-t border-gray-200' => ! $loop->first, 'bg-cbc-teal/5' => $sunday->id === $comingId])>
                                        @if($loop->first)
                                            <th scope="rowgroup" rowspan="{{ count(RotaServicePlan::SERVICES) }}" class="w-40 px-3 py-2 font-normal print:w-24 print:px-1 print:py-0.5">
                                                @include('livewire.admin.rota.partials.sunday-details')
                                            </th>
                                        @endif
                                        @if($plan)
                                            <th scope="row" class="px-3 py-2 font-normal print:px-1 print:py-0.5">
                                                @include('livewire.admin.rota.partials.edit-service-button')
                                                @include('livewire.admin.rota.partials.calendar-warning')
                                                @if($plan->latestChange)
                                                    <p class="mt-1 text-xs text-gray-600" data-print-hide>{{ $plan->latestChange->byline() }}</p>
                                                @endif
                                            </th>
                                            @if($plan->not_held_here)
                                                <td colspan="6" class="px-3 py-2 text-gray-700 print:px-1 print:py-0.5">{{ $plan->notHeldLabel() }}</td>
                                            @else
                                                <td class="px-3 py-2 print:px-1 print:py-0.5">
                                                    @include('livewire.admin.rota.partials.role', ['role' => RotaRole::Leader])
                                                </td>
                                                @if($plan->isMorning())
                                                    @foreach([RotaRole::ChildrensTalk, RotaRole::Mission] as $role)
                                                        <td class="px-3 py-2 print:px-1 print:py-0.5">
                                                            @include('livewire.admin.rota.partials.role')
                                                        </td>
                                                    @endforeach
                                                @else
                                                    <td colspan="2" class="px-3 py-2 print:px-1 print:py-0.5">
                                                        @if($plan->prayer_topics)<span class="text-gray-600">Prayer topics:</span> {{ $plan->prayer_topics }}@endif
                                                    </td>
                                                @endif
                                                <td class="px-3 py-2 print:px-1 print:py-0.5">
                                                    @include('livewire.admin.rota.partials.role', ['role' => RotaRole::Reader])
                                                </td>
                                                <td class="px-3 py-2 print:px-1 print:py-0.5">
                                                    @include('livewire.admin.rota.partials.role', ['role' => RotaRole::Preacher])
                                                    @foreach(array_filter([$plan->sermon(), $plan->passage]) as $line)<p class="text-gray-700">{{ $line }}</p>@endforeach
                                                </td>
                                                <td class="px-3 py-2 print:px-1 print:py-0.5">
                                                    @if($plan->communion)@include('livewire.admin.rota.partials.communion')@endif
                                                </td>
                                            @endif
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        @endforeach
                    </table>
                </div>

                {{-- A blank slot is left out, unless it is one every service must have. --}}
                <ul class="divide-y divide-gray-300 rounded-lg border border-gray-300 bg-white text-sm shadow lg:hidden print:hidden" data-rota-cards>
                    @foreach($sundays as $sunday)
                        <li
                            wire:key="rota-card-{{ $sunday->id }}"
                            @class([
                                'grid scroll-mt-4 gap-x-6 px-4 py-1 md:grid-cols-[9rem_1fr_1fr]',
                                'bg-cbc-teal/5' => $sunday->id === $comingId,
                            ])
                            @if($sunday->id === $comingId) data-coming="{{ $loop->first ? 'first' : 'scroll' }}" @endif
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
                                                    @foreach($plan->isMorning() ? RotaRole::at($plan->service, communion: false) : [RotaRole::Leader, null, RotaRole::Reader, RotaRole::Preacher] as $role)
                                                        @if($role === null)
                                                            @include('livewire.admin.rota.partials.detail', ['label' => 'Prayer topics', 'value' => $plan->prayer_topics])
                                                        @elseif($plan->planned($role) || $plan->needsCover($role) || in_array($role, [RotaRole::Leader, RotaRole::Preacher], true))
                                                            <div>
                                                                <dt class="inline text-gray-600">{{ $role->label() }}</dt>
                                                                <dd class="inline">@include('livewire.admin.rota.partials.role')</dd>
                                                            </div>
                                                        @endif
                                                    @endforeach
                                                    @include('livewire.admin.rota.partials.detail', ['label' => 'Sermon', 'value' => $plan->sermon()])
                                                    @include('livewire.admin.rota.partials.detail', ['label' => 'Passage', 'value' => $plan->passage])
                                                    @if($plan->communion)
                                                        <div>
                                                            <dt class="inline text-gray-600">Communion</dt>
                                                            <dd class="inline [&>p]:inline [&>p]:pr-1">@include('livewire.admin.rota.partials.communion')</dd>
                                                        </div>
                                                    @endif
                                                </dl>
                                            @endif
                                            @include('livewire.admin.rota.partials.calendar-warning')
                                            @if($plan->latestChange)
                                                <p class="mt-1 text-xs text-gray-600">Changed by {{ $plan->latestChange->byline() }}</p>
                                            @endif
                                        </div>
                                    </section>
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
</x-admin.page>
