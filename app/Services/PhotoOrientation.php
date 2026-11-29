<?php

namespace App\Services;

use GdImage;

class PhotoOrientation
{
    public static function apply(GdImage $image, string $bytes): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            return $image;
        }

        try {
            fwrite($stream, $bytes);
            rewind($stream);
            $orientation = @exif_read_data($stream, 'IFD0')['Orientation'] ?? 1;
        } finally {
            fclose($stream);
        }

        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }

        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }
}
