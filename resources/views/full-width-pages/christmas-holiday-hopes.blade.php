@extends('layouts.main')

@section('title', $event['name'])

@section('meta_tags')
  <meta name="robots" content="noindex">
@endsection

@section('meta_description', 'Christmas crafts, afternoon tea and a short talk by Helen Lodge at Crockenhill Baptist Church on Saturday 5 December.')

@section('content')
<main id="main-content" tabindex="-1" class="-mb-6 bg-cbc-christmas-mist text-cbc-christmas-pine">
  <section class="bg-cbc-christmas-sage" aria-labelledby="event-title">
    <div class="mx-auto grid max-w-5xl items-center gap-10 px-6 py-12 sm:px-10 sm:py-20 lg:grid-cols-2">
      <div>
        <a href="{{ route('pages.christmas') }}#events" wire:navigate class="inline-flex min-h-11 items-center font-semibold underline underline-offset-4">
          All Christmas events
        </a>
        <p class="mt-6 text-sm font-bold tracking-wide uppercase">Annual Women’s Christmas Event</p>
        <h1 id="event-title" class="mt-3 font-display text-5xl leading-none sm:text-6xl">{{ $event['name'] }}</h1>
        <p class="mt-6 text-lg leading-relaxed">
          Join us for an afternoon of crafts, afternoon tea and a short talk by Helen Lodge:
          <strong>Finding hope that doesn’t fade</strong>.
        </p>
      </div>

      <div class="rounded-xl bg-white px-6 py-7 shadow-sm ring-1 ring-cbc-christmas-pine/10 sm:px-8">
        <h2 class="font-display text-2xl">When and where</h2>
        <p class="mt-3 text-lg font-bold">
          <time datetime="{{ $event['start']->toIso8601String() }}">{{ $event['start']->format('l j F Y') }}, {{ $event['time'] }}</time>
        </p>
        <p class="mt-3 leading-relaxed">
          {{ config('church.name') }}<br>
          {{ config('church.address.street') }}, {{ config('church.address.locality') }}<br>
          {{ config('church.address.postal_code') }}
        </p>
        <a href="{{ url('/church/find-us') }}" wire:navigate class="mt-5 inline-flex min-h-11 items-center rounded-full bg-cbc-christmas-pine px-5 py-2 font-semibold text-white underline-offset-4 hover:underline">
          Directions and parking
        </a>
      </div>
    </div>
  </section>
</main>
@endsection
