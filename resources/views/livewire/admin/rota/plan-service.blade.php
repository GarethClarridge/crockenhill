@use('App\Enums\ServiceSectionType')

{{-- The rota may have been changed in another tab, so coming back to this one shows it as it is now. --}}
<x-admin.page
    :title="$title"
    description="The order of service, songs and sermon points, and the email made from them. Only admins can see this."
    :show-heading="false"
    x-data
    x-on:visibilitychange.document="document.hidden || $wire.$refresh()"
>
    <x-slot:actions>
        <x-button :link="$rotaLink" variant="outline" inline>Back to this Sunday</x-button>
    </x-slot:actions>

    @if($changedElsewhere)
        <x-alert type="error" title="Someone else has changed this plan since you opened it">
            <p>What you have changed here can’t be saved. Copy anything you want to keep before you show theirs.</p>
            <x-form-button type="button" variant="outline" size="sm" class="mt-2 min-h-11" wire:click="reopen">
                Drop my changes and show theirs
            </x-form-button>
        </x-alert>
    @endif

    @if($plan->not_held_here)
        <x-alert type="info" :title="$plan->notHeldLabel()">There is nothing to plan unless this changes on the rota.</x-alert>
    @else
        <div class="grid gap-6 lg:grid-cols-5">
            <div class="space-y-6 lg:col-span-3">
                <x-card heading="Order of service">
                    @unless($order->isSaved())
                        <p class="mb-4 text-sm text-gray-600">Nothing is saved yet. This is a usual order to start from, with the parts the rota has.</p>
                    @endunless

                    @if($missing !== [])
                        <x-alert type="warning" title="On the rota, but not in this order" class="mb-4">
                            <ul class="mt-1 space-y-1">
                                @foreach($missing as $role => $label)
                                    <li wire:key="missing-{{ $role }}" class="flex flex-wrap items-center gap-x-3">
                                        {{ $label }}
                                        <x-form-button type="button" variant="outline" size="sm" class="min-h-11 lg:min-h-0" wire:click="addItem('{{ $role }}')">
                                            Add it<span class="sr-only">: {{ $label }}</span>
                                        </x-form-button>
                                    </li>
                                @endforeach
                            </ul>
                        </x-alert>
                    @endif

                    @error('form.items')
                        <x-alert type="error" class="mb-4">{{ $message }}</x-alert>
                    @enderror

                    <p class="sr-only" role="status">{{ $announcement }}</p>

                    {{-- A moved item keeps the focus, so the same button can be pressed again from the keyboard. --}}
                    <ol
                        class="divide-y divide-gray-200 border-y border-gray-200"
                        x-on:service-item-placed.window="setTimeout(() => {
                            const item = $el.querySelector(`[data-item='${$event.detail.key}']`);
                            if (! item) return $refs.kind?.focus();
                            const box = ['up', 'down'].includes($event.detail.moved) ? null : item.querySelector('input');
                            (box ?? item.querySelector(`[data-move='${$event.detail.moved}']`) ?? item.querySelector('button')).focus();
                        }, 50)"
                        data-service-order
                    >
                        @foreach($items as $key => $item)
                            <li wire:key="item-{{ $key }}" data-item="{{ $key }}" class="py-3">
                                @include('livewire.admin.rota.partials.planned-item')
                            </li>
                        @endforeach
                    </ol>

                    <div class="mt-4 flex flex-wrap items-end gap-3">
                        <x-select label="Add" wire:model="newKind" x-ref="kind"
                            :options="collect($kinds)->map(fn (string $name, string $id): array => ['id' => $id, 'name' => $name])->values()->all()" />
                        <x-select label="Where" wire:model="newPlace" placeholder="At the end"
                            :options="collect($items)->map(fn ($item, string $key): array => ['id' => $key, 'name' => 'Before '.(array_search($key, array_keys($items), true) + 1).'. '.$item->label()])->values()->all()" />
                        <x-form-button type="button" variant="outline" icon="plus" class="min-h-11" wire:click="addItem">Add</x-form-button>
                    </div>
                </x-card>

                <x-card heading="Sermon points">
                    <x-textarea label="Points" wire:model.live.debounce.500ms="form.points" rows="8" autogrow
                        hint="One point on each line. Start a sub-point with a dash."
                        placeholder="God is patient&#10;- with his people&#10;- with us" />
                </x-card>

                <div class="flex flex-wrap items-center gap-4">
                    @unless($changedElsewhere)
                        <x-form-button type="button" variant="primary" icon="check" wire:click="save" loading-label="Saving...">Save the plan</x-form-button>
                    @endunless
                    @if($songsToChoose > 0)
                        <p class="text-sm text-gray-600">{{ $songsToChoose }} {{ Str::plural('song', $songsToChoose) }} still to choose. You can save and come back.</p>
                    @endif
                </div>
            </div>

            <div class="space-y-6 lg:col-span-2">
                <x-card heading="From the rota">
                    <dl class="space-y-1 text-sm">
                        @include('livewire.admin.rota.partials.service-details', ['without' => [], 'showOmitted' => true])
                    </dl>
                    <x-button :link="$rotaLink" :navigate="false" target="_blank" variant="outline" size="sm" inline class="mt-4 min-h-11">
                        Change these on the rota<span class="sr-only"> (opens in a new tab)</span>
                    </x-button>
                </x-card>

                <x-card heading="Email">
                    @if($email === null)
                        <p class="text-sm text-gray-600">Save the plan to see its order-of-service email.</p>
                    @else
                        @if($hasUnsavedChanges)
                            <x-alert type="warning" class="mb-4">This is the email for the plan as last saved. Save the plan to put your changes in it.</x-alert>
                        @endif
                        <div class="space-y-3" data-service-email>
                            <p class="text-sm"><span class="text-gray-600">Subject:</span> <span id="service-email-subject">{{ $email->subject }}</span></p>
                            <pre id="service-email-body" tabindex="0" aria-label="Email" class="whitespace-pre-wrap rounded-md border border-gray-200 bg-gray-50 p-3 font-sans text-sm wrap-break-word">{{ $email->body }}</pre>
                            @unless($hasUnsavedChanges)
                                <div class="flex flex-wrap gap-2">
                                    <x-clipboard-button size="md" icon="clipboard" label="Copy email" class="min-h-11" js-content="document.getElementById('service-email-body').textContent" />
                                    <x-clipboard-button size="md" icon="clipboard" label="Copy subject" class="min-h-11" js-content="document.getElementById('service-email-subject').textContent" />
                                </div>
                            @endunless
                            <p class="text-sm text-gray-600">The site doesn’t send this yet. Copy it into an email of your own.</p>
                        </div>
                    @endif
                </x-card>

                @if($history->isNotEmpty())
                    <x-card heading="History">
                        <details class="text-sm">
                            <summary class="min-h-11 cursor-pointer py-2">Last changed by {{ $history->first()->byline() }}</summary>
                            <ol class="space-y-3">
                                @foreach($history as $change)
                                    <li wire:key="plan-change-{{ $change->id }}">
                                        <p class="font-medium">{{ $change->byline() }}</p>
                                        <ul>
                                            @foreach($change->changes as $line)
                                                <li>{{ $line['field'] }}: {{ $line['from'] ?? 'blank' }} → {{ $line['to'] ?? 'blank' }}</li>
                                            @endforeach
                                        </ul>
                                    </li>
                                @endforeach
                            </ol>
                        </details>
                    </x-card>
                @endif
            </div>
        </div>
    @endif
</x-admin.page>
