<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FaceEnrollmentService
{
    public function __construct(private FacePhotoMatcher $photoMatcher, private EmployeeSso $sso) {}

    public function available(): bool
    {
        return (bool) config('hadir.face_url') && (bool) config('hadir.face_token');
    }

    public function status(Employee $employee): array
    {
        $row = DB::table('face_enrollments')->where('employee_id', $employee->id)->first();

        $photo = DB::table('face_registration_photos')->where('employee_id', $employee->id)->first();

        return ['enrolled' => (bool) $row, 'requires_enrollment' => ! $row, 'provider_available' => $this->available(),
            'photo_matching_available' => $this->photoMatcher->available() && ($photo !== null || $row === null),
            'photo_registration_available' => true, 'registration_complete' => (bool) ($row || $photo),
            'requires_registration' => ! $row && ! $photo,
            'status' => $row ? 'enrolled' : ($photo ? 'photo_registered' : 'not_enrolled'),
            'registered_at' => $row?->created_at ?? $photo?->consent_accepted_at,
            'next_step' => $row ? 'ready' : ($photo ? 'face_verification_setup' : 'face_enrollment')];
    }

    public function requireEnrollment(Employee $employee): void
    {
        if (! $this->usesPhotoMatching($employee) && ! DB::table('face_enrollments')->where('employee_id', $employee->id)->exists()) {
            ApiError::fail('FACE_ENROLLMENT_REQUIRED', 'Daftarkan wajah melalui kamera aplikasi sebelum melakukan absensi.', 403);
        }
    }

    public function usesPhotoMatching(Employee $employee): bool
    {
        return $this->photoMatcher->available() && DB::table('face_registration_photos')->where('employee_id', $employee->id)->exists();
    }

    public function challenge(Employee $employee, int $tokenId, string $deviceId, bool $photoRegistration = false): array
    {
        if (! $photoRegistration && ! $this->available()) {
            ApiError::fail('FACE_PROVIDER_UNAVAILABLE', 'Pendaftaran wajah belum tersedia. Hubungi Admin SDM.', 503);
        }
        if (DB::table('face_enrollments')->where('employee_id', $employee->id)->exists()) {
            ApiError::fail('FACE_ALREADY_ENROLLED', 'Wajah sudah terdaftar.', 409);
        }
        $device = EmployeeDevice::where('employee_id', $employee->id)->where('device_id', $deviceId)->where('active', true)->first();
        if (! $device) {
            ApiError::fail('DEVICE_NOT_ALLOWED', 'Daftarkan perangkat aktif sebelum mendaftarkan wajah.', 403);
        }
        $id = (string) Str::uuid();
        $nonce = Str::random(64);
        $expires = now()->addMinutes(2);
        DB::table('face_enrollment_challenges')->insert(['id' => $id, 'employee_id' => $employee->id, 'token_id' => $tokenId, 'device_id' => $deviceId, 'nonce' => $nonce, 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now()]);

        return ['challenge_id' => $id, 'nonce' => $nonce, 'expires_at' => $expires->toIso8601String()];
    }

    /** @param array{device_id: string, challenge_id: string, current_password?: string} $data */
    public function registerPhoto(User $actor, Employee $employee, int $tokenId, array $data, string $bytes): array
    {
        $currentPassword = $data['current_password'] ?? null;
        $useSso = $currentPassword !== null && $this->sso->enabled();
        if ($useSso) {
            $this->sso->verify($employee->ssoEmployeeId(), $currentPassword);
        }

        $storedPath = null;
        $previousPath = null;
        try {
            $result = DB::transaction(function () use ($actor, $employee, $tokenId, $data, $bytes, $currentPassword, $useSso, &$storedPath, &$previousPath): array {
                Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
                $challenge = DB::table('face_enrollment_challenges')->where('id', $data['challenge_id'])->lockForUpdate()->first();
                if (! $challenge || $challenge->employee_id !== $employee->id || $challenge->token_id !== $tokenId || $challenge->device_id !== $data['device_id']) {
                    ApiError::fail('ENROLLMENT_CHALLENGE_INVALID', 'Permintaan pendaftaran tidak sesuai akun atau perangkat.', 403);
                }
                if ($challenge->used_at || CarbonImmutable::parse($challenge->expires_at)->isPast()) {
                    ApiError::fail('ENROLLMENT_CHALLENGE_EXPIRED', 'Permintaan pendaftaran sudah dipakai atau kedaluwarsa. Ambil foto kembali.', 409);
                }
                $device = EmployeeDevice::where('employee_id', $employee->id)->where('device_id', $data['device_id'])->where('active', true)->first();
                if (! $device || ! in_array($device->platform, ['android', 'ios', 'web'], true)) {
                    ApiError::fail('DEVICE_NOT_ALLOWED', 'Pendaftaran wajah dilakukan dari aplikasi Android atau iOS pada perangkat aktif.', 403);
                }
                $previousPath = DB::table('face_registration_photos')->where('employee_id', $employee->id)->value('encrypted_path');
                if (DB::table('face_enrollments')->where('employee_id', $employee->id)->exists() || ($previousPath !== null && $currentPassword === null)) {
                    ApiError::fail('FACE_ALREADY_REGISTERED', 'Foto wajah Anda sudah didaftarkan melalui aplikasi.', 409);
                }
                if ($currentPassword !== null) {
                    if ($previousPath === null) {
                        ApiError::fail('FACE_PHOTO_NOT_REGISTERED', 'Daftarkan foto wajah terlebih dahulu.', 409);
                    }
                    if (! $useSso && $actor->initial_password) {
                        ApiError::fail('INITIAL_PASSWORD_CHANGE_REQUIRED', 'Ubah kata sandi awal dari Profil sebelum mendaftarkan ulang wajah.', 403);
                    }
                    if (! $useSso && ! Hash::check($currentPassword, $actor->password)) {
                        ApiError::fail('CURRENT_PASSWORD_INVALID', 'Kata sandi saat ini tidak sesuai.', 422);
                    }
                }
                $image = @imagecreatefromstring($bytes);
                if ($image === false) {
                    ApiError::fail('FACE_PHOTO_INVALID', 'Foto tidak dapat dibaca. Ambil ulang foto melalui kamera.', 422);
                }
                $image = PhotoOrientation::apply($image, $bytes);
                ob_start();
                imagejpeg($image, null, 85);
                $jpeg = ob_get_clean();
                imagedestroy($image);
                if ($jpeg === false || $jpeg === '') {
                    ApiError::fail('FACE_PHOTO_INVALID', 'Foto tidak dapat dibaca. Ambil ulang foto melalui kamera.', 422);
                }
                $this->photoMatcher->validateRegistration($jpeg);

                $storedPath = 'face-registrations/'.Str::uuid().'.enc';
                if (! Storage::disk('local')->put($storedPath, Crypt::encryptString(base64_encode($jpeg)))) {
                    throw new \RuntimeException('Foto wajah tidak dapat disimpan.');
                }
                $photoData = [
                    'encrypted_path' => $storedPath,
                    'device_id' => $device->device_id, 'platform' => $device->platform,
                    'consent_accepted_at' => now(), 'updated_at' => now(),
                ];
                if ($previousPath === null) {
                    DB::table('face_registration_photos')->insert(['employee_id' => $employee->id, 'created_at' => now(), ...$photoData]);
                } else {
                    DB::table('face_registration_photos')->where('employee_id', $employee->id)->update($photoData);
                }
                DB::table('face_enrollment_challenges')->where('id', $challenge->id)->update(['used_at' => now(), 'outcome' => 'photo_registered', 'updated_at' => now()]);
                Access::audit($actor, $previousPath === null ? 'face.photo_registered_mobile' : 'face.photo_replaced_mobile', (string) $employee->id, ['platform' => $device->platform]);

                return ['data' => $this->status($employee)];
            });
        } catch (\Throwable $exception) {
            if ($storedPath !== null) {
                Storage::disk('local')->delete($storedPath);
            }
            throw $exception;
        }

        if ($previousPath !== null) {
            DB::afterCommit(function () use ($previousPath): void {
                rescue(fn () => Storage::disk('local')->delete($previousPath));
            });
        }

        return $result;
    }

    public function register(User $actor, Employee $employee, int $tokenId, array $data): array
    {
        $outcome = DB::transaction(function () use ($actor, $employee, $tokenId, $data) {
            Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            $challenge = DB::table('face_enrollment_challenges')->where('id', $data['challenge_id'])->lockForUpdate()->first();
            if (! $challenge || $challenge->employee_id !== $employee->id || $challenge->token_id !== $tokenId || $challenge->device_id !== $data['device_id']) {
                ApiError::fail('ENROLLMENT_CHALLENGE_INVALID', 'Permintaan pendaftaran tidak sesuai akun atau perangkat.', 403);
            }
            if ($challenge->used_at || CarbonImmutable::parse($challenge->expires_at)->isPast()) {
                ApiError::fail('ENROLLMENT_CHALLENGE_EXPIRED', 'Permintaan pendaftaran sudah dipakai atau kedaluwarsa. Mulai ulang pendaftaran.', 409);
            }
            if (DB::table('face_enrollments')->where('employee_id', $employee->id)->exists()) {
                ApiError::fail('FACE_ALREADY_ENROLLED', 'Wajah sudah terdaftar. Hubungi Admin SDM jika perlu perubahan.', 409);
            }
            $device = EmployeeDevice::where('employee_id', $employee->id)->where('device_id', $data['device_id'])->where('active', true)->first();
            if (! $device) {
                ApiError::fail('DEVICE_NOT_ALLOWED', 'Perangkat tidak aktif.', 403);
            }
            DB::table('face_enrollment_challenges')->where('id', $challenge->id)->update(['used_at' => now(), 'updated_at' => now()]);
            try {
                $result = app(FaceVerificationProvider::class)->enroll($employee, $data['capture'], $challenge);
            } catch (HttpResponseException $exception) {
                $code = $exception->getResponse()->getData(true)['error']['code'] ?? 'FACE_ENROLLMENT_FAILED';
                DB::table('face_enrollment_challenges')->where('id', $challenge->id)->update(['outcome' => $code]);

                return $exception;
            }
            DB::table('face_enrollments')->insert(['employee_id' => $employee->id, 'provider_reference' => $result['reference'], 'enrolled_by' => $actor->id,
                'source' => 'mobile', 'device_id' => $device->device_id, 'consent_accepted_at' => now(), 'liveness_verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('face_enrollment_challenges')->where('id', $challenge->id)->update(['outcome' => 'passed']);
            Access::audit($actor, 'face.enroll_mobile', (string) $employee->id, ['platform' => $device->platform]);

            return ['data' => $this->status($employee)];
        });
        if ($outcome instanceof HttpResponseException) {
            throw $outcome;
        }

        return $outcome;
    }

    public function rotatePhoto(User $actor, Employee $employee, int $degrees): void
    {
        $oldPath = null;
        $newPath = null;
        try {
            DB::transaction(function () use ($actor, $employee, $degrees, &$oldPath, &$newPath): void {
                Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
                abort_unless(Access::scope(Employee::query(), $actor)->whereKey($employee->id)->exists(), 403);
                $oldPath = DB::table('face_registration_photos')->where('employee_id', $employee->id)->value('encrypted_path');
                $bytes = $this->registeredPhoto($employee);
                abort_if($bytes === null, 404);
                $image = imagecreatefromstring($bytes);
                abort_if($image === false, 422, 'Foto tidak dapat dibaca.');
                $rotated = imagerotate($image, -$degrees, 0);
                imagedestroy($image);
                abort_if($rotated === false, 422, 'Foto tidak dapat diputar.');
                ob_start();
                imagejpeg($rotated, null, 85);
                $jpeg = ob_get_clean();
                imagedestroy($rotated);
                $newPath = 'face-registrations/'.Str::uuid().'.enc';
                if (! Storage::disk('local')->put($newPath, Crypt::encryptString(base64_encode($jpeg)))) {
                    throw new \RuntimeException('Foto wajah tidak dapat disimpan.');
                }
                DB::table('face_registration_photos')->where('employee_id', $employee->id)->update(['encrypted_path' => $newPath, 'updated_at' => now()]);
                Access::audit($actor, 'face.photo_rotated', (string) $employee->id, ['degrees' => $degrees]);
            });
        } catch (\Throwable $exception) {
            if ($newPath !== null) {
                Storage::disk('local')->delete($newPath);
            }
            throw $exception;
        }
        if ($oldPath !== null) {
            DB::afterCommit(fn () => rescue(fn () => Storage::disk('local')->delete($oldPath)));
        }
    }

    public function reset(User $actor, Employee $employee): void
    {
        DB::transaction(function () use ($actor, $employee): void {
            Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            abort_unless(Access::scope(Employee::query(), $actor)->whereKey($employee->id)->exists(), 403);
            $path = DB::table('face_registration_photos')->where('employee_id', $employee->id)->value('encrypted_path');
            DB::table('face_enrollments')->where('employee_id', $employee->id)->delete();
            DB::table('face_registration_photos')->where('employee_id', $employee->id)->delete();
            DB::table('face_enrollment_challenges')->where('employee_id', $employee->id)->whereNull('used_at')
                ->update(['used_at' => now(), 'outcome' => 'FACE_RESET', 'updated_at' => now()]);
            DB::table('attendance_challenges')->where('employee_id', $employee->id)->whereNull('used_at')
                ->update(['used_at' => now(), 'updated_at' => now()]);
            Access::audit($actor, 'face.reset', (string) $employee->id);
            if ($path !== null) {
                DB::afterCommit(fn () => rescue(fn () => Storage::disk('local')->delete($path)));
            }
        });
    }

    public function adminData(Employee $employee): array
    {
        $row = DB::table('face_enrollments')->where('employee_id', $employee->id)->first();
        $photo = DB::table('face_registration_photos')->where('employee_id', $employee->id)->first();
        $attempts = DB::table('face_verification_attempts')->where('employee_id', $employee->id)->orderByDesc('id')->limit(10)->get(['id', 'outcome', 'created_at'])->map(fn ($item) => [...(array) $item, 'kind' => 'attendance']);
        $registrations = DB::table('face_enrollment_challenges')->where('employee_id', $employee->id)->whereNotNull('outcome')->orderByDesc('created_at')->limit(10)->get(['id', 'outcome', 'used_at as created_at'])->map(fn ($item) => [...(array) $item, 'kind' => 'enrollment']);

        $status = $this->status($employee);

        return [...$status, 'registered_at' => $this->adminTimestamp($status['registered_at']), 'employee' => $employee->only(['id', 'name', 'nip']),
            'photo_url' => $photo ? route('employees.face-photo', $employee, absolute: false) : null,
            'registration' => $row ? ['source' => $row->source, 'registered_at' => $this->adminTimestamp($row->created_at), 'updated_at' => $this->adminTimestamp($row->updated_at),
                'registered_by' => DB::table('users')->where('id', $row->enrolled_by)->value('name'),
                'platform' => $row->device_id ? EmployeeDevice::where('employee_id', $employee->id)->where('device_id', $row->device_id)->value('platform') : null,
                'liveness_verified_at' => $this->adminTimestamp($row->liveness_verified_at)] : ($photo ? ['source' => 'mobile', 'registered_at' => $this->adminTimestamp($photo->consent_accepted_at), 'updated_at' => $this->adminTimestamp($photo->updated_at), 'registered_by' => $employee->name, 'platform' => $photo->platform, 'liveness_verified_at' => null] : null),
            'verification' => ['passed' => DB::table('face_verification_attempts')->where('employee_id', $employee->id)->where('outcome', 'passed')->count(),
                'failed' => DB::table('face_verification_attempts')->where('employee_id', $employee->id)->where('outcome', '!=', 'passed')->count()],
            'history' => $attempts->concat($registrations)->sortByDesc('created_at')->take(10)->values()
                ->map(fn (array $item): array => [...$item, 'created_at' => $this->adminTimestamp($item['created_at'])])];
    }

    private function adminTimestamp(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, config('app.timezone'))->toISOString();
    }

    public function registeredPhoto(Employee $employee): ?string
    {
        $path = DB::table('face_registration_photos')->where('employee_id', $employee->id)->value('encrypted_path');
        $encrypted = $path ? Storage::disk('local')->get($path) : null;
        if ($encrypted === null) {
            return null;
        }

        try {
            $photo = base64_decode(Crypt::decryptString($encrypted), strict: true);
        } catch (DecryptException) {
            return null;
        }

        return $photo && str_starts_with($photo, "\xFF\xD8") ? $photo : null;
    }
}
