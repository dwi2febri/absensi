<?php

namespace App\Services;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;

class ApiError
{
    public static function fail(string $code, string $message, int $status = 422): never
    {
        if (! request()->is('api/*') && ! request()->expectsJson()) {
            throw ValidationException::withMessages(['operation' => $message]);
        }
        throw new HttpResponseException(response()->json(['error' => ['code' => $code, 'message' => $message]], $status));
    }
}
