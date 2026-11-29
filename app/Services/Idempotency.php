<?php

namespace App\Services;

use App\Models\IdempotencyRecord;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class Idempotency
{
    public function run(Request $request, string $operation, callable $callback): array
    {
        $key = $request->header('Idempotency-Key');
        if (! $key || strlen($key) > 100) {
            ApiError::fail('IDEMPOTENCY_KEY_REQUIRED', 'Sertakan Idempotency-Key (maksimal 100 karakter).');
        }
        $payload = $this->fingerprintValue($request->all());
        $fingerprint = hash('sha256', json_encode($payload));

        return DB::transaction(function () use ($request, $operation, $callback, $key, $fingerprint) {
            // Serialize per user, including first insertion and concurrent different keys.
            DB::table('users')->where('id', $request->user()->id)->lockForUpdate()->first();
            $record = IdempotencyRecord::where('user_id', $request->user()->id)->where('key', $key)->where('operation', $operation)->first();
            if ($record) {
                if ($record->fingerprint !== $fingerprint) {
                    ApiError::fail('IDEMPOTENCY_CONFLICT', 'Kunci sudah dipakai untuk payload berbeda.', 409);
                }

                return $record->response;
            }
            $result = $callback();
            IdempotencyRecord::create(['user_id' => $request->user()->id, 'key' => $key, 'operation' => $operation, 'fingerprint' => $fingerprint, 'response' => $result]);

            return $result;
        }, 3);
    }

    private function fingerprintValue(mixed $value): mixed
    {
        if ($value instanceof UploadedFile) {
            return ['sha256' => hash_file('sha256', $value->getRealPath()), 'name' => $value->getClientOriginalName()];
        }

        return is_array($value) ? array_map($this->fingerprintValue(...), $value) : $value;
    }
}
