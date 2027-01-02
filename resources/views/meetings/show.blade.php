@php
    $pageTitle = implode(' | ', [$heading, ...$times->titleParts()]);
    $onlyTime = $times->only();
@endphp

@extends('layouts.main')

@section('content')
<x-page.shell
    :heading="$heading"
    :description="$description ?? $heading"
    :metaDescription="$shareDescription"
    :headingpicture="$headingpicture ?? null"
    :headingpicture-mobile="$headingpictureMobile ?? null"
    :headingpicture-tablet="$headingpictureTablet ?? null"
    :area="$area ?? null"
    :slug="$slug ?? null"
    :links="$links ?? []"
    :title="$pageTitle"
    :meta-tags="false"
>
    @push('meta_tags')
        <x-meta-tags
            :title="$pageTitle"
            :description="$shareDescription"
            :image="$headingpicture ?? null"
            :image-alt="'Meeting: ' . $heading"
            label1="When"
            :data1="implode('; ', $times->lines())"
        />
        <x-schema.webpage
            :heading="$heading"
            :description="$shareDescription"
            :image="$headingpicture"
            :datePublished="$meeting->created_at"
            :dateModified="$meeting->updated_at"
        />

        @if($eventSchema !== null)
            <script type="application/ld+json">
                {!! json_encode($eventSchema, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
            </script>
        @endif
    @endpush

    <x-meeting-change-notice :meeting="$meeting->slug" class="mt-6" />

    @if (isset($content))
        <div class="mt-6 prose lg:prose-xl">
            {!! $content !!}
        </div>
    @endif

    {{-- The course runs from time to time, so visitors can ask to be told (#1401). The page's words live in the database; this does not. --}}
    @if ($meeting->slug === 'christianity-explored')
        <section aria-labelledby="interested-in-the-next-course" class="mt-8">
            <x-h2>Interested in the next course?</x-h2>
            <p class="my-3">
                Email us at {{ config('church.email_public') }}. We will send you an invitation once we know the dates.
            </p>
            <x-button
                link="mailto:{{ config('church.email_public') }}?subject={{ rawurlencode('Christianity Explored') }}"
                :navigate="false"
                inline
                icon="envelope"
            >
                Register interest
            </x-button>
        </section>
    @endif

    {{-- Meeting Details --}}
    <div class="bg-cbc-pattern bg-size-cover my-12 px-6 md:px-16 py-12 text-white text-3xl font-display">
        <dl>
            @if ($onlyTime !== null && $onlyTime->day !== '')
                <div class="my-3 flex items-center md:leading-loose">
                    <x-heroicon-s-calendar class="h-10 w-10 mr-2 shrink-0" aria-hidden="true" />
                    <dt class="sr-only">Day</dt>
                    <dd>{{ $onlyTime->day }}</dd>
                </div>
            @endif
            @if ($onlyTime?->start !== null)
                <div class="my-3 flex items-center md:leading-loose">
                    <x-heroicon-o-clock class="h-10 w-10 mr-2 shrink-0" aria-hidden="true" />
                    <dt class="sr-only">Time</dt>
                    <dd>
                        <time datetime="{{ $onlyTime->start }}">{{ \App\Data\MeetingTime::format($onlyTime->start) }}</time>
                        @if ($onlyTime->end !== null)
                            &ndash;
                            <time datetime="{{ $onlyTime->end }}">{{ \App\Data\MeetingTime::format($onlyTime->end) }}</time>
                        @endif
                    </dd>
                </div>
            @endif
            @if (count($times->times) > 1)
                <div class="my-3 flex items-start leading-relaxed md:leading-loose">
                    <x-heroicon-s-calendar class="h-10 w-10 mr-2 mt-1 shrink-0" aria-hidden="true" />
                    <dt class="sr-only">Days and times</dt>
                    <dd>
                        @foreach ($times->lines() as $line)
                            <span class="block">{{ $line }}</span>
                        @endforeach
                    </dd>
                </div>
            @endif
            @if ($meeting->location != '')
                <div class="my-3 flex items-center leading-relaxed md:leading-loose">
                    <x-heroicon-o-map-pin class="h-10 w-10 mr-2 shrink-0" aria-hidden="true" />
                    <dt class="sr-only">Location</dt>
                    <dd>
                        @if ($meeting->slug === 'sunday-mornings')
                            <a href="/church/find-us" wire:navigate class="rounded-sm underline underline-offset-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white">{{ $meeting->location }}</a>
                        @else
                            {{ $meeting->location }}
                        @endif
                    </dd>
                </div>
            @endif
            @if ($meeting->who != '')
                <div class="my-3 flex items-center leading-relaxed md:leading-loose">
                    <x-heroicon-o-user class="h-10 w-10 mr-2 shrink-0" aria-hidden="true" />
                    <dt class="sr-only">Who this is for</dt>
                    <dd>{{ $meeting->who }}</dd>
                </div>
            @endif
            @if ($meeting->leaders_phone != '')
                <div class="my-3 flex items-center leading-relaxed md:leading-loose">
                    <x-heroicon-o-phone class="h-10 w-10 mr-2 shrink-0" aria-hidden="true" />
                    <dt class="sr-only">Phone</dt>
                    <dd>{{ $meeting->leaders_phone }}</dd>
                </div>
            @endif
            @if ($meeting->leaders_email != '')
                <div class="my-3 flex items-center leading-relaxed md:leading-loose">
                    <x-heroicon-o-envelope class="h-10 w-10 mr-2 shrink-0" aria-hidden="true" />
                    <dt class="sr-only">Email</dt>
                    <dd>{{ $meeting->leaders_email }}</dd>
                </div>
            @endif
        </dl>
    </div>

    @if ($photos->isNotEmpty())
        <div class="flex flex-wrap">
            @foreach ($photos as $index => $photo)
                @php
                    $altText = !empty($photo['name']) && !preg_match('/\.(jpe?g|png|webp|gif)$/i', $photo['name'])
                        ? $photo['name']
                        : $heading . ' photo ' . ($index + 1);
                @endphp
                <div class="md:w-1/2 pr-4 pl-4">
                    <img src="{{ $photo['url'] }}" width="100%" alt="{{ $altText }}" loading="lazy">
                </div>
            @endforeach
        </div>
    @endif

    {{-- Calendar Events --}}
    @if(isset($upcomingEvents) && $upcomingEvents->isNotEmpty())
        <hr class="my-8">
        <x-h2>Upcoming meetings</x-h2>

        <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-3 mb-6">
            @foreach($upcomingEvents->take(6) as $event)
                <x-calendar-event-card
                    id="event-{{ $event->id }}"
                    :event="$event"
                    :meeting="$meeting"
                    :show-meeting-badge="false"
                    description-limit="80"
                    date-format="j M Y"
                    heading-level="h3"
                />
            @endforeach
        </div>

        @if($upcomingEvents->count() > 6)
            <div class="text-center mb-6">
                <a href="{{ route('meetings.events', $meeting) }}" wire:navigate class="inline-flex items-center px-4 py-2 border border-gray-300 shadow-sm text-sm font-medium rounded-md text-gray-700 bg-white hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-cbc-teal">
                    View all {{ $upcomingEvents->count() }} upcoming meetings
                    <x-heroicon-o-arrow-right class="ml-2 h-4 w-4" aria-hidden="true" />
                </a>
            </div>
        @endif
    @endif

    {{-- Recent Past Events --}}
    @if(isset($pastEvents) && $pastEvents->isNotEmpty())
        <div class="mb-8">
            <h2 class="text-lg font-semibold text-gray-900 mb-4">Recent meetings</h2>
            <div class="space-y-2">
                @foreach($pastEvents->take(3) as $event)
                    <x-calendar-event-compact :event="$event" />
                @endforeach
            </div>

            @if($pastEvents->count() > 3)
                <div class="mt-3">
                    <a href="{{ route('meetings.events', $meeting) }}" wire:navigate class="text-sm text-blue-600 hover:text-blue-500">
                        View all past meetings &rarr;
                    </a>
                </div>
            @endif
        </div>
    @endif

    {{-- Safeguarding --}}
    @if ($meeting->type->value === 'ChildrenAndYoungPeople' || $meeting->slug === 'sunday-mornings')
        <hr>
        <small class="prose">
            All activities at the church are carried out in accordance with our
            <a href="/church/safeguarding-policy" wire:navigate>Safeguarding policy</a>
            and our
            <a href="/media/documents/BehaviourPolicy.pdf">Positive behaviour policy</a>.
        </small>
    @endif
</x-page.shell>
@endsection
