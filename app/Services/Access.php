<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class Access
{
    public static function admin(User $user): bool
    {
        return in_array($user->role, ['super_admin', 'admin_sdm']);
    }

    public static function global(User $user): bool
    {
        return $user->role === 'super_admin' || (in_array($user->role, ['admin_sdm', 'admin']) && $user->all_offices);
    }

    public static function officeIds(User $user): array
    {
        return DB::table('user_offices')->where('user_id', $user->id)->pluck('office_id')->all();
    }

    public static function scope(Builder $query, User $user, string $column = 'office_id'): Builder
    {
        return self::global($user) ? $query : $query->whereIn($column, self::officeIds($user));
    }

    public static function office(User $user, int $officeId): void
    {
        abort_unless(self::global($user) || in_array($officeId, self::officeIds($user)), 403, 'Kantor di luar cakupan akses.');
    }

    public static function manage(User $user): void
    {
        abort_unless(self::admin($user), 403, 'Hanya Admin SDM dan Super Admin.');
    }

    public static function audit(User $user, string $action, string $subject, array $changes = []): void
    {
        DB::table('audit_logs')->insert(['user_id' => $user->id, 'action' => $action, 'subject' => $subject, 'changes' => json_encode($changes), 'created_at' => now(), 'updated_at' => now()]);
    }
}
