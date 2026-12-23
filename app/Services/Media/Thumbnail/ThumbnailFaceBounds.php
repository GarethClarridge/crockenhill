<?php

declare(strict_types=1);

namespace App\Services\Media\Thumbnail;

final class ThumbnailFaceBounds
{
    /** @return array{x:int,y:int,width:int,height:int}|null Coordinates normalised to the full frame (0–1000). */
    public static function parse(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $x = $value['x'] ?? null;
        $y = $value['y'] ?? null;
        $width = $value['width'] ?? null;
        $height = $value['height'] ?? null;
        if (! is_int($x) || ! is_int($y) || ! is_int($width) || ! is_int($height)
            || $x < 0 || $y < 0 || $width < 20 || $height < 25 || $width > 800 || $height > 950
            || $x > 1000 - $width || $y > 1000 - $height) {
            return null;
        }

        return ['x' => $x, 'y' => $y, 'width' => $width, 'height' => $height];
    }
}
