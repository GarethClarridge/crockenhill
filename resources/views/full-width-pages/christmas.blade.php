@extends('layouts.main')

@inject('normalMeetingTimes', \App\Services\Calendar\NormalMeetingTimes::class)
@php
    $morningStart = $normalMeetingTimes->sundayStart('sunday-mornings');
    $eveningStart = $normalMeetingTimes->sundayStart('sunday-evenings');
    $description = 'Join us this Christmas at Crockenhill Baptist Church: our women\'s Christmas event, Alternative Carols, Carols at the Chequers, Coffee Cup Carols, Carols by Candlelight and our Christmas Day service.';
    $shareImage = asset('/images/christmas/leaflet-2026.webp');

    $upcomingEvents = \App\Support\ChristmasEvents::upcoming();

    $names = ['Jesus', 'Immanuel', 'Son of the Most High', 'Prince of Peace', 'Mighty God'];
@endphp

@push('title', 'Christmas')

@section('meta_description', $description)

@section('canonical')
<link rel="canonical" href="{{ url('/christmas') }}">
@endsection

@section('preload')
<link rel="preload" as="image" href="{{ asset('/images/christmas/tree-2026-1000.webp') }}" imagesrcset="{{ asset('/images/christmas/tree-2026-1000.webp') }} 1000w, {{ asset('/images/christmas/tree-2026-1600.webp') }} 1600w" imagesizes="(min-width: 1024px) 40rem, 75vw">
@endsection

@section('meta_tags')
<x-meta-tags
    title="Christmas"
    :description="$description"
    :image="$shareImage"
    :image-width="1200"
    :image-height="1690"
    image-alt="His name shall be great among the nations: a watercolour Christmas tree on a sage-green background"
/>
<x-schema.webpage
    heading="Christmas"
    :description="$description"
    :image="$shareImage"
/>

<x-breadcrumbs area="christ" heading="Christmas" jsonOnly />

@php
    $itemList = [
        '@' . 'context' => 'https://schema.org',
        '@type' => 'ItemList',
        'itemListElement' => array_map(fn (array $event, int $index): array => [
            '@type' => 'ListItem',
            'position' => $index + 1,
            'item' => [
                '@type' => 'Event',
                '@id' => url('/christmas') . '#event-' . $event['slug'],
                'name' => $event['name'],
                'startDate' => $event['start']->toIso8601String(),
                ...($event['end'] !== null ? ['endDate' => $event['end']->toIso8601String()] : []),
                'description' => $event['note'],
                'url' => $event['meeting'] !== null
                    ? route('meetings.show', $event['meeting'])
                    : url('/christmas') . '#event-' . $event['slug'],
                'eventStatus' => 'https://schema.org/EventScheduled',
                'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
                'location' => $event['location'] !== null
                    ? ['@type' => 'Place', 'name' => $event['location']]
                    : [
                        '@type' => 'Place',
                        'name' => config('church.name'),
                        'address' => [
                            '@type' => 'PostalAddress',
                            'streetAddress' => config('church.address.street'),
                            'addressLocality' => config('church.address.locality'),
                            'addressRegion' => config('church.address.region'),
                            'postalCode' => config('church.address.postal_code'),
                            'addressCountry' => config('church.address.country'),
                        ],
                        'geo' => [
                            '@type' => 'GeoCoordinates',
                            'latitude' => config('church.geo.latitude'),
                            'longitude' => config('church.geo.longitude'),
                        ],
                    ],
                'image' => $shareImage,
                'isAccessibleForFree' => true,
                'organizer' => [
                    '@type' => 'Organization',
                    'name' => config('church.name'),
                    'url' => url('/'),
                ],
            ],
        ], $upcomingEvents, array_keys($upcomingEvents)),
    ];
@endphp

@if ($upcomingEvents !== [])
<script type="application/ld+json">
{!! json_encode($itemList, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
</script>
@endif
@stop

@section('content')
<main id="main-content" tabindex="-1" class="-mb-6 text-cbc-christmas-pine">

  {{-- Hero: the leaflet's cover, with the tree bleeding off the right-hand edge. --}}
  <section class="relative isolate overflow-hidden bg-cbc-christmas-sage" aria-labelledby="christmas-heading">
    <img
      src="{{ asset('/images/christmas/tree-2026-1000.webp') }}"
      srcset="{{ asset('/images/christmas/tree-2026-1000.webp') }} 1000w, {{ asset('/images/christmas/tree-2026-1600.webp') }} 1600w"
      sizes="(min-width: 1024px) 40rem, 75vw"
      width="1000" height="1793"
      alt=""
      fetchpriority="high"
      class="pointer-events-none absolute right-0 -bottom-1 -z-10 h-[80%] w-auto max-w-none translate-x-[22%] select-none sm:h-[98%] sm:translate-x-0"
    >

    <div class="mx-auto flex min-h-[38rem] max-w-7xl flex-col px-6 pt-10 pb-12 sm:min-h-[44rem] sm:px-10 sm:pt-14 lg:min-h-[46rem] lg:px-16 lg:pt-20">
      <div class="flex flex-col items-center self-start">
        <h1 id="christmas-heading" class="font-sans text-sm font-bold tracking-[0.2em] uppercase sm:text-base">
          Christmas at Crockenhill
        </h1>

        <x-christmas.headline class="mt-6 lg:mt-10" />
      </div>

      <div class="mt-auto pt-10">
        <a href="#events" class="inline-flex min-h-11 items-center gap-2 rounded-full bg-cbc-christmas-pine px-6 py-3 font-sans font-bold text-white shadow-sm transition-colors hover:bg-cbc-christmas-pine/90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-cbc-christmas-pine">
          Join us this Christmas
          <svg aria-hidden="true" class="size-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M10 3a.75.75 0 0 1 .75.75v10.638l3.96-4.158a.75.75 0 1 1 1.08 1.04l-5.25 5.5a.75.75 0 0 1-1.08 0l-5.25-5.5a.75.75 0 1 1 1.08-1.04l3.96 4.158V3.75A.75.75 0 0 1 10 3Z" clip-rule="evenodd"/></svg>
        </a>
      </div>
    </div>
  </section>

  {{-- Events --}}
  <section id="events" class="scroll-mt-6 bg-cbc-christmas-mist py-16 sm:py-20" aria-labelledby="events-heading">
    <div class="mx-auto max-w-3xl px-6">
      <h2 id="events-heading" class="text-center font-display text-4xl uppercase tracking-wide sm:text-5xl">
        Join us this Christmas
      </h2>

      @if ($upcomingEvents === [])
        <p class="mt-8 text-center text-lg">
          Our Christmas services have finished for this year. You would be very welcome on any Sunday:
          we meet at {{ $morningStart }} and {{ $eveningStart }}.
        </p>
        <x-meeting-change-notice meeting="sunday-mornings" class="mt-6" />
        <x-meeting-change-notice meeting="sunday-evenings" class="mt-6" />
      @else
        <ol class="mt-10 space-y-4" role="list">
          @foreach ($upcomingEvents as $event)
            @php
                $detailUrl = match (true) {
                    $event['slug'] === 'christmas-holiday-hopes' => route('pages.christmas-holiday-hopes'),
                    $event['meeting'] !== null => route('meetings.show', $event['meeting']),
                    default => null,
                };
            @endphp
            <li id="event-{{ $event['slug'] }}" class="flex items-stretch overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-cbc-christmas-pine/10">
              <div class="flex w-20 shrink-0 flex-col items-center justify-center bg-cbc-christmas-pine py-4 text-white sm:w-24" aria-hidden="true">
                <span class="text-xs font-bold tracking-widest uppercase">{{ $event['start']->format('D') }}</span>
                <span class="font-display text-4xl leading-none sm:text-5xl">{{ $event['start']->format('j') }}</span>
                <span class="text-xs font-bold tracking-widest uppercase">{{ $event['start']->format('M') }}</span>
              </div>
              <div class="flex min-w-0 flex-col justify-center px-5 py-4 sm:px-7">
                <h3 class="font-display text-2xl leading-tight sm:text-3xl">
                  @if ($detailUrl !== null)
                    <a href="{{ $detailUrl }}" wire:navigate class="underline decoration-cbc-christmas-gold decoration-2 underline-offset-4 hover:decoration-cbc-christmas-pine focus-visible:rounded-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cbc-christmas-pine">{{ $event['name'] }}</a>
                  @else
                    {{ $event['name'] }}
                  @endif
                </h3>
                <p class="mt-1 text-base text-gray-700 sm:text-lg">
                  <time datetime="{{ $event['start']->toIso8601String() }}">
                    <span class="sr-only">{{ $event['start']->format('l jS F') }}, </span>{{ $event['time'] }}
                  </time>
                  <span aria-hidden="true" class="mx-1.5 text-cbc-christmas-gold">&middot;</span>
                  {{ $event['location'] ?? 'At the church' }}
                </p>
                <p class="mt-1 text-base text-gray-700">
                  @if ($event['noteLink'] !== null)
                    {{ \Illuminate\Support\Str::before($event['note'], $event['noteLink']['text']) }}<a href="{{ route('meetings.show', $event['noteLink']['meeting']) }}" wire:navigate class="text-cbc-christmas-pine underline decoration-cbc-christmas-gold decoration-2 underline-offset-2 hover:decoration-cbc-christmas-pine focus-visible:rounded-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cbc-christmas-pine">{{ $event['noteLink']['text'] }}</a>{{ \Illuminate\Support\Str::after($event['note'], $event['noteLink']['text']) }}
                  @else
                    {{ $event['note'] }}
                  @endif
                </p>
              </div>
            </li>
          @endforeach
        </ol>
      @endif
    </div>
  </section>

  {{-- The pastor's letter from the leaflet --}}
  <section class="bg-white py-16 sm:py-24" aria-labelledby="names-heading">
    <div class="mx-auto max-w-2xl px-6 text-center text-lg leading-relaxed text-gray-800 sm:text-xl">
      <h2 id="names-heading" class="font-display text-4xl uppercase tracking-wide text-cbc-christmas-pine sm:text-5xl">
        What's in a name?
      </h2>

      <div class="mt-8 space-y-6">
        <p>
          Do you know the meaning of your name? Did the person who named you know the meaning of your name
          when they named you? Some of us may know the meaning of our name, but I'm guessing that many of
          us do not. If we know what our name means, does it say something that is true about us?
        </p>
        <p>
          In the Bible the names given to people often said something about them. Sometimes God gave
          people new names to say something about the people he intended them to become.
        </p>
        <p>
          This Christmas we remember the one who came into our world and was born as a baby in
          Bethlehem's stable. The Bible has many names for him, all of which say something about him.
          This Christmas we are going to focus on some names the Bible specifically says that he would be
          called:
        </p>
      </div>

      <ul class="my-10 flex flex-wrap justify-center gap-x-5 gap-y-2 font-display text-3xl uppercase tracking-wide text-cbc-christmas-pine sm:text-4xl" role="list">
        @foreach ($names as $name)
          <li class="flex items-center gap-x-5">
            @unless ($loop->first)
              <span aria-hidden="true" class="text-xl text-cbc-christmas-gold">&#10022;</span>
            @endunless
            {{ $name }}
          </li>
        @endforeach
      </ul>

      <p>
        Why not come along to one or more of our Christmas services and learn about the greatest man who
        ever lived on earth, who continues to bring joy and hope to millions of people around the world?
      </p>

      <p class="mt-10 font-display text-2xl text-cbc-christmas-pine sm:text-3xl">You would be most welcome!</p>
      <p class="mt-1 text-base tracking-wide text-gray-700">Pastor Mark Drury</p>
    </div>
  </section>

</main>
@stop
