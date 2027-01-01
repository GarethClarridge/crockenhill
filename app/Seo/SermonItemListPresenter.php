<?php

declare(strict_types=1);

namespace App\Seo;

use App\Models\Sermon;
use App\Presenters\SermonViewPresenter;
use App\Services\Sermon\SermonExposurePolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * @phpstan-import-type ListSermonView from SermonViewPresenter
 */
class SermonItemListPresenter
{
    public function __construct(
        private readonly SermonViewPresenter $sermonViewPresenter,
    ) {}

    /**
     * Convert a collection of sermons into a Schema.org ItemList data array.
     *
     * Performance Optimization: Utilizes bulk presentation to pre-calculate
     * display data for all sermons in the collection, reducing redundant
     * logic and enabling efficient reuse of presenter results.
     *
     * @param  Collection<string, Collection<int, Sermon>>|Collection<int, Sermon>  $sermons
     * @return array<string, mixed>
     */
    public function toItemList(Collection $sermons): array
    {
        /** @var Collection<int, Sermon> $flatSermons */
        $flatSermons = $sermons->flatten(1)->filter(
            fn (mixed $sermon): bool => $sermon instanceof Sermon && app(SermonExposurePolicy::class)->isTypePublic($sermon->content_type),
        );

        $orgName = config()->string('church.name');
        $logoUrl = asset('images/Primary.png');
        $appUrl = config()->string('app.url');
        $orgId = $appUrl.'/#organization';

        $publisher = $this->buildPublisher($orgName, $logoUrl, $orgId);
        $contentLocation = $this->buildContentLocation($orgName, $orgId);
        $worksFor = $this->buildWorksFor($orgName, $orgId);

        return [
            '@context' => 'https://schema.org',
            '@type' => 'ItemList',
            'numberOfItems' => $flatSermons->count(),
            'itemListElement' => $flatSermons->values()->map(fn (Sermon $sermon, int $index): array => $this->buildListItem(
                $sermon,
                $index,
                $logoUrl,
                $publisher,
                $contentLocation,
                $worksFor
            ))->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPublisher(string $orgName, string $logoUrl, string $orgId): array
    {
        return [
            '@type' => 'Organization',
            'name' => $orgName,
            '@id' => $orgId,
            'logo' => [
                '@type' => 'ImageObject',
                'url' => $logoUrl,
                'width' => 444,
                'height' => 481,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildContentLocation(string $orgName, string $orgId): array
    {
        return [
            '@type' => 'Place',
            'name' => $orgName,
            '@id' => $orgId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildWorksFor(string $orgName, string $orgId): array
    {
        return [
            '@type' => 'Organization',
            'name' => $orgName,
            '@id' => $orgId,
        ];
    }

    /**
     * @param  ListSermonView  $sermonView
     * @param  array<string, mixed>  $worksFor
     * @return array<string, mixed>
     */
    private function resolveAuthor(Sermon $sermon, array $sermonView, array $worksFor): array
    {
        $author = [
            '@type' => 'Person',
            '@id' => $sermonView['preacher_url'].'#person',
            'name' => $sermonView['preacher_name'],
            'url' => $sermonView['preacher_url'],
            'jobTitle' => 'Preacher',
            'worksFor' => $worksFor,
        ];

        if ($sermonView['preacher_image_url']) {
            $author['image'] = $sermonView['preacher_image_url'];
        }

        return $author;
    }

    /**
     * @param  ListSermonView  $sermonView
     * @param  array<string, mixed>  $author
     * @param  array<string, mixed>  $publisher
     * @param  array<string, mixed>  $contentLocation
     * @return array<string, mixed>
     */
    private function buildArticle(
        Sermon $sermon,
        array $sermonView,
        string $datePublished,
        string $metaDescription,
        array $author,
        array $publisher,
        array $contentLocation,
        string $logoUrl,
        ?string $articleBody = null,
    ): array {
        $lastModified = ($sermon->updated_at instanceof Carbon && $sermon->updated_at->year > 0)
            ? $sermon->updated_at->toIso8601String()
            : $datePublished;

        $article = [
            '@type' => 'Article',
            '@id' => $sermonView['canonical_url'].'#sermon',
            'headline' => $sermon->title,
            'name' => $sermon->title,
            'url' => $sermonView['canonical_url'],
            'description' => $metaDescription,
            'articleBody' => $articleBody,
            'datePublished' => $datePublished,
            'dateModified' => $lastModified,
            'inLanguage' => 'en-GB',
            'genre' => 'Sermon',
            'articleSection' => 'Sermons',
            'contentLocation' => $contentLocation,
            'author' => $author,
            'publisher' => $publisher,
            'mainEntityOfPage' => [
                '@type' => 'WebPage',
                '@id' => $sermonView['canonical_url'].'#webpage',
            ],
            'image' => $sermonView['thumbnail_url'] ?: $logoUrl,
        ];

        $keywords = array_filter([
            $sermon->series,
            $sermonView['preacher_name'],
            $sermonView['display_reference'],
        ]);

        if ($keywords !== []) {
            $article['keywords'] = implode(', ', $keywords);
        }

        if ($sermon->series) {
            $article['isPartOf'] = [
                '@type' => 'CreativeWorkSeries',
                'name' => $sermon->series,
                'url' => $sermonView['series_url'],
                '@id' => $sermonView['series_url'].'#series',
            ];
        }

        if ($displayReference = $sermonView['display_reference']) {
            $article['about'] = [
                '@type' => 'Thing',
                'name' => $displayReference,
            ];
        }

        return $article;
    }

    /**
     * @param  ListSermonView  $sermonView
     * @param  array<string, mixed>  $author
     * @param  array<string, mixed>  $publisher
     * @return array<string, mixed>
     */
    private function buildVideoObject(
        Sermon $sermon,
        array $sermonView,
        string $datePublished,
        string $metaDescription,
        string $logoUrl,
        array $author,
        array $publisher,
    ): array {
        $video = [
            '@type' => 'VideoObject',
            'name' => $sermon->title,
            'description' => $metaDescription,
            'thumbnailUrl' => $sermonView['thumbnail_url'] ?: $logoUrl,
            'uploadDate' => $datePublished,
            'contentUrl' => $sermonView['video_url'],
            'author' => $author,
            'publisher' => $publisher,
        ];

        if ($sermonView['duration_iso8601']) {
            $video['duration'] = $sermonView['duration_iso8601'];
        }

        return $video;
    }

    /**
     * @param  ListSermonView  $sermonView
     * @param  array<string, mixed>  $author
     * @param  array<string, mixed>  $publisher
     * @return array<string, mixed>
     */
    private function buildAudioObject(
        Sermon $sermon,
        array $sermonView,
        string $datePublished,
        string $metaDescription,
        string $logoUrl,
        array $author,
        array $publisher,
    ): array {
        $audio = [
            '@type' => 'AudioObject',
            'name' => $sermon->title,
            'description' => $sermon->partial_recording
                ? 'Only part of this '.strtolower($sermon->content_type->label()).' was recorded. '.$metaDescription
                : $metaDescription,
            'thumbnailUrl' => $sermonView['thumbnail_url'] ?: $logoUrl,
            'contentUrl' => $sermonView['audio_url'],
            'encodingFormat' => 'audio/mpeg',
            'uploadDate' => $datePublished,
            'author' => $author,
            'publisher' => $publisher,
        ];

        // The MP3's own length, which can be shorter than the video's (review finding 5).
        $audioDuration = $sermonView['audio_duration_iso8601'] ?? $sermonView['duration_iso8601'];

        if ($audioDuration) {
            $audio['duration'] = $audioDuration;
        }

        return $audio;
    }

    /**
     * @param  array<string, mixed>  $publisher
     * @param  array<string, mixed>  $contentLocation
     * @param  array<string, mixed>  $worksFor
     * @return array<string, mixed>
     */
    private function buildListItem(
        Sermon $sermon,
        int $index,
        string $logoUrl,
        array $publisher,
        array $contentLocation,
        array $worksFor
    ): array {
        $sermonView = $this->sermonViewPresenter->presentForList($sermon);
        $datePublished = $sermon->date->toIso8601String();
        $metaDescription = $this->sermonViewPresenter->metaDescription($sermon);

        $author = $this->resolveAuthor($sermon, $sermonView, $worksFor);

        $articleBody = ($sermon->show_summary && $sermon->summary) ? strip_tags($sermon->summary) : null;

        $item = $this->buildArticle(
            $sermon,
            $sermonView,
            $datePublished,
            $metaDescription,
            $author,
            $publisher,
            $contentLocation,
            $logoUrl,
            $articleBody
        );

        if ($sermonView['video_url']) {
            $item['video'] = $this->buildVideoObject(
                $sermon,
                $sermonView,
                $datePublished,
                $metaDescription,
                $logoUrl,
                $author,
                $publisher,
            );
        }

        if ($sermonView['audio_url']) {
            $item['audio'] = $this->buildAudioObject(
                $sermon,
                $sermonView,
                $datePublished,
                $metaDescription,
                $logoUrl,
                $author,
                $publisher,
            );
        }

        return [
            '@type' => 'ListItem',
            'position' => $index + 1,
            'item' => $item,
        ];
    }
}
