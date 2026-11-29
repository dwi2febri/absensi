<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        return [...parent::share($request), 'auth' => ['user' => $request->user()?->only('id', 'name', 'email', 'role', 'all_offices')], 'flash' => ['warning' => fn () => $request->session()->get('warning'), 'success' => fn () => $request->session()->get('success'), 'locationId' => fn () => $request->session()->get('saved_location_id')], 'serverDate' => now('Asia/Jakarta')->toDateString()];
    }
}
