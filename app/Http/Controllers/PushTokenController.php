<?php

namespace App\Http\Controllers;

use App\Models\EmployeeDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class PushTokenController extends Controller
{
    public function store(Request $request): array
    {
        $provider = $request->input('provider', 'apns');
        abort_unless(in_array($provider, ['apns', 'fcm'], true), 422, 'Provider push tidak valid.');
        abort_unless(config('services.'.$provider.'.enabled'), 503, 'Notifikasi push belum diaktifkan.');
        $data = $request->validate([
            'device_id' => ['required', 'string', 'max:100'],
            'token' => ['required', 'string', $provider === 'fcm' ? 'regex:/\A[A-Za-z0-9_:.-]{32,4096}\z/' : 'regex:/\A(?:[a-fA-F0-9]{2}){32,512}\z/'],
            'environment' => $provider === 'fcm' ? ['prohibited'] : ['required', 'in:development,production'],
        ]);
        $data['environment'] = $provider === 'fcm' ? 'android' : $data['environment'];
        $platform = $provider === 'fcm' ? 'android' : 'ios';
        $user = $request->user();
        $employee = $user->employee;
        abort_unless($employee?->active && EmployeeDevice::query()->where('employee_id', $employee->id)
            ->where('device_id', $data['device_id'])->where('platform', $platform)->where('active', true)->exists(), 403, 'Perangkat belum terdaftar atau telah dicabut.');
        $accessTokenId = $user->currentAccessToken()?->id;
        abort_unless($accessTokenId, 401);
        $token = $provider === 'fcm' ? $data['token'] : strtolower($data['token']);
        $hash = hash('sha256', $token);
        DB::transaction(function () use ($data, $user, $accessTokenId, $token, $hash, $provider): void {
            DB::table('push_tokens')->where('user_id', $user->id)->where('device_id', $data['device_id'])
                ->where('environment', $data['environment'])->where('token_hash', '!=', $hash)->delete();
            DB::table('push_tokens')->upsert([[
                'user_id' => $user->id, 'personal_access_token_id' => $accessTokenId,
                'device_id' => $data['device_id'], 'environment' => $data['environment'], 'provider' => $provider,
                'token_hash' => $hash, 'token_encrypted' => Crypt::encryptString($token),
                'created_at' => now(), 'updated_at' => now(),
            ]], ['token_hash', 'environment'], ['user_id', 'personal_access_token_id', 'device_id', 'token_encrypted', 'provider', 'updated_at']);
        });

        return ['data' => ['registered' => true]];
    }

    public function destroy(Request $request): Response
    {
        $data = $request->validate(['device_id' => ['required', 'string', 'max:100']]);
        DB::table('push_tokens')->where('user_id', $request->user()->id)
            ->where('personal_access_token_id', $request->user()->currentAccessToken()?->id)
            ->where('device_id', $data['device_id'])->delete();

        return response()->noContent();
    }
}
