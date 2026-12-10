<?php

namespace App\Services;

use InvalidArgumentException;
use ZipArchive;

class AndroidApkManifest
{
    private const MAX_MANIFEST_BYTES = 1024 * 1024;

    private const ANDROID_NAMESPACE = 'http://schemas.android.com/apk/res/android';

    /** @return array{package: string, version: string, build_number: int} */
    public function read(string $path): array
    {
        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            throw $this->invalid();
        }

        try {
            $entry = $archive->statName('AndroidManifest.xml');
            if ($entry === false || $entry['size'] < 8 || $entry['size'] > self::MAX_MANIFEST_BYTES
                || $archive->locateName('classes.dex') === false) {
                throw $this->invalid();
            }

            $xml = $archive->getFromIndex($entry['index'], self::MAX_MANIFEST_BYTES);
            if ($xml === false || strlen($xml) !== $entry['size']) {
                throw $this->invalid();
            }

            return $this->parse($xml);
        } finally {
            $archive->close();
        }
    }

    /** @return array{package: string, version: string, build_number: int} */
    private function parse(string $xml): array
    {
        $size = strlen($xml);
        if ($this->uint16($xml, 0) !== 0x0003 || $this->uint16($xml, 2) !== 8 || $this->uint32($xml, 4) !== $size) {
            throw $this->invalid();
        }

        $pool = null;
        for ($offset = 8; $offset + 8 <= $size; $offset += $length) {
            $type = $this->uint16($xml, $offset);
            $headerSize = $this->uint16($xml, $offset + 2);
            $length = $this->uint32($xml, $offset + 4);
            if ($headerSize < 8 || $length < $headerSize || $length > $size - $offset) {
                throw $this->invalid();
            }

            if ($type === 0x0001) {
                if ($pool !== null || $headerSize < 28) {
                    throw $this->invalid();
                }
                $pool = substr($xml, $offset, $length);
            }

            if ($type === 0x0102 && $pool !== null && $headerSize >= 16) {
                return $this->readRoot(substr($xml, $offset, $length), $headerSize, $pool);
            }
        }

        throw $this->invalid();
    }

    /** @return array{package: string, version: string, build_number: int} */
    private function readRoot(string $element, int $extension, string $pool): array
    {
        if (strlen($element) < $extension + 20
            || $this->uint32($element, $extension) !== 0xFFFFFFFF
            || $this->string($pool, $this->uint32($element, $extension + 4)) !== 'manifest') {
            throw $this->invalid();
        }

        $start = $this->uint16($element, $extension + 8);
        $stride = $this->uint16($element, $extension + 10);
        $count = $this->uint16($element, $extension + 12);
        if ($start < 20 || $stride < 20 || $extension + $start + $count * $stride > strlen($element)) {
            throw $this->invalid();
        }

        $metadata = [];
        for ($index = 0; $index < $count; $index++) {
            $offset = $extension + $start + $index * $stride;
            $namespace = $this->uint32($element, $offset);
            $name = $this->string($pool, $this->uint32($element, $offset + 4));
            $key = match (true) {
                $namespace === 0xFFFFFFFF && $name === 'package' => 'package',
                $namespace !== 0xFFFFFFFF && in_array($name, ['versionName', 'versionCode', 'versionCodeMajor'], true)
                    && $this->string($pool, $namespace) === self::ANDROID_NAMESPACE => $name,
                default => null,
            };
            if ($key === null) {
                continue;
            }

            $valueType = ord($element[$offset + 15]);
            $value = $this->uint32($element, $offset + 16);
            if (isset($metadata[$key]) || $this->uint16($element, $offset + 12) !== 8) {
                throw $this->invalid();
            }

            $metadata[$key] = match ($key) {
                'package', 'versionName' => $valueType === 0x03 ? $this->string($pool, $value) : throw $this->invalid(),
                default => in_array($valueType, [0x10, 0x11], true) ? $value : throw $this->invalid(),
            };
        }

        if (! isset($metadata['package'], $metadata['versionName'], $metadata['versionCode']) || ($metadata['versionCodeMajor'] ?? 0) !== 0) {
            throw $this->invalid();
        }

        return ['package' => $metadata['package'], 'version' => $metadata['versionName'], 'build_number' => $metadata['versionCode']];
    }

    private function string(string $pool, int $index): string
    {
        $header = $this->uint16($pool, 2);
        $count = $this->uint32($pool, 8);
        $strings = $this->uint32($pool, 20);
        $styles = $this->uint32($pool, 24);
        $end = $styles ?: strlen($pool);
        if ($index >= $count || $header + $count * 4 > $strings || $strings > $end || $end > strlen($pool)) {
            throw $this->invalid();
        }

        $offset = $strings + $this->uint32($pool, $header + $index * 4);
        if ($offset >= $end) {
            throw $this->invalid();
        }

        if ($this->uint32($pool, 16) & 0x100) {
            $this->stringLength($pool, $offset, 1);
            $length = $this->stringLength($pool, $offset, 1);
            $encoding = 'UTF-8';
            $terminator = "\0";
        } else {
            $length = $this->stringLength($pool, $offset, 2) * 2;
            $encoding = 'UTF-16LE';
            $terminator = "\0\0";
        }

        if ($offset + $length + strlen($terminator) > $end || substr($pool, $offset + $length, strlen($terminator)) !== $terminator) {
            throw $this->invalid();
        }

        $value = substr($pool, $offset, $length);
        if (! mb_check_encoding($value, $encoding)) {
            throw $this->invalid();
        }

        return mb_convert_encoding($value, 'UTF-8', $encoding);
    }

    private function stringLength(string $pool, int &$offset, int $width): int
    {
        if ($offset + $width > strlen($pool)) {
            throw $this->invalid();
        }

        $first = $width === 1 ? ord($pool[$offset]) : $this->uint16($pool, $offset);
        $offset += $width;
        $bits = $width * 8;
        $flag = 1 << ($bits - 1);
        if (($first & $flag) === 0) {
            return $first;
        }

        if ($offset + $width > strlen($pool)) {
            throw $this->invalid();
        }

        $second = $width === 1 ? ord($pool[$offset]) : $this->uint16($pool, $offset);
        $offset += $width;

        return (($first & ($flag - 1)) << $bits) | $second;
    }

    private function uint16(string $bytes, int $offset): int
    {
        return unpack('v', $bytes, $offset)[1];
    }

    private function uint32(string $bytes, int $offset): int
    {
        return unpack('V', $bytes, $offset)[1];
    }

    private function invalid(): InvalidArgumentException
    {
        return new InvalidArgumentException('Manifest APK tidak valid atau metadata versi tidak dapat dibaca.');
    }
}
