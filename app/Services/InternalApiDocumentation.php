<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

class InternalApiDocumentation
{
    /** @return array{endpoints: list<array<string, mixed>>, schemas: array<string, mixed>} */
    public function documentation(): array
    {
        $spec = json_decode(file_get_contents(base_path('docs/openapi.json')), true, flags: JSON_THROW_ON_ERROR);
        $endpoints = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/') || str_starts_with($route->uri(), 'api/v1/reports/')) {
                continue;
            }
            $path = '/'.substr($route->uri(), strlen('api/v1/'));
            $paths = $path === '/attendance/{action}' ? ['/attendance/check-in', '/attendance/check-out'] : [$path];
            foreach ($paths as $path) {
                foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
                    $specPath = str_replace('/{index?}', '', $path);
                    $operation = $spec['paths'][$specPath][strtolower($method)] ?? [];
                    $supplement = $this->supplement($path, $method);
                    $operation = array_replace($operation, $supplement);
                    $parameters = $operation['parameters'] ?? [];
                    preg_match_all('/\{([^}?]+)(\?)?\}/', $path, $matches, PREG_SET_ORDER);
                    foreach ($matches as $match) {
                        if (! collect($parameters)->contains(fn (array $parameter): bool => ($parameter['in'] ?? '') === 'path' && $parameter['name'] === $match[1])) {
                            $parameters[] = ['name' => $match[1], 'in' => 'path', 'required' => empty($match[2]), 'schema' => ['type' => 'integer'], 'description' => empty($match[2]) ? 'ID data yang dapat diakses pegawai.' : 'Indeks lampiran tambahan (opsional).'];
                        }
                    }
                    $authenticated = in_array('auth:sanctum', $route->gatherMiddleware(), true);
                    $headers = ['Accept' => 'application/json'];
                    if ($authenticated) {
                        $headers['Authorization'] = 'Bearer TOKEN_LOGIN_PEGAWAI';
                    }
                    if (isset($operation['requestBody'])) {
                        $headers['Content-Type'] = implode(' atau ', array_keys($operation['requestBody']['content']));
                    }
                    if ($method === 'POST' && in_array($path, ['/attendance/check-in', '/attendance/check-out', '/requests', '/reimbursements', '/calendar/agenda'], true)) {
                        $headers['Idempotency-Key'] = 'UUID unik untuk satu transaksi; gunakan kembali ketika retry.';
                    }
                    $responses = $operation['responses'] ?? ['200' => ['description' => 'Berhasil. Data dikembalikan sesuai endpoint.']];
                    $responses += ['401' => ['description' => 'Token tidak valid atau kedaluwarsa.'], '403' => ['description' => 'Akun tidak aktif atau akses ditolak.'], '404' => ['description' => 'Data tidak ditemukan atau tidak dapat diakses.'], '422' => ['description' => 'Validasi atau aturan bisnis gagal.'], '429' => ['description' => 'Batas permintaan tercapai.']];
                    $endpoints[] = [
                        'id' => $method.' '.$path, 'method' => $method, 'path' => '/api/v1'.$path,
                        'group' => explode('/', trim($path, '/'))[0],
                        'summary' => $operation['summary'] ?? $method.' '.$path,
                        'description' => $operation['description'] ?? 'Endpoint aplikasi pegawai. Data mengikuti izin dan kepemilikan akun login.',
                        'authenticated' => $authenticated, 'headers' => $headers,
                        'limits' => array_values(array_filter($route->gatherMiddleware(), fn (string $middleware): bool => str_starts_with($middleware, 'throttle:'))),
                        'parameters' => $parameters, 'requestBody' => $operation['requestBody'] ?? null, 'responses' => $responses,
                    ];
                }
            }
        }
        usort($endpoints, fn (array $left, array $right): int => [$left['group'], $left['path'], $left['method']] <=> [$right['group'], $right['path'], $right['method']]);

        $dates = $this->firstSeenDates(array_column($endpoints, 'id'));
        $days = (int) app(ApplicationSettings::class)->values()['internal_api_new_days'];
        $now = CarbonImmutable::now('Asia/Jakarta');
        foreach ($endpoints as &$endpoint) {
            $introduced = $dates[$endpoint['id']] ?? null;
            $expires = $introduced !== null ? CarbonImmutable::parse($introduced)->addDays($days) : null;
            $endpoint['introduced_at'] = $introduced;
            $endpoint['new_until'] = $days > 0 ? $expires?->toIso8601String() : null;
            $endpoint['is_new'] = $days > 0 && $introduced !== null && $now->greaterThanOrEqualTo(CarbonImmutable::parse($introduced)) && $now->lessThan($expires);
        }
        unset($endpoint);

        return ['endpoints' => $endpoints, 'newDays' => $days, 'schemas' => $spec['components']['schemas'] ?? []];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string|null>
     */
    private function firstSeenDates(array $ids): array
    {
        $key = 'internal_api_endpoint_dates';
        $stored = DB::table('application_settings')->where('key', $key)->value('value');
        $dates = $stored !== null ? json_decode($stored, true, flags: JSON_THROW_ON_ERROR) : array_fill_keys(config('internal-api.existing_endpoints', []), null);
        if ($stored !== null && array_diff($ids, array_keys($dates)) === []) {
            return $dates;
        }

        return DB::transaction(function () use ($ids, $key, $dates): array {
            DB::table('application_settings')->insertOrIgnore(['key' => $key, 'value' => json_encode($dates, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
            $stored = DB::table('application_settings')->where('key', $key)->lockForUpdate()->value('value');
            $dates = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
            $newIds = array_diff($ids, array_keys($dates));
            foreach ($newIds as $id) {
                $dates[$id] = CarbonImmutable::now('Asia/Jakarta')->toIso8601String();
            }
            if ($newIds !== []) {
                DB::table('application_settings')->where('key', $key)->update(['value' => json_encode($dates, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            }

            return $dates;
        });
    }

    /** @return array<string, mixed> */
    private function supplement(string $path, string $method): array
    {
        $details = [
            '/notifications' => ['Inbox notifikasi', 'Notifikasi milik akun login mencakup pengumuman, dokumen, status pengajuan, absensi, keamanan akun, saldo cuti dan slip gaji. Respons tetap memakai pagination; setiap item menambahkan event_type, subject_type dan subject_id. APNs iOS membawa notification_id dan event_type; buka inbox dengan token login untuk detail. Untuk subject_type announcement, title dan body berisi judul serta isi pengumuman sesuai akses kantor terkini; notifikasi pengumuman yang dihapus atau di luar cakupan akses disaring sebelum pagination sehingga tidak ditampilkan dan tidak dihitung dalam total. Push tidak memuat isi sensitif. Timestamp inbox (created_at, updated_at, read_at) memakai ISO 8601 dengan offset UTC +00:00; aplikasi mengonversinya ke Asia/Jakarta (WIB). Nilai waktu nullable tetap null.'],
            '/devices/push-token' => [$method === 'POST' ? 'Daftarkan token APNs / FCM' : 'Cabut token push', 'Gunakan token login pegawai dan device_id perangkat aktif milik akun. iOS memakai provider apns (default), token hex dan environment development/production. Android memakai provider fcm, token FCM asli (huruf besar/kecil dipertahankan), tanpa environment. POST merotasi token; DELETE mencabut binding sesi ini meskipun provider nonaktif. PWA tidak memanggil endpoint ini. FCM dikirim lewat antrean push yang sama; kredensial service account hanya berada di server.'],
            '/android/latest' => ['Rilis Android terbaru', 'Informasi pembaruan APK terbaru. Endpoint publik.'],
            '/android/releases/{release}/download' => ['Unduh APK', 'Mengunduh berkas APK rilis yang tersedia. Respons berupa berkas APK.'],
            '/support/contacts' => ['Kontak bantuan', 'Daftar kontak layanan bantuan yang diatur admin.'],
            '/me' => ['Profil pegawai', 'Profil akun login dan pengaturan profile_illustration_enabled (boolean) untuk ilustrasi header PWA/APK. Nilai true menampilkan ilustrasi; false memakai header polos.'],
            '/auth/login' => ['Login pegawai / SSO', 'Kirim login, password, dan identitas perangkat. Jika SSO diaktifkan, backend memverifikasi ID pegawai SIMPEG dan password ke SSO; konfigurasi SSO berada di backend. Jika SSO nonaktif, backend memakai kredensial lokal. Respons berisi token Bearer, kedaluwarsa, onboarding, dan profil bila device dikirim.'],
            '/auth/password/forgot' => ['Kirim OTP pemulihan SSO', 'Kirim email akun. Respons recovery_id dipakai pada langkah resend, verify, dan reset; sesi pemulihan berlaku 10 menit.'],
            '/auth/password/resend' => ['Kirim ulang OTP', 'Gunakan recovery_id pada tahap OTP. Pengiriman email dibatasi satu kali per menit.'],
            '/auth/password/verify' => ['Verifikasi OTP', 'Kirim recovery_id dan otp_code enam digit. Maksimal 5 percobaan; setelah berhasil lanjut ke reset.'],
            '/auth/password/reset' => ['Reset password SSO', 'Gunakan recovery_id yang sudah diverifikasi; password dan password_confirmation harus sama, 12-128 karakter.'],
            '/me/photo' => ['Ubah foto profil', 'Upload attachment JPG/PNG maksimal 5 MB, sisi gambar 64-4096 piksel.'],
            '/me/photo/{employee}' => ['Foto profil sendiri', 'Mengambil foto milik pegawai login. Query size=avatar untuk thumbnail; respons berkas gambar.'],
            '/directory/employees' => ['Direktori pegawai', 'Daftar pegawai dengan pagination dan filter direktori.'],
            '/directory/filters' => ['Filter direktori', 'Pilihan cabang, kantor, unit kerja dan jabatan yang tersedia.'],
            '/directory/absent-today' => ['Pegawai tidak hadir hari ini', 'Ringkasan pegawai tidak hadir hari ini untuk direktori.'],
            '/directory/employees/{employee}' => ['Detail pegawai', 'Detail pegawai aktif yang dapat dilihat melalui direktori.'],
            '/directory/employees/{employee}/photo' => ['Foto direktori', 'Berkas foto pegawai direktori. Query size=avatar untuk thumbnail.'],
            '/attendance/location-failures' => ['Catat kegagalan lokasi', 'Mencatat kegagalan lokasi pada perangkat aktif milik pegawai; respons 204 tanpa body.'],
            '/attendance/period' => ['Periode riwayat kehadiran', 'Menentukan periode rekap berdasarkan period_month dan cutoff aplikasi.'],
            '/attendance/summary' => ['Ringkasan kehadiran', 'Ringkasan from sampai to, maksimal 31 hari inklusif. include_dates=1 menyertakan detail tanggal.'],
            '/attendance/history/{session}/evidence' => ['Bukti sesi kehadiran', 'Bukti transaksi sesi milik pegawai login, mengikuti jam efektif dan sumber kehadiran.'],
            '/attendance/transactions/{event}/photo' => ['Foto transaksi absensi', 'Mengambil berkas JPEG transaksi milik pegawai login.'],
            '/home/banners' => ['Banner beranda', 'Daftar banner aktif dan pengaturan tampil/sembunyikan untuk beranda PWA dan APK.'],
            '/calendar/people' => ['Kalender pegawai', 'Ulang tahun dan cuti pegawai aktif pada bulan YYYY-MM.'],
            '/calendar/agenda' => [$method === 'GET' ? 'Daftar agenda pribadi' : 'Tambah agenda pribadi', 'Agenda milik pegawai login. GET memakai month; POST membuat agenda dan memerlukan Idempotency-Key.'],
            '/calendar/agenda/{entry}' => [$method === 'DELETE' ? 'Hapus agenda pribadi' : 'Ubah agenda pribadi', 'Hanya agenda milik pegawai login yang dapat diubah atau dihapus; respons 204 tanpa body.'],
        ];
        $detail = $details[$path] ?? null;
        $result = $detail ? ['summary' => $detail[0], 'description' => $detail[1]] : [];
        $query = match ($path) {
            '/directory/employees' => ['q' => 'Pencarian nama, maksimal 100 karakter.', 'branch_id' => 'ID cabang.', 'office_id' => 'ID kantor.', 'work_unit' => 'Unit kerja.', 'position' => 'Jabatan.', 'page' => 'Halaman daftar.'],
            '/attendance/period' => ['period_month' => 'Opsional YYYY-MM.'],
            '/attendance/summary' => ['from' => 'Wajib YYYY-MM-DD.', 'to' => 'Wajib YYYY-MM-DD, setelah atau sama dengan from.', 'include_dates' => 'Opsional boolean.'],
            '/calendar/people', '/calendar/agenda' => $method === 'GET' ? ['month' => 'Wajib YYYY-MM.'] : [],
            '/me/photo/{employee}', '/directory/employees/{employee}/photo' => ['size' => 'Opsional avatar untuk thumbnail.'],
            default => [],
        };
        if ($query !== []) {
            $result['parameters'] = [];
            foreach ($query as $name => $description) {
                $result['parameters'][] = ['name' => $name, 'in' => 'query', 'required' => str_starts_with($description, 'Wajib'), 'schema' => ['type' => in_array($name, ['branch_id', 'office_id', 'page'], true) ? 'integer' : 'string'], 'description' => $description];
            }
        }
        $fields = match ($path) {
            '/devices/push-token' => $method === 'POST' ? ['device_id' => 'ID perangkat iOS/Android aktif, maksimal 100 karakter.', 'token' => 'Token APNs hex 64-1024 karakter atau FCM 32-4096 karakter; bukan token login.', 'environment' => 'Wajib untuk APNs: development/production. Jangan dikirim untuk FCM.', 'provider' => 'Opsional: apns (default, iOS) atau fcm (Android).'] : ['device_id' => 'ID perangkat milik sesi login.'],
            '/auth/login' => ['login' => 'ID pegawai SIMPEG saat SSO aktif; NIP untuk login lokal. Email tetap didukung untuk login lokal.', 'password' => 'Password akun, maksimal 128 karakter.'],
            '/auth/password/forgot' => ['email' => 'Email akun SSO, maksimal 254 karakter.'],
            '/auth/password/resend' => ['recovery_id' => 'ID pemulihan 64 karakter alfanumerik.'],
            '/auth/password/verify' => ['recovery_id' => 'ID pemulihan.', 'otp_code' => 'Enam digit OTP.'],
            '/auth/password/reset' => ['recovery_id' => 'ID pemulihan.', 'password' => 'Password baru 12-128 karakter.', 'password_confirmation' => 'Ulangi password baru.'],
            '/me/photo' => ['attachment' => 'Berkas JPG/PNG maksimal 5 MB.'],
            '/attendance/location-failures' => ['action' => 'check-in atau check-out.', 'code' => 'Kode kegagalan lokasi perangkat yang dikenali backend.', 'device_id' => 'ID perangkat aktif.'],
            '/calendar/agenda', '/calendar/agenda/{entry}' => in_array($method, ['POST', 'PUT'], true) ? ['title' => 'Judul maksimal 120 karakter.', 'agenda_date' => 'Tanggal YYYY-MM-DD.'] : [],
            default => [],
        };
        if ($fields !== []) {
            $properties = [];
            $required = array_keys($fields);
            foreach ($fields as $name => $description) {
                $properties[$name] = ['type' => 'string', 'description' => $description];
            }
            if ($path === '/auth/login') {
                $properties += ['email' => ['type' => 'string', 'format' => 'email', 'description' => 'Alternatif login lokal; login wajib jika email tidak dikirim.'], 'device_name' => ['type' => 'string', 'maxLength' => 100], 'device' => ['type' => 'object', 'required' => ['device_id', 'name', 'platform'], 'properties' => ['device_id' => ['type' => 'string', 'maxLength' => 100], 'name' => ['type' => 'string', 'maxLength' => 100], 'platform' => ['type' => 'string', 'enum' => ['ios', 'android', 'web']]]]];
            }
            if (str_starts_with($path, '/calendar/agenda')) {
                $properties += ['start_time' => ['type' => 'string', 'description' => 'Opsional HH:mm; wajib jika end_time diisi.'], 'end_time' => ['type' => 'string', 'description' => 'Opsional HH:mm setelah start_time; wajib jika start_time diisi.'], 'notes' => ['type' => 'string', 'description' => 'Opsional, maksimal 1000 karakter.']];
            }
            if ($path === '/attendance/location-failures') {
                $properties += ['latitude' => ['type' => 'number', 'minimum' => -90, 'maximum' => 90], 'longitude' => ['type' => 'number', 'minimum' => -180, 'maximum' => 180], 'accuracy_m' => ['type' => 'number', 'minimum' => 0]];
            }
            if ($path === '/devices/push-token') {
                $properties['device_id']['maxLength'] = 100;
                if ($method === 'POST') {
                    $required = array_values(array_diff($required, ['environment', 'provider']));
                    $properties['token'] += ['minLength' => 32, 'maxLength' => 4096];
                    $properties['provider']['enum'] = ['apns', 'fcm'];
                    $properties['environment']['enum'] = ['development', 'production'];
                }
            }
            $media = $path === '/me/photo' ? 'multipart/form-data' : 'application/json';
            if ($path === '/me/photo') {
                $properties['attachment']['format'] = 'binary';
            }
            $result['requestBody'] = ['required' => true, 'content' => [$media => ['schema' => ['type' => 'object', 'required' => $path === '/auth/login' ? ['password'] : $required, 'properties' => $properties]]]];
        }
        $success = match (true) {
            $path === '/devices/push-token' => $method === 'DELETE' ? ['204' => ['description' => 'Binding dicabut, tanpa body.']] : ['200' => ['description' => 'Token terdaftar. Body: {data: {registered: true}}.'], '503' => ['description' => 'Provider push yang diminta belum diaktifkan.']],
            $path === '/calendar/agenda' && $method === 'POST' => ['201' => ['description' => 'Agenda dibuat. Body data berisi id, title, agenda_date, start_time, end_time, notes.']],
            $path === '/calendar/agenda/{entry}', $path === '/attendance/location-failures', $path === '/me/password' => ['204' => ['description' => 'Berhasil, tanpa body.']],
            str_starts_with($path, '/auth/password/') => ['200' => ['description' => $path === '/auth/password/forgot' ? 'Body {recovery_id: string}.' : 'Body {ok: true}.']],
            default => [],
        };
        if ($success !== []) {
            $result['responses'] = $success;
        }

        return $result;
    }
}
