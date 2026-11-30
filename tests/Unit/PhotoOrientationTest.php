<?php

namespace Tests\Unit;

use App\Services\PhotoOrientation;
use PHPUnit\Framework\TestCase;

class PhotoOrientationTest extends TestCase
{
    public function test_camera_exif_orientations_work_without_the_exif_extension(): void
    {
        $expected = [
            1 => [[1, 2], [3, 4], [5, 6]],
            2 => [[2, 1], [4, 3], [6, 5]],
            3 => [[6, 5], [4, 3], [2, 1]],
            4 => [[5, 6], [3, 4], [1, 2]],
            5 => [[1, 3, 5], [2, 4, 6]],
            6 => [[5, 3, 1], [6, 4, 2]],
            7 => [[6, 4, 2], [5, 3, 1]],
            8 => [[2, 4, 6], [1, 3, 5]],
        ];
        foreach (['little', 'big'] as $endian) {
            foreach ($expected as $orientation => $rows) {
                $image = imagecreatetruecolor(2, 3);
                for ($y = 0; $y < 3; $y++) {
                    for ($x = 0; $x < 2; $x++) {
                        imagesetpixel($image, $x, $y, $y * 2 + $x + 1);
                    }
                }
                $tiff = $endian === 'little'
                    ? 'II'.pack('vVv', 42, 8, 1).pack('vvVv', 274, 3, 1, $orientation).str_repeat("\0", 6)
                    : 'MM'.pack('nNn', 42, 8, 1).pack('nnNn', 274, 3, 1, $orientation).str_repeat("\0", 6);
                $exif = "Exif\0\0".$tiff;
                $bytes = "\xFF\xD8\xFF\xE1".pack('n', strlen($exif) + 2).$exif."\xFF\xD9";
                $result = PhotoOrientation::apply($image, $bytes);
                $this->assertSame(count($rows[0]), imagesx($result));
                $this->assertSame(count($rows), imagesy($result));
                foreach ($rows as $y => $row) {
                    foreach ($row as $x => $color) {
                        $this->assertSame($color, imagecolorat($result, $x, $y), "$endian orientation $orientation");
                    }
                }
                imagedestroy($result);
            }
        }
    }

    public function test_missing_or_truncated_metadata_does_not_rotate_the_photo(): void
    {
        foreach (['', "\xFF\xD8\xFF\xE1\xFF\xFF", "\xFF\xD8\xFF\xE1\0\x10Exif\0\0II"] as $bytes) {
            $image = imagecreatetruecolor(2, 3);
            $result = PhotoOrientation::apply($image, $bytes);
            $this->assertSame([2, 3], [imagesx($result), imagesy($result)]);
            imagedestroy($result);
        }
    }
}
