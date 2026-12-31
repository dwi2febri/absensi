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
        abort_unless(config('services.apns.enabled'), 503, 'Notifikasi push belum diaktifkan.');
        $data = $request->validate([
            'device_id' => ['required', 'string', 'max:100'],
            'token' => ['required', 'string', 'regex:/\A(?:[a-fA-F0-9]{2}){32,512}\z/'],
            'environment' => ['required', 'in:development,production'],
        ]);
        $user = $request->user();
        $employee = $user->employee;
        abort_unless($employee?->active && EmployeeDevice::query()->where('employee_id', $employee->id)
            ->where('device_id', $data['device_id'])->where('platform', 'ios')->where('active', true)->exists(), 403, 'Perangkat iOS belum terdaftar atau telah dicabut.');
        $accessTokenId = $user->currentAccessToken()?->id;
        abort_unless($accessTokenId, 401);
        $token = strtolower($data['token']);
        $hash = hash('sha256', $token);
        DB::transaction(function () use ($data, $user, $accessTokenId, $token, $hash): void {
            DB::table('push_tokens')->where('user_id', $user->id)->where('device_id', $data['device_id'])
                ->where('environment', $data['environment'])->where('token_hash', '!=', $hash)->delete();
            DB::table('push_tokens')->upsert([[
                'user_id' => $user->id, 'personal_access_token_id' => $accessTokenId,
                'device_id' => $data['device_id'], 'environment' => $data['environment'],
                'token_hash' => $hash, 'token_encrypted' => Crypt::encryptString($token),
                'created_at' => now(), 'updated_at' => now(),
            ]], ['token_hash', 'environment'], ['user_id', 'personal_access_token_id', 'device_id', 'token_encrypted', 'updated_at']);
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
