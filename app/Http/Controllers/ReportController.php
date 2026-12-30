<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateReport;
use App\Models\AttendanceLocation;
use App\Models\Branch;
use App\Models\Office;
use App\Services\Access;
use App\Services\AttendanceBreakdown;
use App\Services\EmployeeDirectory;
use App\Services\ReportService;
use App\Services\ReportWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function dashboardChart(Request $request, ReportService $reports): JsonResponse
    {
        abort_if($request->user()->role === 'pegawai', 403);
        $filters = $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'branch_id' => 'nullable|integer',
            'office_id' => 'nullable|integer',
            'chart_period' => 'required|in:daily,monthly,yearly',
            'chart' => 'required|in:trend,leave',
            'group' => 'nullable|in:type,gender',
        ]);

        return response()->json($reports->dashboardChart($request->user(), $filters))->header('Cache-Control', 'no-store, private');
    }

    public function exportOffices(Request $request): StreamedResponse
    {
        abort_if($request->user()->role === 'pegawai', 403);
        $filters = $request->validate(['q' => 'nullable|string|max:255', 'location_status' => 'nullable|in:ready,missing,review,inactive']);
        $offices = Access::scope(Office::query(), $request->user(), 'id')->orderBy('code')->get();
        $locations = AttendanceLocation::whereIn('office_id', $offices->modelKeys())->where('assignment_only', false)->orderBy('id')->get()->groupBy('office_id');
        $branches = Branch::whereIn('id', $offices->pluck('branch_id')->filter())->pluck('name', 'id');
        $rows = [['Kode kantor', 'Nama kantor', 'Jenis kantor', 'Cabang induk', 'Alamat', 'Status kantor', 'Status titik absensi', 'Nama titik', 'Latitude', 'Longitude', 'Radius (meter)', 'Status lokasi']];
        $types = ['KP' => 'Kantor pusat', 'KW' => 'Kantor wilayah', 'KC' => 'Kantor cabang', 'KK' => 'Kantor kas'];
        $statuses = ['ready' => 'Titik tersedia', 'missing' => 'Belum ditentukan', 'review' => 'Perlu ditinjau', 'inactive' => 'Lokasi nonaktif'];
        foreach ($offices as $office) {
            $points = $locations->get($office->id, collect());
            $status = ! $office->active ? 'inactive' : ($points->isEmpty() ? 'missing' : ($points->contains('requires_review', true) ? 'review' : ($points->contains('active', true) ? 'ready' : 'inactive')));
            if (! str_contains(mb_strtolower($office->name.' '.$office->code.' '.$office->address), mb_strtolower($filters['q'] ?? '')) || (! empty($filters['location_status']) && $status !== $filters['location_status'])) {
                continue;
            }
            foreach ($points->isEmpty() ? [null] : $points as $point) {
                $rows[] = [$office->code, $office->name, $types[$office->type] ?? $office->type, $office->type === 'KK' ? ($branches[$office->branch_id] ?? '') : '', $office->address, $office->active ? 'Aktif' : 'Nonaktif', $statuses[$status], $point?->name, $point?->latitude, $point?->longitude, (string) $point?->radius_m, $point ? ($point->active ? 'Aktif' : 'Nonaktif') : ''];
            }
        }
        Access::audit($request->user(), 'office.export', 'xlsx', $filters);

        return $this->downloadSpreadsheet($rows, 'Cabang dan kantor', 'cabang-dan-kantor.xlsx');
    }

    public function exportEmployees(Request $request, EmployeeDirectory $directory): StreamedResponse
    {
        abort_if($request->user()->role === 'pegawai', 403);
        $filters = $request->validate(EmployeeDirectory::FILTER_RULES);
        $rows = $directory->exportRows($request->user(), $filters);
        Access::audit($request->user(), 'employee.export', 'xlsx', ['rows' => count($rows)]);

        return $this->downloadSpreadsheet([
            ['Nama pegawai', 'NIP', 'ID SIMPEG', 'Kode penempatan', 'Penempatan', 'Jabatan', 'Unit kerja', 'Level', 'Grup jabatan', 'Nomor telepon', 'Email', 'Lokasi diizinkan', 'Status'],
            ...$rows,
        ], 'Data pegawai', 'data-pegawai-'.today('Asia/Jakarta')->toDateString().'.xlsx');
    }

    private function downloadSpreadsheet(array $rows, string $title, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows, $title): void {
            $spreadsheet = new Spreadsheet;
            try {
                $sheet = $spreadsheet->getActiveSheet()->setTitle($title);
                foreach ($rows as $index => $row) {
                    foreach ($row as $column => $value) {
                        $sheet->setCellValueExplicit([$column + 1, $index + 1], is_int($value) ? $value : (string) $value, is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                    }
                }
                $lastColumn = $sheet->getHighestColumn();
                $sheet->getStyle('A1:'.$lastColumn.'1')->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
                $sheet->getStyle('A1:'.$lastColumn.'1')->getFill()->setFillType('solid')->getStartColor()->setARGB('FF124684');
                $sheet->freezePane('A2');
                $sheet->setAutoFilter('A1:'.$lastColumn.count($rows));
                foreach (range('A', $lastColumn) as $column) {
                    $sheet->getColumnDimension($column)->setAutoSize(true);
                }
                (new Xlsx($spreadsheet))->save('php://output');
            } finally {
                $spreadsheet->disconnectWorksheets();
            }
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store']);
    }

    public function export(Request $r, ReportService $reports, ReportWriter $writer): Response
    {
        abort_if($r->user()->role === 'pegawai', 403);
        $breakdown = $r->input('view') === 'breakdown';
        $data = $r->validate(['from' => ($breakdown ? 'required_if:period_mode,range|nullable' : 'required').'|date_format:Y-m-d', 'to' => ($breakdown ? 'required_if:period_mode,range|nullable' : 'required').'|date_format:Y-m-d|after_or_equal:from', 'office_id' => 'nullable|integer', 'similarity_range' => 'nullable|integer|in:0,25,50,75', 'branch_id' => 'nullable|integer', 'work_unit' => 'nullable|string|max:255', 'status' => 'nullable|in:hadir,terlambat,alpha', 'q' => 'nullable|string|max:100', 'view' => 'nullable|in:recap,breakdown', 'period_mode' => 'nullable|in:month,range', 'period_month' => 'nullable|date_format:Y-m', 'breakdown_codes' => 'nullable|in:single,all', 'breakdown_code' => ['nullable', 'string', 'max:12', 'regex:/^(?:-|[A-Z][A-Z0-9]{0,11})$/D'], 'format' => $breakdown ? 'required|in:xlsx' : 'required|in:xlsx,pdf,csv']);
        if ($breakdown) {
            $data = AttendanceBreakdown::period($data);
        }
        $recap = in_array($data['view'] ?? null, ['recap', 'breakdown'], true) ? $reports->attendanceRecap($r->user(), $data) : null;
        $export = [
            'user_id' => $r->user()->id,
            'format' => $data['format'],
            'filters' => json_encode($data),
            'office_ids' => json_encode($reports->offices($r->user(), $data)),
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if ($recap !== null ? $recap->count() > 5000 : $reports->attendanceExceeds($r->user(), $data, 5000)) {
            $id = DB::table('report_exports')->insertGetId([...$export, 'status' => 'pending']);
            GenerateReport::dispatch($id);

            return redirect()->route('admin.page', ['page' => 'attendance', ...collect($data)->except('format')->all()])->with('success', 'Laporan besar masuk antrean. Unduhan tersedia 24 jam setelah permintaan.');
        }
        $disk = Storage::disk('local');
        $disk->makeDirectory('reports');
        $path = 'reports/'.Str::uuid().'.'.$data['format'];
        try {
            $writer->write($r->user(), $data, $data['format'], $disk->path($path), $recap);
            DB::transaction(function () use ($r, $data, $export, $path): void {
                DB::table('report_exports')->insert([...$export, 'status' => 'ready', 'path' => $path]);
                Access::audit($r->user(), 'report.export', $data['format'], $data);
            });
        } catch (\Throwable $exception) {
            $disk->delete($path);
            throw $exception;
        }

        return response()->download($disk->path($path), $this->downloadName($data, $data['format']), ['Cache-Control' => 'private, no-store']);
    }

    public function download(Request $r, int $id): StreamedResponse
    {
        abort_if($r->user()->role === 'pegawai', 403);
        $export = DB::table('report_exports')->where('id', $id)->where('user_id', $r->user()->id)->first();
        abort_unless($export && $export->status === 'ready' && $export->path && now()->lt($export->expires_at), 404);
        foreach (json_decode($export->office_ids, true) as $officeId) {
            Access::office($r->user(), $officeId);
        }

        $disk = Storage::disk('local');
        abort_unless($disk->exists($export->path), 404);

        return $disk->download($export->path, $this->downloadName(json_decode($export->filters, true), $export->format), ['Cache-Control' => 'private, no-store']);
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        abort_if($request->user()->role === 'pegawai', 403);
        $export = DB::table('report_exports')->where('id', $id)->where('user_id', $request->user()->id)->where('status', 'ready')->first();
        abort_unless($export, 404);
        if ($export->path) {
            abort_unless(Storage::disk('local')->delete($export->path), 500, 'File laporan gagal dihapus. Silakan coba lagi.');
        }
        DB::transaction(function () use ($request, $export): void {
            DB::table('report_exports')->where('id', $export->id)->where('user_id', $request->user()->id)->delete();
            Access::audit($request->user(), 'report.delete', (string) $export->id, ['format' => $export->format]);
        });

        return back()->with('success', 'Riwayat unduhan laporan berhasil dihapus.');
    }

    private function downloadName(array $filters, string $format): string
    {
        $name = match ($filters['view'] ?? null) {
            'breakdown' => 'rekap-breakdown',
            'recap' => 'rekap-kehadiran',
            default => 'kehadiran',
        };
        if (in_array($format, ['xlsx', 'pdf'], true) && isset($filters['from'], $filters['to'])) {
            $name .= '-'.$filters['from'].'_sd_'.$filters['to'];
        }

        return $name.'.'.$format;
    }
}
