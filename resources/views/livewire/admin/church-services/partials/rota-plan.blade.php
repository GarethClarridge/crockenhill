{{-- What the Sunday rota planned, beside what is recorded (#1584). The rota never overrules the record. --}}
<section class="space-y-3" aria-labelledby="rota-plan-heading">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 id="rota-plan-heading" class="font-display text-2xl text-gray-900">Planned on the rota</h2>
        <x-button :link="route('admin.rota.index', ['dates' => $churchService->date->year])" variant="outline" size="sm" inline>Open the rota</x-button>
    </div>
    <x-card>
        <table class="w-full text-left text-sm">
            <thead class="text-gray-600">
                <tr>
                    <th scope="col" class="py-2 pr-3 font-medium"><span class="sr-only">Role</span></th>
                    <th scope="col" class="py-2 pr-3 font-medium">Planned</th>
                    <th scope="col" class="py-2 font-medium">Recorded</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                @foreach($plannedRows as $row)
                    <tr class="align-top">
                        <th scope="row" class="py-2 pr-3 font-medium text-gray-600">{{ $row['label'] }}</th>
                        <td class="py-2 pr-3">
                            {{ $row['planned'] ?? ($row['needs_cover'] ? '' : '—') }}
                            @if($row['needs_cover'])
                                <x-badge variant="amber" size="xs">Needs cover</x-badge>
                            @endif
                        </td>
                        <td class="py-2">
                            {{ $row['recorded'] ?? '—' }}
                            @if($row['differs'])
                                <x-badge variant="amber" size="xs">Different</x-badge>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </x-card>
</section>
