<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateReport;
use App\Services\Access;
use App\Services\ReportService;
use App\Services\ReportWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function export(Request $r, ReportService $reports, ReportWriter $writer): Response
    {
        abort_if($r->user()->role === 'pegawai', 403);
        $data = $r->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from', 'office_id' => 'nullable|integer', 'similarity_range' => 'nullable|integer|in:0,25,50,75', 'branch_id' => 'nullable|integer', 'status' => 'nullable|in:hadir,terlambat,alpha', 'q' => 'nullable|string|max:100', 'view' => 'nullable|in:recap', 'format' => 'required|in:xlsx,pdf,csv']);
        $recap = ($data['view'] ?? null) === 'recap' ? $reports->attendanceRecap($r->user(), $data) : null;
        if ($recap !== null ? $recap->count() > 5000 : $reports->attendanceExceeds($r->user(), $data, 5000)) {
            $id = DB::table('report_exports')->insertGetId(['user_id' => $r->user()->id, 'format' => $data['format'], 'filters' => json_encode($data), 'office_ids' => json_encode($reports->offices($r->user(), $data)), 'status' => 'pending', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
            GenerateReport::dispatch($id);

            return redirect()->route('admin.page', ['page' => 'attendance', ...collect($data)->except('format')->all()])->with('success', 'Laporan besar masuk antrean. Unduhan tersedia 24 jam setelah permintaan.');
        }
        Storage::disk('local')->makeDirectory('reports');
        $path = Storage::disk('local')->path('reports/'.Str::uuid().'.'.$data['format']);
        $writer->write($r->user(), $data, $data['format'], $path, $recap);
        Access::audit($r->user(), 'report.export', $data['format'], $data);

        return response()->download($path, ($recap !== null ? 'rekap-kehadiran.' : 'kehadiran.').$data['format'])->deleteFileAfterSend(true);
    }

    public function download(Request $r, int $id): StreamedResponse
    {
        $export = DB::table('report_exports')->where('id', $id)->where('user_id', $r->user()->id)->first();
        abort_unless($export && $export->status === 'ready' && now()->lt($export->expires_at), 404);
        foreach (json_decode($export->office_ids, true) as $officeId) {
            Access::office($r->user(), $officeId);
        }

        return Storage::disk('local')->download($export->path, ((json_decode($export->filters, true)['view'] ?? null) === 'recap' ? 'rekap-kehadiran.' : 'kehadiran.').$export->format);
    }
}
