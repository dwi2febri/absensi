<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\SemarDataApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class SemarApiTokenController extends Controller
{
    public function updateRateLimit(Request $request, SemarDataApi $api): JsonResponse
    {
        Access::manage($request->user());
        abort_unless(Access::global($request->user()), 403);
        $data = $request->validate(['requests_per_minute' => 'required|integer|min:1|max:10000']);
        $api->saveRequestsPerMinute($request->user(), (int) $data['requests_per_minute']);

        return response()->json(['data' => ['requests_per_minute' => $api->requestsPerMinute()]])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        Access::manage($request->user());
        $data = $request->validate(['name' => 'required|string|max:80', 'unlimited' => 'sometimes|boolean', 'expires_days' => 'exclude_if:unlimited,true|required|integer|min:1|max:90']);
        if ($request->boolean('unlimited') && (int) config('sanctum.expiration') > 0) {
            throw ValidationException::withMessages(['unlimited' => 'Token tanpa kedaluwarsa tidak tersedia selama batas masa berlaku token global masih aktif.']);
        }
        $expires = $request->boolean('unlimited') ? null : now()->addDays($data['expires_days']);
        if ($expires !== null && config('sanctum.expiration') !== null) {
            $expires = $expires->min(now()->addMinutes((int) config('sanctum.expiration')));
        }
        $token = $request->user()->createToken(SemarDataApi::TOKEN_PREFIX.$data['name'], [SemarDataApi::ABILITY, SemarDataApi::DASHBOARD_ABILITY], $expires);
        Access::audit($request->user(), 'data-api.token_created', (string) $token->accessToken->id, ['name' => $data['name'], 'expires_at' => $expires?->toIso8601String()]);

        return response()->json(['data' => ['id' => $token->accessToken->id, 'name' => $data['name'], 'token' => $token->plainTextToken, 'token_type' => 'Bearer', 'expires_at' => $expires?->toIso8601String()]], 201)->header('Cache-Control', 'no-store, private');
    }

    public function destroy(Request $request, int $token): Response
    {
        Access::manage($request->user());
        $record = $request->user()->tokens()->whereKey($token)->where('name', 'like', SemarDataApi::TOKEN_PREFIX.'%')->firstOrFail();
        $record->delete();
        Access::audit($request->user(), 'data-api.token_revoked', (string) $token);

        return response()->noContent()->header('Cache-Control', 'no-store, private');
    }
}
