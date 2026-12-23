@props([
    'sermon',
    'sermonView' => null,
])

@php
    if ($sermonView === null) {
        $sermonView = app(\App\Presenters\SermonViewPresenter::class)->presentForList($sermon);
    }
    $sermonUrl = $sermonView['canonical_url'];
    $portraitUrl = $sermonView['card_portrait_url'] ?? null;
    $preacherName = $sermonView['preacher_name'];
    $reference = $sermonView['display_reference'];
    $preacherUrl = $sermonView['preacher_url'];
    $formattedDuration = $sermonView['formatted_duration'];
    $seriesUrl = $sermonView['series_url'];
    $serviceLabel = $sermonView['service_label'];
    $dateString = $sermonView['date_string'];
    // The same ground and ink as the sermon's generated thumbnail.
    $seriesGround = \App\Services\Media\Thumbnail\ThumbnailSeriesPalette::background($sermon->series);
    $seriesInk = \App\Services\Media\Thumbnail\ThumbnailSeriesPalette::INK;
    // The largest size at which a title of this length still fits beside a portrait.
    $titleLength = mb_strlen((string) $sermon->title);
    $longestWord = max(array_map(mb_strlen(...), preg_split('/\s+/u', (string) $sermon->title) ?: ['']));
    $titleSize = match (true) {
        $titleLength > 70, $longestWord > 16 => 'text-xl',
        $titleLength > 45, $longestWord > 13 => 'text-2xl',
        $titleLength > 28, $longestWord > 11 => 'text-3xl',
        default => 'text-4xl',
    };
@endphp

<div data-sermon-card class="group relative flex h-full max-w-sm flex-col overflow-hidden border border-gray-300 bg-white has-[[data-sermon-card-title]:focus-visible]:ring-3 has-[[data-sermon-card-title]:focus-visible]:ring-cbc-teal has-[[data-sermon-card-title]:focus-visible]:ring-offset-2" style="--series-ground: {{ $seriesGround }}; --series-ink: {{ $seriesInk }}">

  @if ($sermon->title != null)
    <a
      href="{{ $sermonUrl }}"
      wire:navigate
      data-sermon-card-title
      class="flex min-h-50 items-center bg-(--series-ground) py-5 text-(--series-ink) no-underline focus:outline-none after:absolute after:inset-0 after:z-10"
    >
      @if ($portraitUrl)
        <img
          src="{{ $portraitUrl }}"
          alt=""
          role="presentation"
          width="{{ \App\Services\Media\Thumbnail\SeriesThumbnailComposer::CARD_WIDTH }}"
          height="{{ \App\Services\Media\Thumbnail\SeriesThumbnailComposer::CARD_HEIGHT }}"
          data-sermon-card-portrait
          class="absolute inset-x-0 top-0 h-50 w-full object-cover"
          loading="lazy"
          onerror="this.remove()"
        >
      @endif
      {{-- The portrait's head starts at 65% of the card. The ground-coloured outline keeps letters clear where they cross a shoulder or arm. --}}
      <h2 @class([
        'relative pl-5 font-display leading-[1.1] text-balance wrap-break-word decoration-2 underline-offset-4 group-hover:underline',
        '[paint-order:stroke_fill] [-webkit-text-stroke:4px_var(--series-ground)]',
        $titleSize,
        'w-[65%]' => $portraitUrl,
        'w-full pr-5' => ! $portraitUrl,
      ])>
        {{ $sermon->title }}
      </h2>
    </a>
  @endif

  <div class="flex flex-1 flex-col p-6">
    <ul class="space-y-2 prose">
      @if ($reference != null)
      <li class="flex items-center">
        <x-heroicon-o-book-open class="h-5 w-5 mr-2 text-gray-500" aria-hidden="true" />
        {{ $reference }}
      </li>
      @endif
      @if ($dateString)
      <li class="flex items-center">
        <x-heroicon-s-calendar class="h-5 w-5 mr-2 text-gray-500" aria-hidden="true" />
        <time datetime="{{ $sermon->date->toDateString() }}">
          {{ $dateString }}
        </time>
      </li>
      @endif
      @if ($serviceLabel)
      <li class="flex items-center">
        <x-heroicon-o-clock class="h-5 w-5 mr-2 text-gray-500" aria-hidden="true" />
        <span class="flex-1">
          {{ $serviceLabel }}
        </span>
        @if ($formattedDuration)
          <span class="flex items-center text-xs font-medium text-gray-500 bg-gray-50 px-2 py-0.5 rounded-full border border-gray-100 ml-2" title="Duration">
            <x-heroicon-o-play-circle class="h-3.5 w-3.5 mr-1" aria-hidden="true" />
            <span class="sr-only">Duration: </span>
            {{ $formattedDuration }}
          </span>
        @endif
      </li>
      @endif
      @if ($preacherName != null)
      <li class="flex items-center">
        <x-heroicon-o-user class="h-5 w-5 mr-2 text-gray-500" aria-hidden="true" />
        @if ($preacherUrl)
          <a href="{{ $preacherUrl }}" wire:navigate class="relative z-20 hover:text-cbc-teal-dark transition-colors">{{ $preacherName }}</a>
        @else
          <span>{{ $preacherName }}</span>
        @endif
      </li>
      @endif
      @if ($sermon->series != null)
      <li class="flex items-center">
        <x-heroicon-o-tag class="h-5 w-5 mr-2 text-gray-500" aria-hidden="true" />
        <a href="{{ $seriesUrl }}" wire:navigate class="relative z-20 hover:text-cbc-teal-dark transition-colors">{{ $sermon->series }}</a>
      </li>
      @endif
      @if ($sermon->hasNoRecording())
      <li class="flex items-center">
        <x-heroicon-o-speaker-x-mark class="h-5 w-5 mr-2 text-gray-500" aria-hidden="true" />
        No recording
      </li>
      @endif
    </ul>
  </div>

  <div class="flex items-center justify-between border-t border-gray-300 px-6 py-4 font-bold text-(--series-ground)" aria-hidden="true">
      View {{ $sermon->content_type?->label() ?? 'Sermon' }}
      <x-heroicon-s-arrow-right-circle class="h-6 w-6 shrink-0" />
  </div>

  <div class="relative z-20">
    <x-sermon-card-admin-overlay :$sermon />
  </div>
</div>
