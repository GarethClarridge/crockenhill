@extends('layouts.main')

@push('title', 'Crockenhill Baptist Church | Worshipping God, Strengthening believers, Proclaiming Jesus Christ')

@section('meta_description', 'We are an independent evangelical church in Crockenhill, Kent. Worshipping God, strengthening believers, proclaiming Jesus Christ to all.')

@section('canonical')
<link rel="canonical" href="{{ url('/') }}">
@endsection

@section('meta_tags')
<x-meta-tags
  title="Crockenhill Baptist Church"
  description="We are an independent evangelical church in Crockenhill, Kent. Worshipping God, strengthening believers, proclaiming Jesus Christ to all."
  :image="asset('/images/homepage/may2024wide.webp')"
  image-alt="Crockenhill Baptist Church members outside the church building" />
<x-schema.webpage
  heading="Crockenhill Baptist Church"
  description="We are an independent evangelical church in Crockenhill, Kent. Worshipping God, strengthening believers, proclaiming Jesus Christ to all."
  :image="asset('/images/homepage/may2024wide.webp')"
  :include-breadcrumb="false"
/>
<x-schema.website />
<x-schema.organization />
@endsection

@section('preload')
<link rel="preload" as="image" href="{{ asset('/images/homepage/may2024wide.webp') }}" media="(min-width: 768px)">
<link rel="preload" as="image" href="{{ asset('/images/homepage/may2024mobile-portrait-600.webp') }}" media="(max-width: 767px)">
@endsection

@section('content')

<main id="main-content" tabindex="-1" class="text-sm -mt-px text-center">

  {{-- Hero --}}
  <div class="home-hero">
    {{-- Background Image (LCP element) --}}
    <picture class="absolute inset-0 block">
      <source
        media="(max-width: 767px)"
        srcset="{{ asset('/images/homepage/may2024mobile-portrait-600.webp') }} 600w,
                {{ asset('/images/homepage/may2024mobile-portrait.webp') }} 675w"
        sizes="100vw">
      <source
        media="(min-width: 768px)"
        srcset="{{ asset('/images/homepage/may2024wide.webp') }}">
      <img
        src="{{ asset('/images/homepage/may2024wide.webp') }}"
        alt="Crockenhill Baptist Church members outside the church building"
        class="h-full w-full object-cover md:object-right"
        width="1200"
        height="450"
        fetchpriority="high">
    </picture>
    {{-- Gradient Overlay --}}
    <div class="absolute inset-0 bg-gradient-to-tr from-black/70 via-black/40 to-black/10 md:from-black/65 md:via-black/35"></div>
    {{-- Content --}}
    <div class="relative mx-auto grid grid-cols-1 justify-items-center md:grid-cols-2">
      <h1 class="home-hero-title home-typewriter">
        <span class="home-typewriter-line home-typewriter-line-1">Crockenhill</span><br>
        <span class="home-typewriter-line home-typewriter-line-2">Baptist</span><br>
        <span class="home-typewriter-line home-typewriter-line-3">Church.</span>
      </h1>
      <div class="home-hero-nav">
        <div class="home-hero-nav-link home-hero-nav-link-1">
          <x-hero-nav-link href="#worshipping-god" text="Worshipping God" />
        </div>
        <div class="home-hero-nav-link home-hero-nav-link-2">
          <x-hero-nav-link href="#strengthening-believers" text="Strengthening believers" />
        </div>
        <div class="home-hero-nav-link home-hero-nav-link-3">
          <x-hero-nav-link href="#proclaiming-jesus-christ-to-all" text="Proclaiming Jesus Christ to all" />
        </div>
      </div>
    </div>
  </div>

  {{-- One-off notice for 27 December 2026. It hides itself after that day, UK time; delete it and HomeNoEveningServiceNoticeTest then. --}}
  @if (now('Europe/London')->toDateString() === '2026-12-27')
    {{-- -mt-16 cancels the hero's bottom margin so the notice sits flush against it. --}}
    <section data-seasonal class="-mt-16 bg-cbc-teal-dark px-6 py-6 text-white" aria-labelledby="no-evening-service-heading">
      <h2 id="no-evening-service-heading" class="font-display text-2xl">No evening service tonight</h2>
      <p class="mt-2 text-base">There is no 6:00pm service today, Sunday 27 December.</p>
    </section>
  @endif

  @php $upcomingChristmasEvents = \App\Support\ChristmasEvents::upcoming(); @endphp
  @if ($upcomingChristmasEvents !== [])
    {{-- -mt-16 cancels the hero's bottom margin so the banner sits flush against it. --}}
    <section data-seasonal class="relative isolate -mt-16 overflow-hidden bg-cbc-christmas-sage text-base text-cbc-christmas-pine" aria-labelledby="christmas-banner-heading">
      <img
        src="{{ asset('/images/christmas/tree-2026-1000.webp') }}"
        width="1000" height="1793"
        alt=""
        loading="lazy"
        class="pointer-events-none absolute right-0 -bottom-1 -z-10 h-[55%] w-auto max-w-none translate-x-[30%] select-none md:h-[105%] md:translate-x-[8%] lg:translate-x-0"
      >

      <div class="mx-auto grid max-w-6xl items-center gap-10 px-6 pt-12 pb-44 sm:pt-16 md:grid-cols-[auto_minmax(0,26rem)] md:gap-14 md:pb-16 md:pr-56 lg:pr-72">
        <div class="flex flex-col items-center">
          <h2 id="christmas-banner-heading" class="font-sans text-sm font-bold tracking-[0.2em] uppercase">
            Christmas at Crockenhill
          </h2>
          <x-christmas.headline size="banner" class="mt-5" />
        </div>

        <div>
          <ul class="divide-y divide-cbc-christmas-pine/10 overflow-hidden rounded-xl bg-white/90 text-center shadow-sm sm:text-left ring-1 ring-cbc-christmas-pine/10" role="list">
            @foreach ($upcomingChristmasEvents as $event)
              <li class="flex flex-col px-5 py-3 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4">
                  @php
                    $detailUrl = match (true) {
                      $event['slug'] === 'christmas-holiday-hopes' => route('pages.christmas-holiday-hopes'),
                      $event['meeting'] !== null => route('meetings.show', $event['meeting']),
                      default => null,
                    };
                  @endphp
                  @if ($detailUrl !== null)
                    <a href="{{ $detailUrl }}" wire:navigate class="font-display text-xl leading-tight underline decoration-cbc-christmas-gold decoration-2 underline-offset-4 hover:decoration-cbc-christmas-pine focus-visible:rounded-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cbc-christmas-pine">{{ $event['name'] }}</a>
                  @else
                    <span class="font-display text-xl leading-tight">{{ $event['name'] }}</span>
                  @endif
                  <time datetime="{{ $event['start']->toIso8601String() }}" class="shrink-0 text-base text-gray-700">
                    {{ $event['start']->format('D j M') }}, {{ $event['time'] }}
                  </time>
              </li>
            @endforeach
          </ul>

          <div class="mt-8 text-center sm:mt-6 md:text-left">
            <a href="{{ route('pages.christmas') }}" wire:navigate class="flex min-h-12 w-full items-center justify-center gap-2 rounded-full sm:inline-flex sm:min-h-11 sm:w-auto bg-cbc-christmas-pine px-6 py-3 font-sans font-bold text-white shadow-sm transition-colors hover:bg-cbc-christmas-pine/90 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white focus-visible:ring-offset-2 focus-visible:ring-offset-cbc-christmas-pine">
              Christmas services
              <svg aria-hidden="true" class="size-4" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M3 10a.75.75 0 0 1 .75-.75h10.638L10.23 5.29a.75.75 0 1 1 1.04-1.08l5.5 5.25a.75.75 0 0 1 0 1.08l-5.5 5.25a.75.75 0 1 1-1.04-1.08l4.158-3.96H3.75A.75.75 0 0 1 3 10Z" clip-rule="evenodd"/></svg>
            </a>
          </div>
        </div>
      </div>
    </section>
  @endif

  <x-h2>
    Welcome
  </x-h2>

  <x-text>
    <p>
      Crockenhill Baptist Church is a friendly, Bible-teaching church in the village of Crockenhill,
      just outside Swanley and on the road between St Mary Cray and Eynsford.
    </p>
  </x-text>

  <x-h2>
    Worshipping God
  </x-h2>

  <x-text>
    <p>
      We meet to worship God together as a church every Sunday at 10:30am.
      Services involve reading the Bible, praying, singing
      and hearing God's word preached. We also meet on Sunday evenings at
      6:00pm for a service mostly focussed on prayer.
    </p>
    <p>
      You're more than welcome to join us - we'd love to see you! If you can't make it in person you can watch our morning services on
      <a class="inline" href="{{ config('church.social.youtube') }}">
        our YouTube channel
      </a> at 10:30am on Sundays.
    </p>
  </x-text>

  <x-public-cta
    class="mb-8 mt-8 sm:px-0"
    link="/community/sunday-mornings"
    label="What to expect on Sunday mornings"
    ariaLabel="What to expect on Sunday mornings" />


  <x-h2>
    Strengthening believers
  </x-h2>

  <x-text>
    <p>
      We want to continue to grow in our faith: becoming closer to God
      as the Holy Spirit makes us more like Jesus.
    </p>
  </x-text>

  <div class="px-6 grid grid-cols-1 sm:grid-cols-2 gap-6 justify-center max-w-2xl mx-auto mt-6">

    <x-page-card :page="$pages->firstWhere('slug', 'sunday-evenings')" />

    <x-page-card :page="$pages->firstWhere('slug', 'bible-study')" />

  </div>


  <x-h2>
    Proclaiming Jesus Christ to all
  </x-h2>

  <x-text>
    <p>
      We're eager to tell people about Jesus.
      After all, Christianity is good news!
    </p>
  </x-text>


  <x-public-cta
    class="mb-8 mt-6 sm:px-0"
    link="/christ"
    label="Explore the good news about Jesus"
    ariaLabel="Explore the good news about Jesus" />

  <x-text>
    <p class="mb-4 mt-2">
      If you've got questions, do get in touch using the details below.
      We'd love to hear from you.
    </p>
  </x-text>

</main>

@stop
