<x-admin.list-shell
    title="Held for sermon review"
    description="{{ $total }} held {{ Str::plural('run', $total) }}, oldest service first. Each is stopped until its question is answered: a choice on the run, anything else on its service page."
    :paginator="$runs"
    itemsName="held run"
>
    <x-slot:actions>
        <x-button link="{{ route('admin.services.index') }}" variant="outline" icon="arrow-left" inline>
            All services
        </x-button>
    </x-slot:actions>

    <x-slot:filters>
        <x-admin.filter-bar loading-target="reasonFilter, resetFilters">
            <x-select placeholder="Every reason" wire:model.live="reasonFilter" :options="$reasonOptions" class="w-72" />
        </x-admin.filter-bar>
    </x-slot:filters>

    <x-slot:pagination>
        {{ $runs->links(data: ['scrollTo' => '#admin-list-results']) }}
    </x-slot:pagination>

    <table class="min-w-full divide-y divide-gray-200">
        <thead class="bg-gray-50">
            <tr>
                @foreach($headers as $header)
                    <x-admin.sortable-header
                        :column="$header['key']"
                        :label="$header['label']"
                        :sortable="$header['sortable']"
                        :sortBy="$sortBy"
                        :sortDirection="$sortDirection"
                    />
                @endforeach
                <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
            </tr>
        </thead>
        <tbody class="bg-white divide-y divide-gray-200">
            @forelse($runs as $run)
                @php
                    $serviceLabel = $run->extracted_service !== null ? ucfirst($run->extracted_service->value) : '';
                    $reasonMessage = $run->reason_message ?? $run->error_message;
                @endphp
                <tr class="hover:bg-gray-50" wire:key="held-run-{{ $run->id }}">
                    <td class="px-4 py-3 align-top">
                        <p class="font-medium text-gray-900">
                            {{ $run->extracted_date?->format('j M Y') ?? 'Undated' }}{{ $serviceLabel !== '' ? ' — '.$serviceLabel : '' }}
                        </p>
                        <p class="text-xs text-gray-500">Run {{ $run->id }}</p>
                    </td>
                    <td class="px-4 py-3 align-top">
                        <x-badge variant="warning" size="xs">{{ \App\Livewire\Admin\ChurchServices\ListHeldSermonRuns::reasonLabel($run->reason_code) }}</x-badge>
                        @if(filled($reasonMessage))
                            <p class="mt-1 max-w-prose text-sm text-gray-600 break-words">{{ $reasonMessage }}</p>
                        @endif
                    </td>
                    <td class="px-4 py-3 align-top text-sm text-gray-500">
                        {{ $run->updated_at?->format('j M Y') }}
                    </td>
                    <td class="px-4 py-3 align-top text-right">
                        <div class="flex flex-wrap justify-end gap-1" role="group" aria-label="Actions for run {{ $run->id }}">
                            @if($run->offers_segment_choice)
                                <x-button :link="route('admin.recordings.sermon-segment', $run->processing_id)" variant="primary" size="xs" icon="arrow-right" iconPosition="trailing" inline>
                                    Choose the sermon segment
                                </x-button>
                                @if($run->church_service_id !== null)
                                    <x-button :link="route('admin.services.show', $run->church_service_id)" variant="outline" size="xs" inline>
                                        Service
                                    </x-button>
                                @endif
                            @elseif($run->reason_code === \App\Models\MediaProcessingLog::REVIEW_REASON_SERMON_REPLACEMENT)
                                <x-button :link="route('admin.recordings.sermon-segment', $run->processing_id)" variant="primary" size="xs" icon="arrow-right" iconPosition="trailing" inline>
                                    Choose which recording to use
                                </x-button>
                            @else
                                @if($run->church_service_id !== null)
                                    <x-button :link="route('admin.services.show', $run->church_service_id)" variant="primary" size="xs" icon="arrow-right" iconPosition="trailing" inline>
                                        Answer on the service page
                                    </x-button>
                                @endif
                                <x-button :link="route('admin.recordings.sermon-segment', $run->processing_id)" variant="outline" size="xs" inline>
                                    Run details
                                </x-button>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <x-admin.empty-state
                    colspan="{{ count($headers) + 1 }}"
                    title="No runs are held for sermon review"
                    :hasFilters="$hasFilters"
                />
            @endforelse
        </tbody>
    </table>
</x-admin.list-shell>
