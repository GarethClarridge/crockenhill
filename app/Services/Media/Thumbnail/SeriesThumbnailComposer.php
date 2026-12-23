<?php

declare(strict_types=1);

namespace App\Services\Media\Thumbnail;

use App\Models\Sermon;
use App\Presenters\SermonViewPresenter;
use GdImage;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Laravel\Facades\Image;
use RuntimeException;

/**
 * @phpstan-type Bounds array{x:int,y:int,width:int,height:int}
 * @phpstan-type Line array{text:string,left:int,top:int,width:int,height:int}
 */
final class SeriesThumbnailComposer
{
    private const int WIDTH = ThumbnailGenerationService::WEB_WIDTH;

    private const int HEIGHT = ThumbnailGenerationService::WEB_HEIGHT;

    private const int INSET = 64;

    private const int STROKE = 4;

    private const int REFERENCE_SIZE = 27;

    private const int REFERENCE_GAP = 28;

    /** The card's text-free picture: the same 3:2 shape as the title panel on `<x-sermon-card>`. */
    public const int CARD_WIDTH = 960;

    public const int CARD_HEIGHT = 640;

    /**
     * Where the title must stop so that it stays clear of the head, across every thumbnail and card.
     * The card's share is repeated as the title width in `sermon-card.blade.php`; change both together.
     */
    private const float TITLE_EDGE = 0.635;

    private const float CARD_TITLE_EDGE = 0.65;

    private const float HEAD_HEIGHT = 0.28;

    private const float TOP_MARGIN = 0.05;

    /** Beyond this a small head in a wide shot is only blurred, not made clearer. */
    private const float MAX_ENLARGEMENT = 2.5;

    public function __construct(private readonly SermonViewPresenter $presenter) {}

    /**
     * @param  array{image:ImageInterface,bounds:Bounds}|null  $foreground
     * @param  Bounds|null  $face  Full-frame coordinates normalised to 0–1000.
     */
    public function compose(Sermon $sermon, ?array $foreground, ?array $face = null, ?bool &$portraitUsed = null): ImageInterface
    {
        $background = ThumbnailSeriesPalette::background($sermon->series);
        $image = Image::createImage(self::WIDTH, self::HEIGHT)->fill($background);
        $canvas = $image->core()->native();

        if (! $canvas instanceof GdImage) {
            throw new RuntimeException('Series thumbnails require GD.');
        }

        $titleFont = public_path('fonts/Montserrat-Black.ttf');
        $referenceFont = public_path('fonts/Montserrat-Regular.ttf');
        $wordmarkFont = public_path('fonts/Montserrat-ExtraBold.ttf');
        $reference = $this->presenter->displayReference($sermon) ?? '';
        $title = trim($sermon->title);
        $portrait = null;
        $place = null;
        $portraitLeft = self::WIDTH;
        $rightEdge = self::WIDTH - self::INSET;

        if ($foreground !== null) {
            $place = $this->placeByHead($foreground['bounds'], $face, self::WIDTH, self::HEIGHT, self::TITLE_EDGE);
            if ($place !== null) {
                $rightEdge = (int) floor(self::WIDTH * self::TITLE_EDGE);
            } else {
                // Without a trustworthy head box, fit the full cut-out within the right panel and keep the title off it.
                $place = $this->fitBottomRight($foreground['bounds'], self::WIDTH, self::HEIGHT, 570, 30);
                $rightEdge = $place['x'] - 24;
            }
            $portraitLeft = $place['x'];
            $portrait = $this->monochrome($foreground['image'], $place, $background);
        }

        $layout = $this->layout($title, $reference, $rightEdge - self::INSET, $portrait === null ? 24 : 46, $titleFont, $referenceFont);
        if ($layout === null && $portrait !== null) {
            // Prefer the entire title at a readable size over squeezing in the photograph.
            return $this->compose($sermon, null, portraitUsed: $portraitUsed);
        }
        if ($layout === null) {
            throw new RuntimeException('The full sermon title and reference do not fit.');
        }

        $portraitUsed = $portrait !== null;
        if ($portrait !== null) {
            imagecopy($canvas, $portrait, $place['x'], $place['y'], 0, 0, $place['width'], $place['height']);
        }

        $ink = $this->colour($canvas, ThumbnailSeriesPalette::INK);
        $ground = $this->colour($canvas, $background);
        $wordmarkY = self::INSET;
        foreach (['Crockenhill', 'Baptist', 'Church.'] as $line) {
            $this->draw($canvas, $this->measure($line, 22, $wordmarkFont), self::INSET, $wordmarkY, 22, $wordmarkFont, $ink, $ground);
            $wordmarkY += 30;
        }

        $y = max(190, (int) floor(420 - $layout['height'] / 2));
        ['ascent' => $ascent, 'pitch' => $pitch] = $this->titleMetrics($layout['title_size'], $titleFont);
        foreach ($layout['title'] as $index => $line) {
            $inkTop = $y + $ascent + $index * $pitch + $line['top'];
            $this->draw($canvas, $line, self::INSET, $inkTop, $layout['title_size'], $titleFont, $ink, self::INSET + $line['width'] >= $portraitLeft - self::STROKE ? $ground : null);
        }

        $y += $layout['title'] === [] ? 0 : $this->titleHeight($layout['title'], $layout['title_size'], $titleFont) + self::REFERENCE_GAP;
        foreach ($layout['reference'] as $line) {
            $this->draw($canvas, $line, self::INSET, $y, self::REFERENCE_SIZE, $referenceFont, $ink, self::INSET + $line['width'] >= $portraitLeft - self::STROKE ? $ground : null);
            $y += $line['height'] + 10;
        }

        return $image;
    }

    /**
     * The portrait on its series ground with no words, for a card that sets its title as live text.
     *
     * @param  array{image:ImageInterface,bounds:Bounds}|null  $foreground
     * @param  Bounds|null  $face  Full-frame coordinates normalised to 0–1000.
     */
    public function composeCard(Sermon $sermon, ?array $foreground, ?array $face = null): ImageInterface
    {
        $background = ThumbnailSeriesPalette::background($sermon->series);
        $image = Image::createImage(self::CARD_WIDTH, self::CARD_HEIGHT)->fill($background);
        $canvas = $image->core()->native();

        if (! $canvas instanceof GdImage) {
            throw new RuntimeException('Series thumbnails require GD.');
        }

        if ($foreground !== null) {
            $place = $this->placeByHead($foreground['bounds'], $face, self::CARD_WIDTH, self::CARD_HEIGHT, self::CARD_TITLE_EDGE)
                ?? $this->fitBottomRight($foreground['bounds'], self::CARD_WIDTH, self::CARD_HEIGHT, (int) floor(self::CARD_WIDTH * (1 - self::CARD_TITLE_EDGE)), 0);

            // Squeezed beside the title, a wide pose becomes a tiny figure; the plain ground looks better.
            if ($place['height'] < self::CARD_HEIGHT / 2) {
                return $image;
            }

            $portrait = $this->monochrome($foreground['image'], $place, $background);
            imagecopy($canvas, $portrait, $place['x'], $place['y'], 0, 0, $place['width'], $place['height']);
        }

        return $image;
    }

    /**
     * Size and place a cut-out by its head, so an outstretched arm runs behind the title or off the
     * edge instead of shrinking the preacher. The padded head always starts at the title edge.
     *
     * @param  Bounds  $subject  The cut-out's place in the full frame, in pixels.
     * @param  Bounds|null  $face  Full-frame coordinates normalised to 0–1000.
     * @return Bounds|null Null when there is no head box that can be trusted.
     */
    public function placeByHead(array $subject, ?array $face, int $width, int $height, float $titleEdge = self::TITLE_EDGE): ?array
    {
        if ($face === null || $subject['width'] <= 0 || $subject['height'] <= 0) {
            return null;
        }

        $headX = $face['x'] * self::WIDTH / 1000 - $subject['x'];
        $headY = $face['y'] * self::HEIGHT / 1000 - $subject['y'];
        $headWidth = $face['width'] * self::WIDTH / 1000;
        $headHeight = $face['height'] * self::HEIGHT / 1000;
        if ($headX < 0 || $headY < 0 || $headX + $headWidth > $subject['width'] || $headY + $headHeight > $subject['height']) {
            return null;
        }

        $scale = min(self::MAX_ENLARGEMENT, $height * self::HEAD_HEIGHT / $headHeight);
        $scaledHeight = max(1, (int) round($subject['height'] * $scale));
        // Generous padding covers the review's uncertainty about where the head ends.
        $headLeft = $width * $titleEdge + $headWidth * $scale * 0.35 + $width * 28 / self::WIDTH;
        // Stand on the bottom edge, or run past it when the figure is taller than the canvas.
        $top = max($height - $scaledHeight, (int) round($height * self::TOP_MARGIN));

        if ($headLeft + $headWidth * $scale > $width || $top + ($headY + $headHeight) * $scale > $height) {
            return null;
        }

        return [
            'x' => (int) round($headLeft - $headX * $scale),
            'y' => $top,
            'width' => max(1, (int) round($subject['width'] * $scale)),
            'height' => $scaledHeight,
        ];
    }

    /**
     * @param  Bounds  $subject
     * @return Bounds
     */
    private function fitBottomRight(array $subject, int $width, int $height, int $maxWidth, int $rightGap): array
    {
        $scale = min($maxWidth / $subject['width'], $height * (1 - self::TOP_MARGIN) / $subject['height']);
        $scaledWidth = max(1, (int) floor($subject['width'] * $scale));
        $scaledHeight = max(1, (int) floor($subject['height'] * $scale));

        return ['x' => $width - $scaledWidth - $rightGap, 'y' => $height - $scaledHeight, 'width' => $scaledWidth, 'height' => $scaledHeight];
    }

    /**
     * The cut-out at its placed size, from a deep shade of the series ground to a pale tint of it.
     *
     * @param  Bounds  $place
     */
    private function monochrome(ImageInterface $cutOut, array $place, string $background): GdImage
    {
        $scaled = (clone $cutOut)->resize($place['width'], $place['height'])->core()->native();
        if (! $scaled instanceof GdImage) {
            throw new RuntimeException('Series thumbnails require GD.');
        }

        $tones = $this->tones($background);
        imagepalettetotruecolor($scaled);
        imagealphablending($scaled, false);
        for ($y = 0, $height = imagesy($scaled); $y < $height; $y++) {
            for ($x = 0, $width = imagesx($scaled); $x < $width; $x++) {
                $pixel = (int) imagecolorat($scaled, $x, $y);
                $alpha = $pixel & 0x7F000000;
                if ($alpha === 0x7F000000) {
                    continue;
                }
                $tone = intdiv(213 * ($pixel >> 16 & 255) + 715 * ($pixel >> 8 & 255) + 72 * ($pixel & 255), 1000);
                imagesetpixel($scaled, $x, $y, $alpha | $tones[$tone]);
            }
        }
        imagealphablending($scaled, true);

        return $scaled;
    }

    /** @return non-empty-list<int> One colour for each of the 256 levels of brightness. */
    private function tones(string $background): array
    {
        $ground = $this->channels($background);
        $ink = $this->channels(ThumbnailSeriesPalette::INK);
        $black = [0, 0, 0];
        $stops = [[$black, 0.6], [$black, 0.05], [$ink, 0.42], [$ink, 0.88]];

        $tones = [];
        for ($level = 0; $level < 256; $level++) {
            $position = $level / 255 * 3;
            $stop = min(2, (int) $position);
            $colour = 0;
            foreach ([0, 1, 2] as $channel) {
                [$from, $to] = array_map(
                    static fn (array $mix): float => $ground[$channel] + ($mix[0][$channel] - $ground[$channel]) * $mix[1],
                    [$stops[$stop], $stops[$stop + 1]],
                );
                $colour = $colour << 8 | (int) round($from + ($to - $from) * ($position - $stop));
            }
            $tones[] = $colour;
        }

        return $tones;
    }

    /** @return array{int<0, 255>, int<0, 255>, int<0, 255>} */
    private function channels(string $hex): array
    {
        $value = (int) hexdec(ltrim($hex, '#'));

        return [$value >> 16 & 255, $value >> 8 & 255, $value & 255];
    }

    /** @return array{title:list<Line>,title_size:int,reference:list<Line>,height:int}|null */
    private function layout(string $title, string $reference, int $maxWidth, int $minSize, string $titleFont, string $referenceFont): ?array
    {
        $referenceLines = $this->wrap($reference, $maxWidth, self::REFERENCE_SIZE, $referenceFont);
        $referenceHeight = array_sum(array_column($referenceLines, 'height')) + max(0, count($referenceLines) - 1) * 10;

        for ($size = 83; $size >= $minSize; $size -= 2) {
            $titleLines = $this->wrap($title, $maxWidth, $size, $titleFont);
            $belowTitle = ($referenceLines === [] || $titleLines === [] ? 0 : self::REFERENCE_GAP) + $referenceHeight;
            $height = $this->titleHeight($titleLines, $size, $titleFont) + $belowTitle;

            if ($height <= 436 && max([0, ...array_column($titleLines, 'width'), ...array_column($referenceLines, 'width')]) <= $maxWidth) {
                $balanced = $this->balanceFinalLine($titleLines, $maxWidth, $size, $titleFont);
                $balancedHeight = $this->titleHeight($balanced, $size, $titleFont) + $belowTitle;

                return ['title' => $balancedHeight <= 436 ? $balanced : $titleLines, 'title_size' => $size,
                    'reference' => $referenceLines, 'height' => $balancedHeight <= 436 ? $balancedHeight : $height];

            }
        }

        return null;
    }

    /**
     * One baseline step for every line of a size, so the gaps do not follow each line's own letters.
     *
     * @return array{ascent:int,pitch:int}
     */
    private function titleMetrics(int $size, string $font): array
    {
        $capitalAndDescender = $this->measure('Hg', $size, $font);

        return ['ascent' => -$capitalAndDescender['top'], 'pitch' => $capitalAndDescender['height'] + 6];
    }

    /**
     * From the first line's capital height to the last line's lowest ink.
     *
     * @param  list<Line>  $lines
     */
    private function titleHeight(array $lines, int $size, string $font): int
    {
        if ($lines === []) {
            return 0;
        }

        $metrics = $this->titleMetrics($size, $font);
        $last = $lines[count($lines) - 1];

        return $metrics['ascent'] + (count($lines) - 1) * $metrics['pitch'] + $last['top'] + $last['height'];
    }

    /**
     * Avoid a stranded last word, or a trailing conjunction, when a two-line rebalance fits.
     *
     * @param  list<Line>  $lines
     * @return list<Line>
     */
    private function balanceFinalLine(array $lines, int $maxWidth, int $size, string $font): array
    {
        $last = count($lines) - 1;
        if ($last < 1 || str_contains($lines[$last]['text'], ' ')) {
            return $lines;
        }

        $previous = explode(' ', $lines[$last - 1]['text']);
        if (count($previous) < 3) {
            return $lines;
        }

        $end = $this->measure(array_pop($previous).' '.$lines[$last]['text'], $size, $font);
        if ($end['width'] <= $maxWidth) {
            $lines[$last - 1] = $this->measure(implode(' ', $previous), $size, $font);
            $lines[$last] = $end;
        }

        return $lines;
    }

    /** @return list<Line> */
    private function wrap(string $text, int $maxWidth, int $size, string $font): array
    {
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lines = [];
        $line = '';
        foreach ($words as $word) {
            $next = $line === '' ? $word : $line.' '.$word;
            if ($line !== '' && $this->measure($next, $size, $font)['width'] > $maxWidth) {
                $lines[] = $this->measure($line, $size, $font);
                $line = $word;
            } else {
                $line = $next;
            }

            if ($size <= 27) {
                while (mb_strlen($line) > 1 && $this->measure($line, $size, $font)['width'] > $maxWidth) {
                    $length = mb_strlen($line) - 1;
                    while ($length > 1 && $this->measure(mb_substr($line, 0, $length), $size, $font)['width'] > $maxWidth) {
                        $length--;
                    }
                    $lines[] = $this->measure(mb_substr($line, 0, $length), $size, $font);
                    $line = mb_substr($line, $length);
                }
            }
        }
        if ($line !== '') {
            $lines[] = $this->measure($line, $size, $font);
        }

        return $lines;
    }

    /** @return Line */
    private function measure(string $text, int $size, string $font): array
    {
        $box = imagettfbbox($size, 0, $font, $text);
        if ($box === false) {
            throw new RuntimeException('Unable to measure thumbnail typography.');
        }

        $left = min($box[0], $box[2], $box[4], $box[6]);
        $top = min($box[1], $box[3], $box[5], $box[7]);

        return [
            'text' => $text,
            'left' => $left,
            'top' => $top,
            'width' => max($box[0], $box[2], $box[4], $box[6]) - $left + 1,
            'height' => max($box[1], $box[3], $box[5], $box[7]) - $top + 1,
        ];
    }

    /** @param Line $line */
    private function draw(GdImage $canvas, array $line, int $x, int $y, int $size, string $font, int $ink, ?int $ground = null): void
    {
        $x -= $line['left'];
        $y -= $line['top'];
        if ($ground !== null) {
            // Knock the series ground out immediately around overlapping letters for predictable contrast.
            for ($dy = -self::STROKE; $dy <= self::STROKE; $dy++) {
                for ($dx = -self::STROKE; $dx <= self::STROKE; $dx++) {
                    if ($dx ** 2 + $dy ** 2 <= self::STROKE ** 2) {
                        imagettftext($canvas, $size, 0, $x + $dx, $y + $dy, $ground, $font, $line['text']);
                    }
                }
            }
        }
        imagettftext($canvas, $size, 0, $x, $y, $ink, $font, $line['text']);
    }

    private function colour(GdImage $canvas, string $hex): int
    {
        $colour = imagecolorallocate($canvas, ...$this->channels($hex));

        if ($colour === false) {
            throw new RuntimeException('Unable to allocate thumbnail colour.');
        }

        return $colour;
    }
}
