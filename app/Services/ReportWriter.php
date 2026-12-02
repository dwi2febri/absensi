<?php

namespace App\Services;

use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ReportWriter
{
    public function write(User $user, array $filters, string $format, string $path, ?Collection $recap = null): void
    {
        $rows = app(ReportService::class)->attendanceRows($user, $filters)->map(fn ($s) => [$s->work_date, $s->employee_snapshot['nip'], $s->employee_snapshot['name'], $s->employee_snapshot['office_name'], $s->check_in_at?->setTimezone('Asia/Jakarta')->format('d-m-Y H:i:s'), $s->check_out_at?->setTimezone('Asia/Jakarta')->format('d-m-Y H:i:s'), $s->status === 'alpha' ? 'Alpha' : $s->status, $s->late_minutes, $s->early_minutes, $s->status === 'alpha' ? 'Ya' : '']);
        $headers = ['Tanggal', 'NIP', 'Pegawai', 'Kantor', 'Masuk WIB', 'Pulang WIB', 'Status', 'Terlambat (menit)', 'Pulang awal (menit)', 'Alpha'];
        if (($filters['view'] ?? null) === 'recap') {
            $rows = ($recap ?? app(ReportService::class)->attendanceRecap($user, $filters))->map(fn (array $employee) => [
                $employee['nip'], $employee['name'], $employee['office_name'], $employee['absent'], $employee['late_clock_in'],
                $employee['early_clock_out'], $employee['no_clock_in'], $employee['no_clock_out'], $employee['sakit'], $employee['cuti'],
            ]);
            $headers = ['NIP', 'Pegawai', 'Kantor', 'Absent', 'Late Clock In', 'Early Clock Out', 'No Clock In', 'No Clock Out', 'Sakit', 'Cuti'];
        }
        if ($format === 'pdf') {
            Pdf::loadView('report', ['rows' => $rows, 'headers' => $headers, 'filters' => $filters])->setPaper('a4', 'landscape')->save($path);

            return;
        }
        if ($format === 'csv') {
            $stream = fopen($path, 'w');
            fputcsv($stream, $headers, ',', '"', '');
            foreach ($rows as $row) {
                fputcsv($stream, array_map(fn ($v) => is_string($v) && preg_match('/^[=+@-]/', $v) ? "'".$v : $v, $row), ',', '"', '');
            }
            fclose($stream);

            return;
        }
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        foreach ([$headers, ...$rows->all()] as $i => $row) {
            foreach ($row as $j => $value) {
                $sheet->setCellValueExplicit([$j + 1, $i + 1], is_int($value) ? $value : (string) $value, is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
            }
        }
        $sheet->getStyle('A1:J1')->getFont()->setBold(true);
        foreach (range('A', 'J') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        (new Xlsx($spreadsheet))->save($path);
    }
}
