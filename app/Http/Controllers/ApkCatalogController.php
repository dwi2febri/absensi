<?php

namespace App\Http\Controllers;

use App\Services\Access;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ApkCatalogController extends Controller
{
    private const PASSWORD_KEY = 'apk_catalog_password';

    private const DEFAULT_PASSWORD_HASH = '$2y$12$YNFJ7FnDoqIftfj8Iy1Jg.uvB329c10b2ue6a/VF/Dh9fUV6sZ0bu';

    public function index(Request $request): Response
    {
        $unlocked = $this->unlocked($request);
        $data = ['unlocked' => $unlocked];
        if ($unlocked) {
            $releases = DB::table('android_releases')
                ->leftJoin('android_release_download_counts as counts', 'counts.release_id', '=', 'android_releases.id')
                ->orderByDesc('android_releases.build_number')
                ->select(['android_releases.id', 'version', 'build_number', 'size', 'notes', 'created_at'])
                ->selectRaw('COALESCE(counts.downloads, 0) as downloads');
            $data['releases'] = (clone $releases)->paginate(10);
            $data['latest'] = $data['releases']->onFirstPage() ? $data['releases']->first() : $releases->first();
            $data['activeAndroidUsers'] = DB::table('employee_devices')
                ->join('employees', 'employees.id', '=', 'employee_devices.employee_id')
                ->where('employee_devices.platform', 'android')
                ->where('employee_devices.active', true)
                ->where('employees.active', true)
                ->distinct()
                ->count('employee_devices.employee_id');
            $data['downloads'] = (int) DB::table('android_release_download_counts')->sum('downloads');
        }

        return response()->view('apk-catalog', $data)->header('Cache-Control', 'private, no-store');
    }

    public function unlock(Request $request): RedirectResponse
    {
        $password = $request->input('password');
        $hash = $this->passwordHash();
        if (! is_string($password) || strlen($password) > 72 || ! Hash::driver('bcrypt')->check($password, $hash)) {
            return redirect()->route('apk.catalog')->withErrors(['password' => 'Kata sandi salah. Coba lagi.']);
        }

        $request->session()->regenerate();
        $request->session()->put('apk_catalog_access', hash('sha256', $hash));

        return redirect()->route('apk.catalog');
    }

    public function lock(Request $request): RedirectResponse
    {
        $request->session()->forget('apk_catalog_access');

        return redirect()->route('apk.catalog');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        Access::manage($request->user());
        abort_unless(Access::global($request->user()), 403);
        $data = $request->validate(['password' => ['required', 'string', 'min:7', 'max:72']]);
        if (strlen($data['password']) > 72 || str_contains($data['password'], "\0")) {
            throw ValidationException::withMessages(['password' => 'Kata sandi tidak valid atau melebihi 72 byte.']);
        }

        DB::transaction(function () use ($request, $data): void {
            DB::table('application_settings')->upsert([[
                'key' => self::PASSWORD_KEY,
                'value' => json_encode(Hash::driver('bcrypt')->make($data['password']), JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]], ['key'], ['value', 'updated_at']);
            Access::audit($request->user(), 'settings.update', 'apk_catalog_password');
        });

        return redirect()->route('admin.page', ['page' => 'settings'])->with('success', 'Kata sandi halaman unduhan APK diperbarui.');
    }

    public function download(Request $request, int $release, AndroidReleaseController $releases): StreamedResponse|RedirectResponse
    {
        if (! $this->unlocked($request)) {
            return redirect()->route('apk.catalog');
        }

        $response = $releases->download($release);
        if ($request->isMethod('GET')) {
            // Keep counts for deleted releases so the catalog total stays cumulative.
            $counts = DB::table('android_release_download_counts');
            $counts->insertOrIgnore(['release_id' => $release, 'downloads' => 0]);
            $counts->where('release_id', $release)->increment('downloads');
        }

        return $response;
    }

    private function unlocked(Request $request): bool
    {
        $access = $request->session()->get('apk_catalog_access');

        return is_string($access) && hash_equals(hash('sha256', $this->passwordHash()), $access);
    }

    private function passwordHash(): string
    {
        $value = DB::table('application_settings')->where('key', self::PASSWORD_KEY)->value('value');

        return $value === null ? self::DEFAULT_PASSWORD_HASH : json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }
}
