<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Services\EmployeePhotos;
use App\Services\PhotoOrientation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

class ImportEmployeePhotos extends Command
{
    protected $signature = 'employees:import-photos {archive} {--apply : Save the matched portraits}';

    protected $description = 'Match SIMPEG employee portraits by ID in ZIP filenames';

    public function handle(): int
    {
        $zip = new ZipArchive;
        if ($zip->open($this->argument('archive'), ZipArchive::RDONLY) !== true) {
            $this->error('ZIP tidak bisa dibuka.');

            return self::FAILURE;
        }

        try {
            return $this->import($zip);
        } finally {
            $zip->close();
        }
    }

    private function import(ZipArchive $zip): int
    {
        $employees = Employee::query()->get(['id', 'simpeg_id'])->groupBy('simpeg_id');
        $candidates = [];
        $unmatched = 0;
        $ignored = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            if ($entry === false) {
                $unmatched++;

                continue;
            }

            $name = basename(str_replace('\\', '/', $entry['name']));
            if (! preg_match('/\.(?:jpe?g|png)$/iD', $name)) {
                if (! str_ends_with($entry['name'], '/')) {
                    $ignored++;
                }

                continue;
            }
            $stem = pathinfo($name, PATHINFO_FILENAME);
            preg_match_all('/(?<![\p{L}\d-])([0-9]{3}-[0-9]{3})(?![0-9]|-[0-9])/u', $stem, $matches);
            $ids = array_unique($matches[1] ?? []);
            if (count($ids) !== 1 || ! isset($employees[reset($ids)]) || $employees[reset($ids)]->count() !== 1) {
                $unmatched++;

                continue;
            }
            $simpegId = reset($ids);
            $candidates[$simpegId][$stem === $simpegId ? 0 : 1][] = $entry;
        }

        $matched = $ambiguous = $invalid = $saved = $writeFailures = 0;
        $disk = Storage::disk('local');
        foreach ($candidates as $simpegId => $tiers) {
            $choices = $tiers[0] ?? $tiers[1];
            $unique = array_unique(array_map(fn (array $entry): string => $entry['size'].':'.$entry['crc'], $choices));
            if (count($unique) !== 1) {
                $ambiguous++;

                continue;
            }
            $entry = $choices[0];
            $matched++;
            if (! $this->option('apply')) {
                continue;
            }
            $portrait = $this->thumbnail($zip, $entry);
            if ($portrait === null) {
                $invalid++;

                continue;
            }
            if ($disk->put(EmployeePhotos::path($employees[$simpegId]->first()->id), $portrait)) {
                $saved++;
            } else {
                $writeFailures++;
            }
        }

        $this->table(['Pegawai', 'Cocok unik', 'Disimpan', 'ID ambigu', 'File tanpa pasangan', 'Nonfoto', 'Foto tidak valid', 'Gagal simpan'], [
            [$employees->count(), $matched, $saved, $ambiguous, $unmatched, $ignored, $invalid, $writeFailures],
        ]);

        return $writeFailures ? self::FAILURE : self::SUCCESS;
    }

    /** @param array{index: int, size: int} $entry */
    private function thumbnail(ZipArchive $zip, array $entry): ?string
    {
        if ($entry['size'] < 1 || $entry['size'] > 10 * 1024 * 1024) {
            return null;
        }
        $bytes = $zip->getFromIndex($entry['index']);
        $dimensions = $bytes === false ? false : @getimagesizefromstring($bytes);
        if (! $dimensions || ! in_array($dimensions[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) || $dimensions[0] * $dimensions[1] > 20_000_000) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }
        $scale = min(1, 320 / max(imagesx($image), imagesy($image)));
        $width = max(1, (int) round(imagesx($image) * $scale));
        $height = max(1, (int) round(imagesy($image) * $scale));
        $thumbnail = imagecreatetruecolor($width, $height);
        imagefill($thumbnail, 0, 0, imagecolorallocate($thumbnail, 255, 255, 255));
        imagecopyresampled($thumbnail, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));
        if ($dimensions[2] === IMAGETYPE_JPEG) {
            $thumbnail = PhotoOrientation::apply($thumbnail, $bytes);
        }

        ob_start();
        $written = imagejpeg($thumbnail, null, 83);
        $buffer = ob_get_clean();

        return $written && is_string($buffer) ? $buffer : null;
    }
}
