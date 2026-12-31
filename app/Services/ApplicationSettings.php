<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\NewAccessToken;

class ApplicationSettings
{
    public const DEFAULTS = [
        'token_days' => 60,
        'profile_illustration_enabled' => true,
        'internal_api_new_days' => 14,
        'attendance_cutoff_day' => 20,
        'theme_colors' => ['#087D81'],
        'login_colors' => ['#DFEDF7', '#E4F2ED', '#F3F3DF'],
        'sidebar_colors' => ['#FFFFFF'],
        'sidebar_icon_color' => null,
        'support_contacts' => [],
    ];

    public function values(): array
    {
        $value = DB::table('application_settings')->where('key', 'application')->value('value');

        return array_replace(self::DEFAULTS, $value ? json_decode($value, true, 512, JSON_THROW_ON_ERROR) : []);
    }

    public function appearance(): array
    {
        return array_intersect_key($this->values(), array_flip(['theme_colors', 'login_colors', 'sidebar_colors', 'sidebar_icon_color']));
    }

    public function issueMobileToken(User $user, string $name): NewAccessToken
    {
        return DB::transaction(function () use ($user, $name): NewAccessToken {
            DB::table('application_settings')->where('key', 'application')->lockForUpdate()->first();

            return $user->createToken($name, ['mobile'], now()->addDays($this->values()['token_days']));
        });
    }

    /** @param array{token_days: int, attendance_cutoff_day?: int, internal_api_new_days?: int, theme_colors: list<string>, login_colors: list<string>, sidebar_colors?: list<string>, support_contacts?: list<array{name: string, phone: string}>} $values */
    public function save(User $actor, array $values): void
    {
        DB::transaction(function () use ($actor, $values): void {
            DB::table('application_settings')->where('key', 'application')->lockForUpdate()->first();
            $previous = $this->values();
            $values = array_replace($previous, $values);
            DB::table('application_settings')->where('key', 'application')->update(['value' => json_encode($values, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            if ($previous['token_days'] !== $values['token_days']) {
                $this->updateActiveTokenExpirations($values['token_days']);
            }
            Access::audit($actor, 'settings.update', 'application', $values);
        });
    }

    public function updateActiveTokenExpirations(int $days): void
    {
        DB::table('personal_access_tokens')->where('tokenable_type', (new User)->getMorphClass())
            ->whereJsonContains('abilities', 'mobile')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('id')->chunkById(200, function ($tokens) use ($days): void {
                foreach ($tokens as $token) {
                    DB::table('personal_access_tokens')->where('id', $token->id)
                        ->update(['expires_at' => Carbon::parse($token->created_at)->addDays($days)]);
                }
            });
    }
}
