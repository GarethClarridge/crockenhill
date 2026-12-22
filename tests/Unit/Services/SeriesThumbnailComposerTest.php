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

    public function test_overlap_is_only_allowed_with_a_credible_head_box_clear_of_the_title(): void
    {
        $composer = app(SeriesThumbnailComposer::class);
        $subject = ['x' => 320, 'y' => 60, 'width' => 580, 'height' => 660];
        $safeHead = ['x' => 500, 'y' => 120, 'width' => 160, 'height' => 250];
        $leftHead = ['x' => 270, 'y' => 120, 'width' => 160, 'height' => 250];
        $outsideHead = ['x' => 900, 'y' => 120, 'width' => 80, 'height' => 250];

        $this->assertSame(676, $composer->textRightEdge(700, 550, $subject, null));
        $this->assertSame(676, $composer->textRightEdge(700, 550, $subject, $leftHead));
        $this->assertSame(676, $composer->textRightEdge(700, 550, $subject, $outsideHead));
        $this->assertSame(788, $composer->textRightEdge(700, 550, $subject, $safeHead));
        $this->assertNull(ThumbnailFaceBounds::parse(['x' => 950, 'y' => 120, 'width' => 160, 'height' => 250]));
        $this->assertSame($safeHead, ThumbnailFaceBounds::parse($safeHead));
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
