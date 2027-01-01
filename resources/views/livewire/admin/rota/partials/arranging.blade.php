{{-- Only what stops a coming service being ready: no leader or preacher, or a role marked “needs cover”. --}}
@php
    $toFill = collect($services)->pluck('plan')->filter()->filter(fn ($plan) => $plan->hasGap());
    $missing = collect($services)->whereNull('plan');
@endphp
{{-- Filling the last gap takes its button away, so the focus comes to the answer instead of being lost. --}}
<x-card
    x-data="{ editing: null }"
    x-effect="
        const closed = editing !== null && $wire.editingServiceId === null;
        editing = $wire.editingServiceId;
        closed && setTimeout(() => document.activeElement === document.body && $refs.arranging.focus(), 100);
    "
>
    <h2 id="arranging" tabindex="-1" x-ref="arranging" class="rounded font-display text-2xl text-gray-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal">What still needs arranging?</h2>
    <div class="mt-2" data-rota-arranging>
        @if(! $isComing)
            <p>Nothing now, as this Sunday has passed.</p>
        @elseif($coverage->isCovered())
            <p>Nothing. Every service at Crockenhill has a leader and a preacher, and nobody needs cover.</p>
        @elseif($toFill->isEmpty() && $missing->isEmpty())
            <p>Nothing. There is no service at Crockenhill this Sunday.</p>
        @else
            <ul class="space-y-2">
                @foreach($toFill as $plan)
                    <li wire:key="arranging-{{ $plan->id }}" class="flex flex-wrap items-center gap-x-4 gap-y-1">
                        <p>
                            <span class="font-semibold">{{ $plan->service->label() }}:</span>
                            {{ collect($plan->rolesToFill())->map(fn ($role) => $role->label().($plan->needsCover($role) ? ' (needs cover)' : ' (nobody yet)'))->implode(', ') }}
                        </p>
                        <x-form-button type="button" variant="outline" size="sm" class="min-h-11 lg:min-h-0" wire:click="editService({{ $plan->id }})" data-print-hide>
                            Edit the {{ $plan->service->value }}
                        </x-form-button>
                    </li>
                @endforeach
                @foreach($missing as $entry)
                    <li wire:key="arranging-{{ $entry['service']->value }}">
                        <span class="font-semibold">{{ $entry['service']->label() }}:</span> not on the rota yet, so nobody is down for it
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</x-card>
