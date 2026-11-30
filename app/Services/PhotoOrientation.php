<?php

namespace App\Services;

use GdImage;

class PhotoOrientation
{
    public static function apply(GdImage $image, string $bytes): GdImage
    {
        $orientation = self::orientation($bytes);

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

    private static function orientation(string $bytes): int
    {
        if (! str_starts_with($bytes, "\xFF\xD8")) {
            return 1;
        }
        $length = strlen($bytes);
        $offset = 2;
        while ($offset + 4 <= $length && ord($bytes[$offset]) === 255) {
            $marker = ord($bytes[$offset + 1]);
            if ($marker === 218 || $marker === 217) {
                break;
            }
            $size = unpack('n', substr($bytes, $offset + 2, 2))[1];
            if ($size < 2 || $offset + 2 + $size > $length) {
                break;
            }
            $segment = substr($bytes, $offset + 4, $size - 2);
            if ($marker === 225 && str_starts_with($segment, "Exif\0\0")) {
                return self::tiffOrientation(substr($segment, 6));
            }
            $offset += 2 + $size;
        }

        return 1;
    }

    private static function tiffOrientation(string $tiff): int
    {
        $length = strlen($tiff);
        if ($length < 8 || ! in_array(substr($tiff, 0, 2), ['II', 'MM'], true)) {
            return 1;
        }
        $little = substr($tiff, 0, 2) === 'II';
        $short = $little ? 'v' : 'n';
        $long = $little ? 'V' : 'N';
        if (unpack($short, substr($tiff, 2, 2))[1] !== 42) {
            return 1;
        }
        $directory = unpack($long, substr($tiff, 4, 4))[1];
        if ($directory < 8 || $directory + 2 > $length) {
            return 1;
        }
        $count = unpack($short, substr($tiff, $directory, 2))[1];
        for ($index = 0; $index < $count; $index++) {
            $position = $directory + 2 + $index * 12;
            if ($position + 12 > $length) {
                break;
            }
            if (unpack($short, substr($tiff, $position, 2))[1] === 274
                && unpack($short, substr($tiff, $position + 2, 2))[1] === 3
                && unpack($long, substr($tiff, $position + 4, 4))[1] === 1) {
                $value = unpack($short, substr($tiff, $position + 8, 2))[1];

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }
}
