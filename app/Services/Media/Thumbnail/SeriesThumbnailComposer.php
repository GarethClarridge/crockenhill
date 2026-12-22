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
        $portraitLeft = self::WIDTH;
        $rightEdge = self::WIDTH - self::INSET;

        if ($foreground !== null) {
            $portrait = clone $foreground['image'];
            // Preserve the orientation and fit the full cut-out within the right panel.
            $portrait->scale(width: max(1, min(570, (int) floor(672 * $portrait->width() / $portrait->height()))));
            $portraitLeft = self::WIDTH - $portrait->width() - 30;
            $rightEdge = $this->textRightEdge($portraitLeft, $portrait->width(), $foreground['bounds'], $face);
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
            $image->insert($portrait, $portraitLeft, self::HEIGHT - $portrait->height(), 'top-left');
        }

        $ink = $this->colour($canvas, ThumbnailSeriesPalette::INK);
        $ground = $this->colour($canvas, $background);
        $wordmarkY = self::INSET;
        foreach (['Crockenhill', 'Baptist', 'Church.'] as $line) {
            $this->draw($canvas, $this->measure($line, 22, $wordmarkFont), self::INSET, $wordmarkY, 22, $wordmarkFont, $ink);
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
     * @param  Bounds  $subject
     * @param  Bounds|null  $face
     */
    public function textRightEdge(int $portraitLeft, int $portraitWidth, array $subject, ?array $face): int
    {
        $noOverlap = $portraitLeft - 24;
        if ($face === null || $subject['width'] <= 0 || $subject['height'] <= 0) {
            return $noOverlap;
        }

        $faceX = $face['x'] * self::WIDTH / 1000;
        $faceY = $face['y'] * self::HEIGHT / 1000;
        $faceWidth = $face['width'] * self::WIDTH / 1000;
        $faceHeight = $face['height'] * self::HEIGHT / 1000;
        if ($faceX < $subject['x'] || $faceY < $subject['y']
            || $faceX + $faceWidth > $subject['x'] + $subject['width']
            || $faceY + $faceHeight > $subject['y'] + $subject['height']) {
            return $noOverlap;
        }

        // Protect the entire head horizontally, at every title baseline, with generous padding for review uncertainty.
        $scale = $portraitWidth / $subject['width'];
        $protectedLeft = $portraitLeft + ($faceX - $subject['x'] - $faceWidth * 0.35) * $scale - 28;

        return max($noOverlap, min($portraitLeft + 88, (int) floor($protectedLeft) - self::STROKE));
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
        $value = (int) hexdec(ltrim($hex, '#'));
        $colour = imagecolorallocate($canvas, ($value >> 16) & 255, ($value >> 8) & 255, $value & 255);

        if ($colour === false) {
            throw new RuntimeException('Unable to allocate thumbnail colour.');
        }

        return $colour;
    }
}
