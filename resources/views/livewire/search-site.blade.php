@php
    $linkClasses = 'font-semibold text-cbc-teal-dark underline decoration-cbc-teal-light underline-offset-4 hover:text-cbc-teal rounded focus:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal focus-visible:ring-offset-2';
    $groups = array_filter([
        'Pages' => $results->pages,
        'Preachers' => $results->preachers,
        'Series' => $results->series,
    ]);
@endphp

<div class="px-6 pb-12">
    <x-input
        id="site-search"
        wire:model.live.debounce.400ms="q"
        label="Search the website"
        placeholder="Topic, preacher, passage or page"
        icon="magnifying-glass"
        clearable
        shortcut="slash"
    />

    {{-- Always on the page: a screen reader announces a change inside a live region, not a new one. --}}
    <p class="mt-4 text-sm text-gray-600" aria-live="polite" aria-atomic="true">
        @if ($failed)
            <span class="sr-only">The search did not work.</span>
        @elseif (! $results->searched)
            Type at least two letters to search sermons, pages, preachers and series.
        @elseif ($results->isEmpty())
            <span class="sr-only">Nothing matches “{{ $searchText }}”.</span>
        @else
            Showing {{ $results->shown() }} {{ Str::plural('result', $results->shown()) }} for “{{ $searchText }}”.
        @endif
    </p>

    <div wire:loading.delay.class="opacity-60" wire:target="q" class="transition-opacity">
        @if ($failed)
            <x-empty-state
                icon="exclamation-triangle"
                title="The search did not work"
                description="Please try again in a few minutes."
            />
        @elseif ($results->searched && $results->isEmpty())
            <x-empty-state
                icon="magnifying-glass"
                title="Nothing matches this search"
                description="Check the spelling or try fewer words. Every word has to match."
            />
        @endif

        @if ($results->sermons->isNotEmpty())
            <section aria-labelledby="sermons" wire:key="group-sermons">
                <x-h2>Sermons</x-h2>
                <ul class="space-y-5">
                    @foreach ($results->sermons as $sermon)
                        <li wire:key="sermon-{{ $sermon->id }}">
                            <a href="{{ $sermonPresenter->canonicalUrl($sermon) }}" wire:navigate class="{{ $linkClasses }}">{{ $sermon->title }}</a>
                            <p class="mt-1 text-sm text-gray-600">
                                {{ implode(' · ', array_filter([
                                    $sermonPresenter->displayPreacherName($sermon),
                                    $sermonPresenter->displayReference($sermon),
                                    $sermonPresenter->humanDate($sermon),
                                ])) }}
                            </p>
                        </li>
                    @endforeach
                </ul>
                @if ($results->sermonTotal > $results->sermons->count())
                    <div class="mt-6">
                        <x-button :link="route('sermons.index', ['q' => $searchText])" variant="outline">
                            See all {{ $results->sermonTotal }} sermon results
                        </x-button>
                    </div>
                @endif
            </section>
        @endif

        @foreach ($groups as $name => $items)
            <section aria-labelledby="{{ Str::slug($name) }}" wire:key="group-{{ Str::slug($name) }}">
                <x-h2>{{ $name }}</x-h2>
                <ul class="space-y-5">
                    @foreach ($items as $item)
                        <li wire:key="{{ Str::slug($name) }}-{{ $item['url'] }}">
                            <a href="{{ $item['url'] }}" wire:navigate class="{{ $linkClasses }}">{{ $item['name'] }}</a>
                            @if (filled($item['snippet'] ?? null) && $item['snippet'] !== $item['name'])
                                <p class="mt-1 text-sm text-gray-600">{{ $item['snippet'] }}</p>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    </div>
</div>
