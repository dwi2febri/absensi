<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;
use Throwable;

class SimpegService
{
    public const LIVE_DRIVER = 'api-live';

    public const LIVE_INTERVAL_SECONDS = 15;

    private const INCOMPLETE_ACTIVE_ROSTER = 'Daftar aktif SIMPEG tampak tidak lengkap. Status pegawai belum diubah.';

    private const BIRTH_DATE_FIELDS = ['birth_date', 'date_of_birth', 'tanggal_lahir', 'tgl_lahir', 'tgl_lhr', 'dob'];

    private const PROFILE_FIELDS = [
        'email' => 'email',
        'phone' => 'phone',
        'gender' => 'gender',
        'jabatan' => 'position',
        'work_unit' => 'work_unit',
        'job_level' => 'job_level',
        'job_group' => 'job_group',
    ];

    private const API_PROFILE_FIELDS = [
        'email' => 'email',
        'telp' => 'phone',
        'job_position' => 'jabatan',
        'unit_kerja' => 'work_unit',
        'level' => 'job_level',
        'group_jabatan' => 'job_group',
    ];

    public function driver(): string
    {
        $stored = DB::table('application_settings')->where('key', 'simpeg_source')->value('value');

        return $stored === null ? config('hadir.simpeg_driver') : json_decode($stored, true, flags: JSON_THROW_ON_ERROR)['driver'];
    }

    public function availableSources(): array
    {
        $apiConfigured = parse_url((string) config('hadir.simpeg_api.url'), PHP_URL_SCHEME) === 'https'
            && filled(config('hadir.simpeg_api.app')) && filled(config('hadir.simpeg_api.token'));

        return [
            'mysql' => filled(config('hadir.simpeg_db.database')) && filled(config('hadir.simpeg_db.username')),
            'api' => $apiConfigured,
            self::LIVE_DRIVER => $apiConfigured,
        ];
    }

    public function saveDriver(User $actor, string $driver): void
    {
        DB::transaction(function () use ($actor, $driver): void {
            DB::table('application_settings')->upsert([
                ['key' => 'simpeg_source', 'value' => json_encode(['driver' => $driver], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()],
            ], ['key'], ['value', 'updated_at']);
            Access::audit($actor, 'simpeg.source.update', 'simpeg_source', ['driver' => $driver]);
        });
    }

    public function sync(bool $scheduled = false): ?int
    {
        if ($scheduled && $this->driver() === self::LIVE_DRIVER) {
            return null;
        }

        return Cache::lock('hadir:simpeg-sync', 1800)->block(3, function () use ($scheduled): ?int {
            $driver = $this->driver();

            return $scheduled && $driver === self::LIVE_DRIVER ? null : $this->runSync($driver, $this->status());
        });
    }

    public function refreshLive(): void
    {
        Cache::lock('hadir:simpeg-sync', 1800)->get(function (): void {
            if ($this->driver() !== self::LIVE_DRIVER) {
                return;
            }

            $status = $this->status();
            $lastAttempt = $status['started_at'];
            $interval = $status['state'] === 'failed' ? 60 : self::LIVE_INTERVAL_SECONDS;
            if ($status['driver'] === self::LIVE_DRIVER && $lastAttempt && CarbonImmutable::parse($lastAttempt)->addSeconds($interval)->isFuture()) {
                return;
            }

            rescue(fn () => $this->runSync(self::LIVE_DRIVER, $status), report: false);
        });
    }

    private function runSync(string $driver, array $status): int
    {
        $status = array_replace($status, [
            'driver' => $driver, 'state' => 'running', 'started_at' => now()->toIso8601String(),
            'finished_at' => null, 'failure' => null,
        ]);
        $this->saveStatus($status);

        try {
            $count = $this->synchronize($driver === self::LIVE_DRIVER ? 'api' : $driver);
            $this->saveStatus(array_replace($status, [
                'state' => 'success', 'finished_at' => now()->toIso8601String(),
                'last_success_at' => now()->toIso8601String(), 'count' => $count,
            ]));

            return $count;
        } catch (Throwable $exception) {
            $failure = self::failureMessage($exception);
            $this->saveStatus(array_replace($status, ['state' => 'failed', 'finished_at' => now()->toIso8601String(), 'failure' => $failure]));
            Log::warning('Sinkronisasi SIMPEG gagal.', ['exception_type' => $exception::class, 'failure' => $failure]);

            throw $exception;
        }
    }

    /** @return array{driver: ?string, state: string, started_at: ?string, finished_at: ?string, last_success_at: ?string, count: int, failure: ?string} */
    public function status(): array
    {
        $value = DB::table('application_settings')->where('key', 'simpeg_sync_status')->value('value');

        return array_replace([
            'driver' => null, 'state' => 'waiting', 'started_at' => null, 'finished_at' => null,
            'last_success_at' => null, 'count' => 0, 'failure' => null,
        ], $value ? json_decode($value, true, 512, JSON_THROW_ON_ERROR) : []);
    }

    /** @param array{driver: ?string, state: string, started_at: ?string, finished_at: ?string, last_success_at: ?string, count: int, failure: ?string} $status */
    private function saveStatus(array $status): void
    {
        DB::table('application_settings')->upsert([
            ['key' => 'simpeg_sync_status', 'value' => json_encode($status, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()],
        ], ['key'], ['value', 'updated_at']);
    }

    public static function failureMessage(Throwable $exception): string
    {
        return match (true) {
            $exception instanceof LockTimeoutException => 'Sinkronisasi lain sedang berjalan.',
            $exception instanceof ConnectionException => 'Server SEMAR tidak bisa terhubung ke API SIMPEG atau koneksi kehabisan waktu.',
            $exception instanceof RequestException => 'API SIMPEG mengembalikan HTTP '.$exception->response->status().'. Periksa URL dan kredensial API.',
            $exception instanceof ValidationException => collect(array_keys($exception->errors()))->contains(fn (string $key) => str_ends_with($key, '.kode_kantor_detail'))
                ? 'Ada kode kantor SIMPEG yang tidak valid atau belum terdaftar di SEMAR.'
                : 'Format daftar pegawai SIMPEG tidak valid. Periksa struktur respons, ID pegawai ganda, atau daftar kosong.',
            $exception instanceof QueryException => 'Gagal menyimpan data ke database SEMAR. Periksa migrasi dan konflik ID pegawai.',
            $exception instanceof PDOException => 'Koneksi atau kueri database MySQL SIMPEG gagal.',
            $exception instanceof RuntimeException && $exception->getMessage() === self::INCOMPLETE_ACTIVE_ROSTER => self::INCOMPLETE_ACTIVE_ROSTER,
            default => 'Sumber SIMPEG tidak siap atau responsnya tidak sesuai. Periksa konfigurasi dan log server.',
        };
    }

    private function synchronize(string $driver): int
    {
        if ($driver === 'mysql') {
            $response = ['data' => app(ReadOnlySimpegSource::class)->fetch()];
        } elseif ($driver === 'api') {
            $response = ['data' => $this->fetchActiveRoster()];
        } elseif ($driver === 'http') {
            if (! config('hadir.simpeg_url') || ! config('hadir.simpeg_token')) {
                throw new RuntimeException('Isi SIMPEG_URL dan SIMPEG_TOKEN.');
            }
            $response = Http::withToken(config('hadir.simpeg_token'))->acceptJson()->timeout(30)->get(config('hadir.simpeg_url'))->throw()->json();
        } else {
            throw new RuntimeException('Sumber SIMPEG tidak dikenal.');
        }
        if (is_array($response['data'] ?? null)) {
            $response['data'] = array_map(function (mixed $row): mixed {
                if (! is_array($row)) {
                    return $row;
                }
                foreach (['gender', 'jenis_kelamin', 'jk', 'sex'] as $genderField) {
                    if (array_key_exists($genderField, $row)) {
                        $value = is_string($row[$genderField]) ? mb_strtolower(trim($row[$genderField])) : '';
                        $row['gender'] = match ($value) {
                            'l', 'laki-laki', 'laki laki', 'male', 'm', 'pria' => 'male',
                            'p', 'perempuan', 'female', 'f', 'wanita' => 'female',
                            default => null,
                        };
                        break;
                    }
                }
                foreach (self::BIRTH_DATE_FIELDS as $key) {
                    if (array_key_exists($key, $row)) {
                        $row['birth_date'] = $row[$key];

                        break;
                    }
                }

                foreach (['email', 'phone'] as $field) {
                    if (! array_key_exists($field, $row)) {
                        continue;
                    }
                    $value = $row[$field];
                    if ($value === null || (is_string($value) && trim($value) === '')) {
                        $row[$field] = null;

                        continue;
                    }
                    $normalized = $field === 'email' ? $this->email($value) : $this->phone($value);
                    if ($normalized === null) {
                        unset($row[$field]);
                    } else {
                        $row[$field] = $normalized;
                    }
                }

                return $row;
            }, $response['data']);
        }
        $data = Validator::make($response ?? [], [
            'data' => 'required|array|min:1', 'data.*.id' => 'required|string|max:100|distinct', 'data.*.nip' => 'required|string|max:100|distinct',
            'data.*.gender' => 'nullable|in:male,female', 'data.*.nama' => 'required|string|max:255', 'data.*.email' => 'nullable|email|max:255', 'data.*.phone' => 'nullable|string|max:32', 'data.*.jabatan' => 'nullable|string|max:255',
            'data.*.kode_kantor_detail' => $driver === 'api' ? 'required|string' : 'required|string|exists:offices,code', 'data.*.aktif' => 'required|boolean',
            'data.*.work_unit' => 'nullable|string|max:255', 'data.*.job_level' => 'nullable|string|max:255', 'data.*.job_group' => 'nullable|string|max:255', 'data.*.birth_date' => 'nullable',
        ])->validate()['data'];

        return DB::transaction(function () use ($data, $driver): int {
            $officeIdsByCode = Office::whereIn('code', array_values(array_unique(array_column($data, 'kode_kantor_detail'))))
                ->pluck('id', 'code');
            $employeeIds = [];
            foreach ($data as $index => $row) {
                $employee = Employee::where($driver === 'api' ? 'nip' : 'simpeg_id', $driver === 'api' ? $row['nip'] : $row['id'])->lockForUpdate()->first();
                if ($driver === 'mysql' && ! $employee) {
                    $employee = Employee::where('nip', $row['nip'])->where('simpeg_id', 'api:'.$row['nip'])->lockForUpdate()->first();
                }
                $oldOffice = $employee?->office_id;
                $officeId = $officeIdsByCode->get($row['kode_kantor_detail']) ?? ($driver === 'api' ? $oldOffice : null);
                if ($officeId === null) {
                    throw ValidationException::withMessages(['data.'.$index.'.kode_kantor_detail' => 'Kode kantor belum terdaftar.']);
                }
                $employee ??= new Employee;
                $employee->fill([
                    'simpeg_id' => $driver === 'api' ? ($employee->simpeg_id ?? $row['id']) : $row['id'],
                    'nip' => $row['nip'],
                    'name' => $row['nama'],
                    'office_id' => $officeId,
                    'active' => $row['aktif'],
                    'synced_at' => now(),
                ]);
                foreach (self::PROFILE_FIELDS as $source => $field) {
                    if (array_key_exists($source, $row)) {
                        $employee->{$field} = is_string($row[$source]) ? trim($row[$source]) : $row[$source];
                    }
                }
                if (array_key_exists('birth_date', $row)) {
                    $birthDate = $row['birth_date'];
                    $birthday = $this->birthdayMonthDay($birthDate);
                    if ($birthday !== null || $birthDate === null || (is_string($birthDate) && trim($birthDate) === '')) {
                        $employee->birthday_month_day = $birthday;
                    }
                }
                $employee->save();
                $employeeIds[] = $employee->id;
                if ($oldOffice !== $officeId) {
                    DB::table('employee_assignments')->where('employee_id', $employee->id)->whereNull('valid_until')->update(['valid_until' => today('Asia/Jakarta')->toDateString(), 'updated_at' => now()]);
                    DB::table('employee_assignments')->insert(['employee_id' => $employee->id, 'office_id' => $officeId, 'valid_from' => today('Asia/Jakarta')->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
                }
                if ($employee->active && ! $employee->user_id) {
                    app(EmployeeAccountService::class)->provision($employee);
                    $employee->refresh();
                }
                if (! $row['aktif'] && $employee->user_id) {
                    DB::table('users')->where('id', $employee->user_id)->update(['active' => false]);
                    DB::table('personal_access_tokens')->where('tokenable_id', $employee->user_id)->where('tokenable_type', User::class)->delete();
                    DB::table('sessions')->where('user_id', $employee->user_id)->delete();
                }
            }

            if (in_array($driver, ['mysql', 'api'], true)) {
                $this->deactivateMissingEmployees($employeeIds, $driver === 'api');
            }
            app(AnnualLeaveService::class)->initializeYear((int) now('Asia/Jakarta')->format('Y'), $employeeIds);

            return count($data);
        });
    }

    private function fetchActiveRoster(): array
    {
        if (! $this->availableSources()['api']) {
            throw new RuntimeException('Konfigurasi API SIMPEG belum lengkap.');
        }
        $config = config('hadir.simpeg_api');
        $response = Http::acceptJson()->withHeaders(['App' => $config['app'], 'X-App-Token' => $config['token']])
            ->withoutRedirecting()->connectTimeout(5)->timeout(30)->get($config['url'])->throw();
        if (! $response->ok() || ! in_array($response->json('status'), [200, '200'], true)) {
            throw new RuntimeException('API SIMPEG gagal mengembalikan daftar pegawai.');
        }
        $data = Validator::make($response->json(), [
            'data' => 'required|array|list|min:1|max:10000',
            'data.*.employee_id' => 'required|string|max:96',
            'data.*.full_name' => 'required|string|max:255',
            'data.*.kode_kantor_detail' => ['required', 'string', 'regex:/^\d{1,6}$/D'],
            'data.*.email' => 'nullable',
            'data.*.telp' => 'nullable',
            'data.*.gender' => 'nullable', 'data.*.jenis_kelamin' => 'nullable', 'data.*.jk' => 'nullable', 'data.*.sex' => 'nullable',
            'data.*.job_position' => 'nullable|string|max:255',
            'data.*.unit_kerja' => 'nullable|string|max:255',
            'data.*.level' => 'nullable|string|max:255',
            'data.*.group_jabatan' => 'nullable|string|max:255',
            'data.*.birth_date' => 'nullable', 'data.*.date_of_birth' => 'nullable', 'data.*.tanggal_lahir' => 'nullable',
            'data.*.tgl_lahir' => 'nullable', 'data.*.tgl_lhr' => 'nullable', 'data.*.dob' => 'nullable',
        ])->validate()['data'];

        $total = $response->json('meta.total', $response->json('total'));
        if (($total !== null && (! is_numeric($total) || (int) $total !== count($data)))
            || (int) $response->json('meta.last_page', $response->json('last_page')) > 1
            || ! empty($response->json('links.next')) || ! empty($response->json('next_page_url'))) {
            throw new RuntimeException(self::INCOMPLETE_ACTIVE_ROSTER);
        }

        return array_map(function (array $row): array {
            $profile = [
                'id' => 'api:'.trim($row['employee_id']), 'nip' => trim($row['employee_id']), 'nama' => trim($row['full_name']),
                'kode_kantor_detail' => str_pad($row['kode_kantor_detail'], 6, '0', STR_PAD_LEFT), 'aktif' => true,
                ...array_intersect_key($row, array_flip([...self::BIRTH_DATE_FIELDS, 'gender', 'jenis_kelamin', 'jk', 'sex'])),
            ];
            foreach (self::API_PROFILE_FIELDS as $source => $field) {
                if (array_key_exists($source, $row)) {
                    $profile[$field] = $row[$source];
                }
            }

            return $profile;
        }, $data);
    }

    private function birthdayMonthDay(mixed $value): ?int
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:$|[T ])/D', $value, $matches)) {
            [, $year, $month, $day] = $matches;
        } elseif (preg_match('/^(\d{1,2})[\/-](\d{1,2})[\/-](\d{4})$/D', $value, $matches)) {
            [, $day, $month, $year] = $matches;
        } else {
            return null;
        }

        return checkdate((int) $month, (int) $day, (int) $year) ? (int) $month * 100 + (int) $day : null;
    }

    private function email(mixed $value): ?string
    {
        return is_string($value) && strlen(trim($value)) <= 255 && filter_var(trim($value), FILTER_VALIDATE_EMAIL) ? trim($value) : null;
    }

    private function phone(mixed $value): ?string
    {
        $phone = is_string($value) || is_int($value) ? preg_replace('/[\s().-]/', '', trim((string) $value)) : '';

        return preg_match('/^\+?\d{5,25}$/D', $phone) ? $phone : null;
    }

    /** @param list<int> $employeeIds */
    private function deactivateMissingEmployees(array $employeeIds, bool $checkForPartialRoster): void
    {
        $missing = Employee::query()->where('active', true)->whereNotNull('synced_at')
            ->whereIntegerNotInRaw('id', $employeeIds)->lockForUpdate()->get(['id', 'user_id']);
        if ($missing->isEmpty()) {
            return;
        }
        if ($checkForPartialRoster && $missing->count() > max(1, intdiv(count($employeeIds) + $missing->count(), 5))) {
            throw new RuntimeException(self::INCOMPLETE_ACTIVE_ROSTER);
        }

        Employee::whereKey($missing->modelKeys())->update(['active' => false]);
        $employeeAccounts = User::whereIn('id', $missing->pluck('user_id')->filter())
            ->where('role', 'pegawai')->pluck('id')->all();
        DB::table('personal_access_tokens')->where('tokenable_type', User::class)->whereIn('tokenable_id', $employeeAccounts)->delete();
        DB::table('sessions')->whereIn('user_id', $employeeAccounts)->delete();
    }
}
