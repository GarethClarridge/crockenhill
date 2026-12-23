<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Sermon;
use App\Services\Media\Thumbnail\SeriesThumbnailComposer;
use App\Services\Media\Thumbnail\ThumbnailFaceBounds;
use App\Services\Media\Thumbnail\ThumbnailSeriesPalette;
use Intervention\Image\Laravel\Facades\Image;
use Tests\TestCase;

final class SeriesThumbnailComposerTest extends TestCase
{
    public function test_series_palette_is_stable_and_meets_contrast_minimum(): void
    {
        $this->assertSame(ThumbnailSeriesPalette::background(' John  1 '), ThumbnailSeriesPalette::background('john 1'));

        $backgrounds = array_unique(array_map(
            fn (int $index): string => ThumbnailSeriesPalette::background('Series '.$index),
            range(1, 100),
        ));
        $this->assertCount(7, $backgrounds);

        foreach ($backgrounds as $background) {
            $ratio = ($this->luminance(ThumbnailSeriesPalette::INK) + 0.05) / ($this->luminance($background) + 0.05);
            $this->assertGreaterThanOrEqual(4.5, $ratio, $background);
        }
    }

    public function test_only_a_credible_head_box_places_the_portrait_by_its_head(): void
    {
        $composer = app(SeriesThumbnailComposer::class);
        $subject = ['x' => 320, 'y' => 60, 'width' => 580, 'height' => 660];
        $head = ['x' => 400, 'y' => 120, 'width' => 120, 'height' => 250];

        $this->assertNotNull($composer->placeByHead($subject, $head, 1280, 720));
        $this->assertNull($composer->placeByHead($subject, null, 1280, 720));
        $this->assertNull($composer->placeByHead($subject, [...$head, 'x' => 200], 1280, 720), 'Starts left of the cut-out.');
        $this->assertNull($composer->placeByHead($subject, [...$head, 'x' => 900, 'width' => 80], 1280, 720), 'Lies outside the cut-out.');
        $this->assertNull(ThumbnailFaceBounds::parse(['x' => 950, 'y' => 120, 'width' => 160, 'height' => 250]));
        $this->assertSame($head, ThumbnailFaceBounds::parse($head));
    }

    public function test_an_outstretched_arm_neither_shrinks_the_preacher_nor_moves_the_head(): void
    {
        $composer = app(SeriesThumbnailComposer::class);
        $head = ['x' => 500, 'y' => 200, 'width' => 80, 'height' => 200];
        $narrow = $composer->placeByHead(['x' => 540, 'y' => 130, 'width' => 300, 'height' => 590], $head, 1280, 720);
        $wide = $composer->placeByHead(['x' => 140, 'y' => 130, 'width' => 1000, 'height' => 590], $head, 1280, 720);

        $this->assertNotNull($narrow);
        $this->assertNotNull($wide);
        $this->assertSame($narrow['height'], $wide['height']);
        $scale = $wide['height'] / 590;
        $narrowHead = $narrow['x'] + (640 - 540) * $scale;
        $wideHead = $wide['x'] + (640 - 140) * $scale;
        $this->assertEqualsWithDelta($narrowHead, $wideHead, 1.0);
        // The title stops at 63.5% of the width, and the padded head starts after it.
        $this->assertGreaterThan(1280 * 0.635 + 28, $wideHead);
        $this->assertLessThan(1280 * 0.635, $wide['x'], 'The arm runs behind the title.');
    }

    public function test_the_card_holds_a_monochrome_portrait_and_leaves_the_title_side_plain(): void
    {
        $portrait = Image::createImage(300, 590)->fill('#FF0000');
        $rendered = app(SeriesThumbnailComposer::class)->composeCard(
            new Sermon(['title' => 'The happy pilgrimage', 'series' => 'Joshua']),
            ['image' => $portrait, 'bounds' => ['x' => 540, 'y' => 130, 'width' => 300, 'height' => 590]],
            ['x' => 500, 'y' => 200, 'width' => 80, 'height' => 200],
        );

        $this->assertSame([960, 640], [$rendered->width(), $rendered->height()]);
        $canvas = $rendered->core()->native();
        $this->assertInstanceOf(\GdImage::class, $canvas);
        $ground = hexdec(ltrim(ThumbnailSeriesPalette::background('Joshua'), '#'));
        for ($y = 0; $y < 640; $y += 8) {
            for ($x = 0; $x < 400; $x += 8) {
                $this->assertSame($ground, imagecolorat($canvas, $x, $y));
            }
        }

        // Pure red becomes a dark tone of the series colour: every channel moves the same share of the way to black.
        $pixel = imagecolorat($canvas, 720, 600);
        $this->assertNotSame($ground, $pixel);
        $share = static fn (int $shift): float => ($pixel >> $shift & 255) / max(1, $ground >> $shift & 255);
        $this->assertEqualsWithDelta($share(16), $share(8), 0.05);
        $this->assertEqualsWithDelta($share(16), $share(0), 0.05);
        $this->assertLessThan(1.0, $share(16));
    }

    public function test_a_wide_pose_without_a_head_box_leaves_the_card_plain(): void
    {
        $rendered = app(SeriesThumbnailComposer::class)->composeCard(
            new Sermon(['title' => 'The happy pilgrimage', 'series' => 'Joshua']),
            ['image' => Image::createImage(870, 494)->fill('#FFFFFF'), 'bounds' => ['x' => 100, 'y' => 226, 'width' => 870, 'height' => 494]],
        );

        $canvas = $rendered->core()->native();
        $this->assertInstanceOf(\GdImage::class, $canvas);
        $this->assertSame(hexdec(ltrim(ThumbnailSeriesPalette::background('Joshua'), '#')), imagecolorat($canvas, 800, 620));
    }

    public function test_a_long_title_renders_at_full_size_without_a_portrait_when_space_runs_out(): void
    {
        $sermon = new Sermon([
            'title' => str_repeat('A surprisingly long sermon title ', 7).'and Jesus',
            'series' => 'Joshua',
            'reference' => 'Joshua 24:14–28',
        ]);
        $subject = ['x' => 320, 'y' => 60, 'width' => 570, 'height' => 660];
        $portrait = Image::createImage(570, 660)->fill('#FFFFFF');
        $composer = app(SeriesThumbnailComposer::class);

        $rendered = $composer->compose($sermon, ['image' => $portrait, 'bounds' => $subject], portraitUsed: $portraitUsed);
        $this->assertFalse($portraitUsed);
        $this->assertSame(1280, $rendered->width());
        $this->assertSame(720, $rendered->height());
        $native = $rendered->core()->native();
        $this->assertInstanceOf(\GdImage::class, $native);
        $this->assertSame(strtolower(ThumbnailSeriesPalette::background('Joshua')), sprintf('#%06x', imagecolorat($native, 1180, 650)));
    }

    public function test_title_lines_are_evenly_spaced_whatever_letters_they_hold(): void
    {
        // Only the first of the three lines has descenders.
        $rendered = app(SeriesThumbnailComposer::class)->compose(new Sermon([
            'title' => 'Happy pilgrimage AAAAAAAAAAAAAAAAA HHHHHHHHHHHHHHHHH',
            'series' => 'Joshua',
        ]), null);
        $canvas = $rendered->core()->native();
        $this->assertInstanceOf(\GdImage::class, $canvas);

        // Each line's first capital stands on its baseline, below the wordmark.
        $baselines = [];
        $inked = false;
        for ($y = 185; $y < 720; $y++) {
            $ink = false;
            for ($x = 60; $x < 100; $x++) {
                $ink = $ink || (imagecolorat($canvas, $x, $y) >> 16 & 255) > 200;
            }
            if ($inked && ! $ink) {
                $baselines[] = $y;
            }
            $inked = $ink;
        }

        $this->assertCount(3, $baselines);
        $this->assertEqualsWithDelta($baselines[1] - $baselines[0], $baselines[2] - $baselines[1], 1);
    }

    private function luminance(string $hex): float
    {
        $channels = str_split(ltrim($hex, '#'), 2);
        $rgb = array_map(static function (string $channel): float {
            $value = hexdec($channel) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, $channels);

        return $rgb[0] * 0.2126 + $rgb[1] * 0.7152 + $rgb[2] * 0.0722;
    }
}
