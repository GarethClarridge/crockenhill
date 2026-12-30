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
            {{-- The rota opens at the coming Sunday. Only one of the two layouts is on screen. --}}
            <div
                @unless($gaps)
                    x-init="$nextTick(() => {
                        const coming = [...$el.querySelectorAll('[data-coming]')].find((row) => row.offsetParent !== null);
                        if (coming?.dataset.coming === 'scroll') coming.scrollIntoView({ block: 'start', behavior: 'instant' });
                    })"
                @endunless
            >
                <div class="hidden overflow-x-auto rounded-lg border border-gray-300 bg-white shadow lg:block print:block print:overflow-visible print:rounded-none" data-rota-table>
                    <table class="w-full text-left text-sm print:text-[9pt]">
                        <thead class="bg-gray-50 text-gray-700">
                            <tr>
                                @foreach(['Sunday', 'Service', 'Leader', 'Preacher and passage', 'Bible reader', 'Children’s talk', 'Mission', 'Communion'] as $column)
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
                                                <td class="px-3 py-2 print:px-1 print:py-0.5">
                                                    @include('livewire.admin.rota.partials.role', ['role' => RotaRole::Preacher])
                                                    @if($plan->passage)<p class="text-gray-700">{{ $plan->passage }}</p>@endif
                                                </td>
                                                <td class="px-3 py-2 print:px-1 print:py-0.5">
                                                    @include('livewire.admin.rota.partials.role', ['role' => RotaRole::Reader])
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

                <ul class="space-y-4 lg:hidden print:hidden" data-rota-cards>
                    @foreach($sundays as $sunday)
                        <li
                            wire:key="rota-card-{{ $sunday->id }}"
                            class="scroll-mt-4 rounded-lg border border-gray-300 bg-white p-4 shadow"
                            @if($sunday->id === $comingId) data-coming="{{ $loop->first ? 'first' : 'scroll' }}" @endif
                        >
                            @include('livewire.admin.rota.partials.sunday-details')
                            @foreach(RotaServicePlan::SERVICES as $service)
                                @if($plan = $sunday->planFor($service))
                                    <section class="mt-3 border-t border-gray-200 pt-3" aria-label="{{ $service->label() }}">
                                        @include('livewire.admin.rota.partials.edit-service-button')
                                        @include('livewire.admin.rota.partials.calendar-warning')
                                        @if($plan->not_held_here)
                                            <p class="mt-1">{{ $plan->notHeldLabel() }}</p>
                                        @else
                                            <dl class="mt-1 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
                                                @foreach(RotaRole::at($plan->service, communion: false) as $role)
                                                    @if($plan->planned($role) || $plan->needsCover($role) || in_array($role, [RotaRole::Leader, RotaRole::Preacher], true))
                                                        <dt class="text-gray-600">{{ $role->label() }}</dt>
                                                        <dd>@include('livewire.admin.rota.partials.role')</dd>
                                                    @endif
                                                    @if($role === RotaRole::Preacher && $plan->passage)
                                                        <dt class="text-gray-600">Passage</dt>
                                                        <dd>{{ $plan->passage }}</dd>
                                                    @endif
                                                @endforeach
                                                @if($plan->prayer_topics)
                                                    <dt class="text-gray-600">Prayer topics</dt>
                                                    <dd>{{ $plan->prayer_topics }}</dd>
                                                @endif
                                                @if($plan->communion)
                                                    <dt class="text-gray-600">Communion</dt>
                                                    <dd>@include('livewire.admin.rota.partials.communion')</dd>
                                                @endif
                                            </dl>
                                        @endif
                                        @if($plan->latestChange)
                                            <p class="mt-1 text-xs text-gray-600">Changed by {{ $plan->latestChange->byline() }}</p>
                                        @endif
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
