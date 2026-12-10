<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\AndroidApkManifest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class AndroidReleaseController extends Controller
{
    private const CHUNK_BYTES = 768 * 1024;

    private const MAX_BYTES = 150 * 1024 * 1024;

    public function __construct(private AndroidApkManifest $manifest) {}

    public function uploadChunk(Request $request): JsonResponse
    {
        Access::manage($request->user());
        abort_unless(Access::global($request->user()), 403);
        $data = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'index' => ['required', 'integer', 'min:0', 'max:'.(intdiv(self::MAX_BYTES, self::CHUNK_BYTES) - 1)],
            'chunk' => ['required', 'file', 'max:768'],
        ]);
        $path = $data['chunk']->storeAs($this->uploadDirectory($request, $data['upload_id']), (string) $data['index'], 'local');
        abort_unless($path, 500, 'Bagian APK gagal disimpan.');

        return response()->json(['index' => (int) $data['index']]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->query('upload') === 'chunk') {
            return $this->uploadChunk($request);
        }

        Access::manage($request->user());
        abort_unless(Access::global($request->user()), 403);
        if (! $request->has('upload_id')) {
            return $this->publish($request);
        }

        $data = $request->validate([
            'upload_id' => ['required', 'uuid'],
            'upload_size' => ['required', 'integer', 'min:1', 'max:'.self::MAX_BYTES],
        ]);
        $directory = $this->uploadDirectory($request, $data['upload_id']);
        $disk = Storage::disk('local');
        $assembled = tmpfile();
        abort_unless($assembled, 500, 'File sementara APK gagal dibuat.');
        try {
            for ($offset = 0; $offset < $data['upload_size']; $offset += self::CHUNK_BYTES) {
                $path = $directory.'/'.intdiv($offset, self::CHUNK_BYTES);
                $chunk = $disk->readStream($path);
                if (! is_resource($chunk)) {
                    throw ValidationException::withMessages(['upload_id' => 'Unggahan APK belum lengkap atau sudah kedaluwarsa. Pilih ulang file APK.']);
                }
                try {
                    $expected = min(self::CHUNK_BYTES, $data['upload_size'] - $offset);
                    if (stream_copy_to_stream($chunk, $assembled, $expected + 1) !== $expected) {
                        throw ValidationException::withMessages(['upload_id' => 'Ukuran bagian APK tidak sesuai. Pilih ulang file APK.']);
                    }
                } finally {
                    fclose($chunk);
                }
            }
            fflush($assembled);
            $file = new UploadedFile(stream_get_meta_data($assembled)['uri'], 'release.apk', test: true);
            $response = $this->publish($request, $file);
            $disk->deleteDirectory($directory);

            return $response;
        } finally {
            fclose($assembled);
        }
    }

    private function uploadDirectory(Request $request, string $id): string
    {
        return 'android-release-uploads/'.$request->user()->getAuthIdentifier().'/'.$id;
    }

    private function publish(Request $request, ?UploadedFile $assembled = null): RedirectResponse
    {
        $data = Validator::make([
            'notes' => $request->input('notes'),
            'apk' => $assembled ?? $request->file('apk'),
        ], [
            'notes' => ['nullable', 'string', 'max:5000'],
            'apk' => ['required', 'file', 'extensions:apk', 'mimetypes:application/vnd.android.package-archive,application/zip,application/octet-stream', 'max:153600'],
        ])->validate();

        $file = $data['apk'];
        try {
            $metadata = $this->manifest->read($file->getRealPath());
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['apk' => $exception->getMessage()]);
        }

        if ($metadata['package'] !== 'com.bkkjateng.siabsen') {
            throw ValidationException::withMessages(['apk' => 'Pilih APK SEMAR dengan paket com.bkkjateng.siabsen.']);
        }

        $version = $metadata['version'];
        $build = $metadata['build_number'];
        if (strlen($version) > 40 || ! preg_match('/\A\d+\.\d+\.\d+\z/', $version) || $build < 1 || $build > 2100000000) {
            throw ValidationException::withMessages(['apk' => 'Versi atau nomor build pada APK tidak valid.']);
        }

        $latest = DB::table('android_releases')->orderByDesc('build_number')->first();
        if ($latest && ($build <= $latest->build_number || version_compare($version, $latest->version, '<'))) {
            throw ValidationException::withMessages(['apk' => "APK versi {$version} (build {$build}) tidak dapat diterbitkan. Nomor build harus lebih tinggi dan versi tidak boleh lebih rendah dari rilis terakhir."]);
        }

        $path = $file->store('android-releases', 'local');
        abort_unless($path, 500, 'APK gagal disimpan.');
        try {
            DB::transaction(function () use ($request, $data, $file, $path, $version, $build): void {
                $id = DB::table('android_releases')->insertGetId([
                    'version' => $version, 'build_number' => $build,
                    'notes' => $data['notes'] ?? null, 'path' => $path,
                    'size' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getRealPath()),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                Access::audit($request->user(), 'android.release', (string) $id, ['version' => $version, 'build_number' => $build]);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($path);
            throw $exception;
        }

        return redirect()->route('admin.page', ['page' => 'apk-releases'])->with('success', 'Rilis APK diterbitkan. APK versi lama wajib diperbarui saat pemeriksaan berikutnya.');
    }

    public function destroy(Request $request, int $release): RedirectResponse
    {
        Access::manage($request->user());
        abort_unless(Access::global($request->user()), 403);

        $row = DB::transaction(function () use ($request, $release): object {
            $row = DB::table('android_releases')->lockForUpdate()->find($release);
            abort_unless($row, 404);
            DB::table('android_releases')->where('id', $release)->delete();
            Access::audit($request->user(), 'android.release.delete', (string) $release, [
                'version' => $row->version, 'build_number' => $row->build_number,
            ]);

            return $row;
        });

        $redirect = redirect()->route('admin.page', ['page' => 'apk-releases']);
        if (! Storage::disk('local')->delete($row->path)) {
            Log::warning('Could not remove deleted Android release file.', ['release_id' => $release, 'path' => $row->path]);

            return $redirect->with('warning', 'Rilis dihapus dari daftar, tetapi file belum berhasil dibersihkan dari penyimpanan.');
        }

        return $redirect->with('success', 'Rilis APK dihapus.');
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
