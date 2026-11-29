<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;
use UnexpectedValueException;

class NationalHolidayService
{
    public function sync(int $year, bool $force = false): bool
    {
        abort_unless($year >= 2020 && $year <= 2100, 422);

        return Cache::lock('holiday-sync-'.$year, 60)->get(function () use ($year, $force): bool {
            $state = DB::table('holiday_syncs')->where('year', $year)->first();
            if (! $force && $state?->last_attempt_at && now()->diffInMinutes($state->last_attempt_at, true) < 60) {
                return $state->status === 'success';
            }
            if (! $force && $state?->last_success_at && now()->diffInHours($state->last_success_at, true) < 24) {
                return true;
            }
            $verified = json_decode(file_get_contents(database_path('seeders/data/national-holidays-verified.json')), true)[$year] ?? null;
            $sources = config('hadir.holiday_sources');
            if ($verified) {
                $sources = ['Kemenko PMK (SKB)' => $verified['url'], ...$sources, 'SKB terverifikasi (cadangan)' => null];
            }
            foreach ($sources as $provider => $url) {
                try {
                    if ($url === null) {
                        $payload = $verified['holidays'];
                    } else {
                        $response = Http::connectTimeout(3)->timeout(7)->get(str_replace('{year}', (string) $year, $url))->throw();
                        $payload = $provider === 'Kemenko PMK (SKB)' ? $this->officialPayload($response->body(), $year) : $response->json();
                    }
                    if (! is_array($payload) || ! array_is_list($payload)) {
                        throw new UnexpectedValueException('Format API tidak sesuai.');
                    }
                    $rows = [];
                    foreach ($payload as $item) {
                        if (isset($item['is_national_holiday']) && $item['is_national_holiday'] !== true) {
                            continue;
                        }
                        $date = $item['holiday_date'] ?? $item['date'] ?? null;
                        $name = $item['holiday_name'] ?? $item['description'] ?? null;
                        if (is_string($name) && preg_match('/cuti bersama/i', $name)) {
                            continue;
                        }
                        Validator::make(['date' => $date, 'name' => $name], ['date' => 'required|date_format:Y-m-d|after_or_equal:'.$year.'-01-01|before_or_equal:'.$year.'-12-31', 'name' => 'required|string|max:255'])->validate();
                        $rows[$date] = isset($rows[$date]) ? $rows[$date].' / '.$name : $name;
                    }
                    if (count($rows) < 10) {
                        throw new UnexpectedValueException('Data tahunan belum lengkap.');
                    }
                    if ($verified && $url !== null && $provider !== 'Kemenko PMK (SKB)') {
                        $expected = array_column($verified['holidays'], 'date');
                        if (array_diff($expected, array_keys($rows)) || array_diff(array_keys($rows), $expected)) {
                            throw new UnexpectedValueException('Tanggal API berbeda dari SKB terverifikasi.');
                        }
                    }
                    DB::transaction(function () use ($rows, $provider, $year) {
                        foreach ($rows as $date => $name) {
                            $existing = DB::table('holidays')->where('date', $date)->first();
                            if ($existing && $existing->source === null) {
                                continue;
                            }
                            DB::table('holidays')->updateOrInsert(['date' => $date], ['name' => $name, 'source' => 'national-api', 'updated_at' => now(), 'created_at' => $existing?->created_at ?? now()]);
                        }
                        DB::table('holidays')->where('source', 'national-api')->whereBetween('date', [$year.'-01-01', $year.'-12-31'])->whereNotIn('date', array_keys($rows))->delete();
                        DB::table('holiday_syncs')->updateOrInsert(['year' => $year], ['status' => 'success', 'provider' => $provider, 'last_attempt_at' => now(), 'last_success_at' => now(), 'error' => null, 'created_at' => now(), 'updated_at' => now()]);
                    });

                    return true;
                } catch (Throwable $exception) {
                    if (! $exception instanceof ConnectionException && ! $exception instanceof RequestException && ! $exception instanceof ValidationException && ! $exception instanceof UnexpectedValueException) {
                        throw $exception;
                    }
                }
            }
            DB::table('holiday_syncs')->updateOrInsert(['year' => $year], ['status' => 'failed', 'last_attempt_at' => now(), 'error' => 'API belum dapat dihubungi atau data tahun ini belum lengkap. Data tersimpan tetap digunakan.', 'created_at' => now(), 'updated_at' => now()]);

            return false;
        }) ?? false;
    }

    private function officialPayload(string $html, int $year): array
    {
        $plain = html_entity_decode(strip_tags(preg_replace('~<br\s*/?>|</p>|</li>~i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $parts = preg_split('/Hari\s+Libur\s+Nasional\s+Tahun\s+'.$year.'\s*:/iu', $plain);
        $section = preg_split('/Cuti\s+Bersama\s+Tahun\s+'.$year.'\s*:/iu', $parts[1] ?? '')[0];
        $months = array_flip(['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember']);
        preg_match_all('/(?:^|\n)\s*-\s*(\d{1,2})(?:\s*[\x{2013}-]\s*(\d{1,2}))?\s+(\w+)\s*\([^\n)]+\):\s*([^\n]+)/u', $section, $matches, PREG_SET_ORDER);
        $rows = [];
        foreach ($matches as $match) {
            $month = $months[$match[3]] ?? 0;
            $end = (int) ($match[2] ?: $match[1]);
            if (! $month || $end < (int) $match[1] || $end > 31) {
                throw new UnexpectedValueException('Format tanggal sumber resmi berubah.');
            }
            for ($day = (int) $match[1]; $day <= $end; $day++) {
                $rows[] = ['date' => sprintf('%d-%02d-%02d', $year, $month, $day), 'description' => trim($match[4])];
            }
        }
        if (preg_match('/Tetapkan\s+(\d+)\s+Hari\s+Libur\s+Nasional/iu', $plain, $declared) && count($rows) !== (int) $declared[1]) {
            throw new UnexpectedValueException('Daftar sumber resmi belum terbaca lengkap.');
        }

        return $rows;
    }
}
