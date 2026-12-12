<?php

namespace App\Http\Controllers;

use App\Models\AttendanceEvent;
use App\Models\AttendanceSession;
use App\Models\Office;
use App\Services\Access;
use App\Services\StorageManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StorageController extends Controller
{
    public function update(Request $request, StorageManager $storage): RedirectResponse
    {
        Access::manage($request->user());
        $data = $request->validate([
            'operation' => 'required|in:trash,restore,purge',
            'items' => 'required|array|list|min:1|max:100',
            'items.*' => ['required', 'string', 'distinct', 'regex:/\A(?:(?:photo|office|shift|assignment|request_attachment):[1-9][0-9]*|request-file:[1-9][0-9]*:[a-f0-9]{64})\z/'],
            'confirmed' => 'required|accepted',
        ]);
        $result = $storage->mutate($request->user(), $data['operation'], $data['items']);
        $message = match ($data['operation']) {
            'trash' => 'Berkas terpilih dipindahkan ke Recycle bin.',
            'restore' => 'Data berhasil dipulihkan. Kantor yang dipulihkan tetap nonaktif sampai diaktifkan kembali.',
            'purge' => 'Data berhasil dihapus permanen dari aplikasi.',
        };

        $response = back()->with('success', $message);
        if ($result['skipped'] !== []) {
            $response->with('warning', $result['processed'].' data dihapus permanen; '.count($result['skipped']).' data dilewati. '.implode(' ', $result['skipped']));
        }

        return $response;
    }

    public function requestAttachment(Request $request, int $id, StorageManager $storage): StreamedResponse
    {
        return $storage->requestFileResponse($storage->recycledRequestFile($request->user(), $id), $request->boolean('preview'));
    }

    public function photo(Request $request, AttendanceEvent $event): Response
    {
        Access::manage($request->user());
        $session = AttendanceSession::findOrFail($event->attendance_session_id);
        abort_unless(Access::scope(Office::withTrashed(), $request->user(), 'id')->whereKey($session->employee_snapshot['office_id'] ?? 0)->exists(), 404);
        $encrypted = DB::table('attendance_event_photos')->where('attendance_event_id', $event->id)->whereNotNull('deleted_at')->value('encrypted_photo');
        abort_unless($encrypted, 404);

        return response(Crypt::decryptString($encrypted))->withHeaders(['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store, private', 'X-Content-Type-Options' => 'nosniff']);
    }
}
