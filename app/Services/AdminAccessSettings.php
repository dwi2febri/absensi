<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Office;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class AdminAccessSettings
{
    public const MENUS = ['dashboard' => 'Dashboard', 'employees' => 'Pegawai', 'attendance' => 'Laporan kehadiran', 'requests' => 'Pengajuan', 'offices' => 'Cabang & kantor', 'schedules' => 'Jadwal kerja', 'claims' => 'Klaim', 'overtime' => 'Lembur', 'documents' => 'Dokumen', 'leave-types' => 'Master pengajuan cuti', 'audit-logs' => 'Audit Logs', 'users' => 'Manajemen Pengguna', 'settings' => 'Pengaturan', 'storage' => 'Penyimpanan', 'apk-releases' => 'Rilis APK'];

    public const REQUESTS = ['cuti' => 'Cuti', 'sakit' => 'Sakit', 'izin' => 'Izin', 'koreksi' => 'Pengajuan absensi', 'klaim' => 'Klaim', 'lembur' => 'Lembur'];

    public function values(): array
    {
        $value = DB::table('application_settings')->where('key', 'admin_access')->value('value');

        return array_replace(['menus' => [], 'approval_flows' => [
            'branch-head' => ['id' => 'branch-head', 'name' => 'Kepala Cabang', 'applicant' => 'branch_head', 'position' => null, 'steps' => ['Kantor Wilayah', 'Admin SDM'], 'active' => false],
            'branch-staff' => ['id' => 'branch-staff', 'name' => 'Staf KC / kantor kas', 'applicant' => 'branch_staff', 'position' => null, 'steps' => ['Kantor Cabang', 'Admin SDM'], 'active' => false],
        ]], $value ? json_decode($value, true, 512, JSON_THROW_ON_ERROR) : [], ['approvals' => array_fill_keys(array_keys(self::REQUESTS), 'admin_sdm')]);
    }

    public function save(string $section, array $value, ?string $role = null): void
    {
        DB::transaction(function () use ($section, $value, $role): void {
            DB::table('application_settings')->insertOrIgnore(['key' => 'admin_access', 'value' => '{}', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('application_settings')->where('key', 'admin_access')->lockForUpdate()->first();
            $settings = $this->values();
            if (in_array($section, ['menus', 'approval_flows'], true) && $role !== null) {
                $settings[$section][$role] = $value;
            } else {
                $settings[$section] = $value;
            }
            DB::table('application_settings')->where('key', 'admin_access')->update(['value' => json_encode($settings, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        });
    }

    public function visibleMenus(User $user): array
    {
        if ($user->role === 'super_admin') {
            return array_keys(self::MENUS);
        }
        $key = $user->admin_role_id ? 'custom:'.$user->admin_role_id : $user->role;

        return array_values(array_unique(['dashboard', ...($this->values()['menus'][$key] ?? array_keys(self::MENUS))]));
    }

    public function approver(Employee $employee, string $type): ?User
    {
        $target = $this->values()['approvals'][$type] ?? 'admin_sdm';
        $eligible = User::query()->where('active', true)->where('id', '!=', $employee->user_id)
            ->where(fn ($q) => $q->where('all_offices', true)->orWhereIn('id', DB::table('user_offices')->where('office_id', $employee->office_id)->select('user_id')));
        $approver = (clone $eligible)->when(str_starts_with($target, 'custom:'), fn ($q) => $q->where('admin_role_id', (int) substr($target, 7)), fn ($q) => $q->where('role', 'admin_sdm')->whereNull('admin_role_id'))->orderBy('id')->first();

        return $approver ?? (clone $eligible)->where('role', 'admin_sdm')->whereNull('admin_role_id')->orderBy('id')->first()
            ?? User::where('role', 'super_admin')->where('active', true)->where('id', '!=', $employee->user_id)->orderBy('id')->first();
    }

    /** @return array{created: int, skipped: int} */
    public function provisionOfficeAdmins(string $password): array
    {
        return DB::transaction(function () use ($password): array {
            $created = 0;
            $skipped = 0;
            $roles = [];
            foreach (['KC' => 'Kantor Cabang', 'KW' => 'Kantor Wilayah'] as $type => $name) {
                DB::table('admin_roles')->insertOrIgnore(['name' => $name, 'base_role' => 'admin', 'created_at' => now(), 'updated_at' => now()]);
                $roles[$type] = DB::table('admin_roles')->where('name', $name)->value('id');
            }
            $codes = array_merge(array_map(fn ($n) => sprintf('%03d000', $n), range(1, 28)), array_map(fn ($n) => sprintf('000%03d', $n), range(1, 4)));
            foreach (Office::where('active', true)->whereIn('type', ['KC', 'KW'])->whereIn('code', $codes)->orderBy('code')->get() as $office) {
                $number = $office->type === 'KC' ? substr($office->code, 0, 3) : substr($office->code, -3);
                $username = strtolower($office->type).$number;
                $email = $username.'@bkkjateng.local';
                if (User::where('username', $username)->orWhere('email', $email)->exists()) {
                    $skipped++;

                    continue;
                }
                $user = User::create(['name' => 'Admin '.$office->name, 'username' => $username, 'email' => $email, 'password' => $password, 'role' => 'admin', 'admin_role_id' => $roles[$office->type], 'active' => true, 'all_offices' => false]);
                $officeIds = [$office->id];
                if ($office->type === 'KC' && $office->branch_id) {
                    $officeIds = Office::where('branch_id', $office->branch_id)->where('active', true)->pluck('id')->all();
                    $officeIds[] = $office->id;
                }
                foreach (array_unique($officeIds) as $officeId) {
                    DB::table('user_offices')->insert(['user_id' => $user->id, 'office_id' => $officeId]);
                }
                $created++;
            }

            return compact('created', 'skipped');
        });
    }
}
