@extends('layouts.main')

@section('content')
<x-page.shell
    :heading="$heading ?? $sermon->title"
    :description="$description ?? null"
    :metaDescription="$metaDescription ?? null"
    :headingpicture="$headingpicture ?? null"
    :headingpicture-mobile="$headingpictureMobile ?? null"
    :headingpicture-tablet="$headingpictureTablet ?? null"
    :area="$area ?? null"
    :slug="$slug ?? null"
    :links="$links ?? []"
    :canonical="$sermonView['public_url']"
    :title="$fullTitle"
    :meta-tags="false"
>

    @push('meta_tags')
        <x-meta-tags
            :title="$fullTitle"
            :description="$metaDescription ?: $sermon->title"
            type="article"
            :image="$sermonView['thumbnail_url']"
            :image-width="$sermonView['thumbnail_url'] ? 1280 : 800"
            :image-height="$sermonView['thumbnail_url'] ? 720 : 600"
            :image-alt="app(\App\Presenters\SermonViewPresenter::class)->talkImageAlt($sermon)"
            :audio="$sermonView['audio_url']"
            :video="$sermonView['video_url']"
            :canonical="$sermonView['public_url']"
            :section="$sermon->content_type->pluralLabel()"
        />

        @if (app(\App\Services\Sermon\SermonExposurePolicy::class)->isTypePublic($sermon->content_type))
            <x-schema.sermon :$sermon :$sermonView :$metaDescription />
            <x-schema.webpage
                :heading="$fullTitle"
                :description="$metaDescription ?: $sermon->title"
                :image="$sermonView['thumbnail_url']"
                :datePublished="$sermon->date"
                :dateModified="$sermon->updated_at"
            />
        @endif
    @endpush

    @php
        $hasAudio = filled($sermonView['audio_url']);
        $hasVideo = filled($sermonView['video_url']);
    @endphp

    <section class="space-y-8">
        <x-analytics-context :sermon="$sermon" :preacher-name="$speakerName ?? null" />

        <div class="overflow-hidden rounded-2xl border border-cbc-teal/15 bg-[linear-gradient(135deg,rgba(36,154,151,0.12)_0%,rgba(29,104,106,0.08)_50%,rgba(20,85,87,0.16)_100%)] p-8 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-6">
                <div class="space-y-5">
                    <div class="space-y-2">
                        <p class="text-sm font-semibold uppercase tracking-[0.3em] text-cbc-teal-dark/75">{{ $sermon->content_type->label() }}</p>
                        <p class="max-w-2xl text-lg text-gray-700">
                            A shorter talk from one of our Sunday services, kept simple and easy to play back.
                        </p>
                    </div>

                    <dl class="grid gap-4 text-sm text-gray-700 sm:grid-cols-2">
                        <div class="flex items-center gap-3">
                            <x-heroicon-s-calendar class="h-5 w-5 shrink-0 text-cbc-teal" aria-hidden="true" />
                            <div>
                                <dt class="sr-only">Date</dt>
                                <dd>{{ $sermon->date->format('j F Y') }}</dd>
                            </div>
                        </div>

                        @if (filled($speakerName))
                            <div class="flex items-center gap-3">
                                <x-heroicon-o-user class="h-5 w-5 shrink-0 text-cbc-teal" aria-hidden="true" />
                                <div>
                                    <dt class="sr-only">Speaker</dt>
                                    <dd>{{ $speakerName }}</dd>
                                </div>
                            </div>
                        @endif
                    </dl>

                    <div class="flex flex-wrap gap-2" aria-label="Media availability">
                        @if ($hasVideo)
                            <span class="inline-flex items-center gap-1 rounded-full bg-cbc-teal/10 px-3 py-1 text-xs font-semibold text-cbc-teal-dark">
                                <x-heroicon-o-video-camera class="h-4 w-4" aria-hidden="true" />
                                Video available
                            </span>
                        @endif
                        @if ($hasAudio)
                            <span class="inline-flex items-center gap-1 rounded-full bg-cbc-teal/10 px-3 py-1 text-xs font-semibold text-cbc-teal-dark">
                                <x-heroicon-o-speaker-wave class="h-4 w-4" aria-hidden="true" />
                                Audio available
                            </span>
                        @endif
                    </div>
                </div>

                <div class="w-full max-w-sm">
                    <div class="w-full rounded-xl bg-gradient-teal p-[1.5px]">
                        <x-button link="{{ route('sermons.index', ['type' => $sermon->content_type->value]) }}" variant="secondary" size="lg" class="w-full rounded-[11px]">
                            Back to {{ $sermon->content_type->pluralLabel() }}
                        </x-button>
                    </div>
                </div>
            </div>
        </div>

        <x-sermon-no-recording-note :sermon="$sermon" />

        @if ($hasAudio || $hasVideo)
            <x-sermon-partial-recording-note :sermon="$sermon" />
        @endif

        @if ($hasVideo)
            <x-card heading="Watch">
                <div class="not-prose">
                    <video
                        src="{{ $sermonView['video_url'] }}"
                        class="w-full rounded-xl bg-slate-950"
                        controls
                        data-analytics="sermon-media"
                        data-ga-sermon-slug="{{ $sermon->slug }}"
                        @if($sermonView['thumbnail_url']) poster="{{ $sermonView['thumbnail_url'] }}" @endif
                    >
                        Your browser does not support the <code>video</code> element.
                    </video>
                </div>
            </x-card>
        @endif

        @if ($hasAudio)
            <x-card heading="Listen">
                <div class="not-prose">
                    <audio
                        src="{{ $sermonView['audio_url'] }}"
                        class="w-full"
                        controls
                        data-analytics="sermon-media"
                        data-ga-sermon-slug="{{ $sermon->slug }}">
                        Your browser does not support the <code>audio</code> element.
                    </audio>
                </div>
            </x-card>
        @endif

        @if (! $hasAudio && ! $hasVideo)
            <x-card heading="Media coming soon">
                <p>This talk has been published, but its media files are not available yet. Please check back soon.</p>
            </x-card>
        @endif
    </section>
</x-page.shell>
@endsection
