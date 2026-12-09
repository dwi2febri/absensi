<?php

namespace App\Http\Controllers;

use App\Services\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;
use ZipArchive;

class AndroidReleaseController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        Access::manage($request->user());
        abort_unless(Access::global($request->user()), 403);
        $data = $request->validate([
            'version' => ['required', 'string', 'regex:/^\d+\.\d+\.\d+$/', 'max:40'],
            'build_number' => ['required', 'integer', 'min:1', 'max:2100000000', 'unique:android_releases,build_number'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'apk' => ['required', 'file', 'extensions:apk', 'mimetypes:application/vnd.android.package-archive,application/zip,application/octet-stream', 'max:153600'],
        ]);
        $latest = DB::table('android_releases')->orderByDesc('build_number')->first();
        if ($latest && ($data['build_number'] <= $latest->build_number || version_compare($data['version'], $latest->version, '<'))) {
            throw ValidationException::withMessages(['build_number' => 'Nomor build harus lebih tinggi dan versi tidak boleh lebih rendah dari rilis terakhir.']);
        }
        $file = $request->file('apk');
        $archive = new ZipArchive;
        $opened = $archive->open($file->getRealPath()) === true;
        $valid = $opened && $archive->locateName('AndroidManifest.xml') !== false && $archive->locateName('classes.dex') !== false;
        if ($opened) {
            $archive->close();
        }
        if (! $valid) {
            throw ValidationException::withMessages(['apk' => 'File bukan paket APK Android yang valid.']);
        }
        $path = $file->store('android-releases', 'local');
        abort_unless($path, 500, 'APK gagal disimpan.');
        try {
            DB::transaction(function () use ($request, $data, $file, $path): void {
                $id = DB::table('android_releases')->insertGetId([
                    'version' => $data['version'], 'build_number' => $data['build_number'],
                    'notes' => $data['notes'] ?? null, 'path' => $path,
                    'size' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getRealPath()),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                Access::audit($request->user(), 'android.release', (string) $id, ['version' => $data['version'], 'build_number' => $data['build_number']]);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        return redirect()->route('admin.page', ['page' => 'apk-releases'])->with('success', 'Rilis APK diterbitkan. APK versi lama wajib diperbarui saat pemeriksaan berikutnya.');
    }

    public function latest(): JsonResponse
    {
        $release = DB::table('android_releases')->orderByDesc('build_number')->first();
        if (! $release) {
            return response()->json(['available' => false])->header('Cache-Control', 'no-store');
        }
        abort_unless(Storage::disk('local')->exists($release->path), 503, 'File rilis tidak tersedia.');

        return response()->json([
            'available' => true, 'version' => $release->version, 'build_number' => $release->build_number,
            'notes' => $release->notes, 'size' => $release->size, 'sha256' => $release->sha256,
            'download_url' => route('android.download', ['release' => $release->id]),
        ])->header('Cache-Control', 'no-store');
    }

    public function download(int $release): StreamedResponse
    {
        $row = DB::table('android_releases')->find($release);
        abort_unless($row && Storage::disk('local')->exists($row->path), 404);

        return Storage::disk('local')->download($row->path, 'SEMAR-'.$row->version.'-'.$row->build_number.'.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'no-store',
            'Content-Length' => (string) $row->size,
        ]);
    }
}
