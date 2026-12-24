{{--
    Livewire's page links, in the site's own look. This copy is what every `->links()` in a Livewire
    list renders. It has to live under resources/: Tailwind does not scan vendor/, and the production
    image builds the stylesheet before vendor/ exists.
--}}
@php
    $scrollTo ??= 'body';

    $scrollIntoView = $scrollTo !== false
        ? "(\$el.closest('{$scrollTo}') || document.querySelector('{$scrollTo}')).scrollIntoView()"
        : '';

    $pageName = $paginator->getPageName();
    $duskSuffix = $pageName === 'page' ? '' : '.'.$pageName;

    $link = 'relative inline-flex items-center border border-gray-300 bg-white text-sm font-medium leading-5';
    $active = 'text-gray-700 transition hover:bg-gray-50 focus:outline-none focus-visible:z-10 focus-visible:ring-2 focus-visible:ring-cbc-teal';
    $inactive = 'cursor-default text-gray-500';
    $cell = 'h-10 min-w-10 justify-center px-2.5';
@endphp

<div>
    @if ($paginator->hasPages())
        <nav role="navigation" aria-label="Pagination Navigation">
            <div class="flex justify-between sm:hidden">
                @if ($paginator->onFirstPage())
                    <span class="{{ $link }} {{ $inactive }} rounded-md px-4 py-2">{!! __('pagination.previous') !!}</span>
                @else
                    <button type="button" wire:click="previousPage('{{ $pageName }}')" x-on:click="{{ $scrollIntoView }}" wire:loading.attr="disabled" dusk="previousPage{{ $duskSuffix }}.before" class="{{ $link }} {{ $active }} rounded-md px-4 py-2">{!! __('pagination.previous') !!}</button>
                @endif

                @if ($paginator->hasMorePages())
                    <button type="button" wire:click="nextPage('{{ $pageName }}')" x-on:click="{{ $scrollIntoView }}" wire:loading.attr="disabled" dusk="nextPage{{ $duskSuffix }}.before" class="{{ $link }} {{ $active }} rounded-md px-4 py-2">{!! __('pagination.next') !!}</button>
                @else
                    <span class="{{ $link }} {{ $inactive }} rounded-md px-4 py-2">{!! __('pagination.next') !!}</span>
                @endif
            </div>

            <div class="hidden flex-wrap items-center justify-between gap-4 sm:flex">
                @if ($paginator->firstItem() !== null)
                    <p class="text-sm leading-5 text-gray-700">
                        {{ __('Showing') }}
                        <span class="font-medium">{{ $paginator->firstItem() }}</span>
                        {{ __('to') }}
                        <span class="font-medium">{{ $paginator->lastItem() }}</span>
                        {{ __('of') }}
                        <span class="font-medium">{{ $paginator->total() }}</span>
                        {{ __('results') }}
                    </p>
                @endif

                <div class="flex flex-wrap pl-px">
                    @if ($paginator->onFirstPage())
                        <span role="img" aria-label="{{ __('Previous page') }}" aria-disabled="true" class="{{ $link }} {{ $inactive }} {{ $cell }} -ml-px rounded-l-md">
                            <x-heroicon-s-chevron-left class="h-5 w-5" aria-hidden="true" />
                        </span>
                    @else
                        <button type="button" wire:click="previousPage('{{ $pageName }}')" x-on:click="{{ $scrollIntoView }}" wire:loading.attr="disabled" dusk="previousPage{{ $duskSuffix }}.after" aria-label="{{ __('Previous page') }}" class="{{ $link }} {{ $active }} {{ $cell }} -ml-px rounded-l-md">
                            <x-heroicon-s-chevron-left class="h-5 w-5" aria-hidden="true" />
                        </button>
                    @endif

                    @foreach ($elements as $element)
                        @if (is_string($element))
                            <span class="{{ $link }} {{ $inactive }} {{ $cell }} -ml-px">{{ $element }}</span>
                        @else
                            @foreach ($element as $page => $url)
                                @if ($page === $paginator->currentPage())
                                    <span wire:key="paginator-{{ $pageName }}-page{{ $page }}" aria-current="page" class="relative z-10 -ml-px inline-flex cursor-default items-center border border-cbc-teal bg-cbc-teal text-sm font-medium leading-5 text-white {{ $cell }}">{{ $page }}</span>
                                @else
                                    <button type="button" wire:key="paginator-{{ $pageName }}-page{{ $page }}" wire:click="gotoPage({{ $page }}, '{{ $pageName }}')" x-on:click="{{ $scrollIntoView }}" aria-label="{{ __('Go to page :page', ['page' => $page]) }}" class="{{ $link }} {{ $active }} {{ $cell }} -ml-px">{{ $page }}</button>
                                @endif
                            @endforeach
                        @endif
                    @endforeach

                    @if ($paginator->hasMorePages())
                        <button type="button" wire:click="nextPage('{{ $pageName }}')" x-on:click="{{ $scrollIntoView }}" wire:loading.attr="disabled" dusk="nextPage{{ $duskSuffix }}.after" aria-label="{{ __('Next page') }}" class="{{ $link }} {{ $active }} {{ $cell }} -ml-px rounded-r-md">
                            <x-heroicon-s-chevron-right class="h-5 w-5" aria-hidden="true" />
                        </button>
                    @else
                        <span role="img" aria-label="{{ __('Next page') }}" aria-disabled="true" class="{{ $link }} {{ $inactive }} {{ $cell }} -ml-px rounded-r-md">
                            <x-heroicon-s-chevron-right class="h-5 w-5" aria-hidden="true" />
                        </span>
                    @endif
                </div>
            </div>
        </nav>
    @endif
</div>
