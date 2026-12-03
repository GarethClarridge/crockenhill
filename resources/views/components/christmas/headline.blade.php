@props([
    'size' => 'hero',
])

{{-- The 2026 leaflet's lettering: "His name shall be great among the nations", every line centred on one axis. --}}
@php
    $classes = match ($size) {
        'banner' => ['text' => 'text-[2.1rem] sm:text-5xl', 'great' => 'w-[10.5rem] sm:w-[15rem]'],
        default => ['text' => 'text-[2.6rem] sm:text-6xl lg:text-[5.5rem]', 'great' => 'w-[13rem] sm:w-[19rem] lg:w-[27rem]'],
    };
@endphp

<p {{ $attributes->class(['inline-flex flex-col items-center text-center font-display leading-[1.02] tracking-wide uppercase', $classes['text']]) }}>
  <span>His name</span>
  <span>shall be</span>
  <img
    src="{{ asset('/images/christmas/great-2026.webp') }}"
    width="800" height="527"
    alt="great"
    class="{{ $classes['great'] }} relative z-10 translate-x-[12%] -mt-[0.35em] -mb-[0.5em] h-auto max-w-none"
  >
  <span>among</span>
  <span>the</span>
  <span>nations</span>
</p>
