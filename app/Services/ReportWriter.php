<?php

namespace App\Services;

use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\FontMetrics;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

class ReportWriter
{
    public function write(User $user, array $filters, string $format, string $path, ?Collection $recap = null): void
    {
        $rows = app(ReportService::class)->attendanceRows($user, $filters)->map(fn ($s) => [
            $s->work_date, $s->employee_snapshot['nip'] ?? '', $s->employee_snapshot['name'] ?? '', $s->employee_snapshot['office_name'] ?? '',
            $s->check_in_at?->setTimezone('Asia/Jakarta')->format('d-m-Y H:i:s'), $s->check_out_at?->setTimezone('Asia/Jakarta')->format('d-m-Y H:i:s'),
            $s->status === 'alpha' ? 'Alpha' : $s->status, $s->late_minutes, $s->early_minutes, $s->status === 'alpha' ? 'Ya' : '',
        ]);
        $headers = ['Tanggal', 'NIP', 'Pegawai', 'Kantor', 'Masuk WIB', 'Pulang WIB', 'Status', 'Terlambat (menit)', 'Pulang awal (menit)', 'Alpha'];
        $isRecap = ($filters['view'] ?? null) === 'recap';
        if ($isRecap) {
            $rows = ($recap ?? app(ReportService::class)->attendanceRecap($user, $filters))->map(fn (array $employee) => [
                $employee['nip'], $employee['name'], $employee['office_name'], $employee['work_days'], $employee['attendance_days'], $employee['absent'],
                $employee['sakit'], $employee['cuti'], $employee['izin'] ?? 0, $employee['unrecorded'] ?? 0,
                $employee['late_clock_in'], $employee['early_clock_out'], $employee['no_clock_in'], $employee['no_clock_out'],
            ]);
            $headers = ['NIP', 'Pegawai', 'Kantor', 'Hari kerja', 'Kehadiran', 'Absent', 'Sakit', 'Cuti', 'Izin', 'Belum tercatat', 'Late Clock In', 'Early Clock Out', 'No Clock In', 'No Clock Out'];
        }
        if ($format === 'pdf') {
            $this->writePdf($rows, $headers, $filters, $path, $isRecap);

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
        $lastColumn = $sheet->getHighestColumn();
        $sheet->getStyle('A1:'.$lastColumn.'1')->getFont()->setBold(true);
        foreach (range('A', $lastColumn) as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        (new Xlsx($spreadsheet))->save($path);
    }

    private function writePdf(iterable $rows, array $headers, array $filters, string $path, bool $isRecap): void
    {
        $pdf = Pdf::getDomPDF()->setPaper('a4', 'landscape');
        $canvas = $pdf->getCanvas();
        $metrics = $pdf->getFontMetrics();
        $normal = $metrics->getFont('DejaVu Sans');
        $bold = $metrics->getFont('DejaVu Sans', 'bold');
        $ink = [0.07, 0.13, 0.22];
        $line = [0.80, 0.84, 0.87];
        $margin = 28;
        $bodyWidth = $canvas->get_width() - 2 * $margin;
        $bottom = $canvas->get_height() - 40;
        $columnFractions = $isRecap
            ? [0.07, 0.17, 0.12, 0.059, 0.064, 0.05, 0.048, 0.048, 0.047, 0.077, 0.071, 0.072, 0.05, 0.054]
            : [0.09, 0.085, 0.145, 0.13, 0.1375, 0.1375, 0.065, 0.08, 0.08, 0.05];
        $widths = array_map(fn (float $fraction): float => $fraction * $bodyWidth, $columnFractions);
        $title = 'SEMAR BKK Jateng - '.($isRecap ? 'Rekap kehadiran per pegawai' : 'Laporan kehadiran');
        $canvas->add_info('Title', $title);

        $drawRow = function (array $cells, float $y, float $height, string $font) use ($canvas, $widths, $margin, $bodyWidth, $ink, $line): void {
            $x = $margin;
            foreach ($cells as $column => $lines) {
                $canvas->line($x, $y, $x, $y + $height, $line, 0.5);
                foreach ($lines as $index => $text) {
                    $canvas->text($x + 5, $y + 4 + 10 * $index, $text, $font, 8, $ink);
                }
                $x += $widths[$column];
            }
            $canvas->line($x, $y, $x, $y + $height, $line, 0.5);
            $canvas->line($margin, $y + $height, $margin + $bodyWidth, $y + $height, $line, 0.5);
        };

        $headerCells = [];
        foreach ($headers as $column => $header) {
            $headerCells[] = $this->pdfCellLines($header, $metrics, $bold, $widths[$column] - 10);
        }
        $headerHeight = 10 * max(array_map(count(...), $headerCells)) + 8;
        $drawHeading = function () use ($canvas, $title, $filters, $margin, $bodyWidth, $ink, $normal, $bold, $headerCells, $headerHeight, $drawRow): float {
            $canvas->text($margin, 23, $title, $bold, 15, $ink);
            $canvas->text($margin, 47, $filters['from'].' — '.$filters['to'].' · Waktu Asia/Jakarta', $normal, 9, $ink);
            $canvas->filled_rectangle($margin, 66, $bodyWidth, $headerHeight, [0.90, 0.94, 0.94]);
            $drawRow($headerCells, 66, $headerHeight, $bold);

            return 66 + $headerHeight;
        };

        $y = $drawHeading();
        $hasRows = false;
        foreach ($rows as $row) {
            $hasRows = true;
            $cells = [];
            foreach ($row as $column => $value) {
                $cells[] = $this->pdfCellLines((string) $value, $metrics, $normal, $widths[$column] - 10);
            }
            $height = 10 * max(array_map(count(...), $cells)) + 8;
            if ($y + $height > $bottom) {
                $canvas->new_page();
                $y = $drawHeading();
            }
            $drawRow($cells, $y, $height, $normal);
            $y += $height;
        }
        if (! $hasRows) {
            $canvas->text($margin + 5, $y + 5, 'Tidak ada catatan pada periode ini.', $normal, 8, $ink);
        }

        if ($isRecap) {
            $canvas->page_text($margin, $bottom + 7, 'Satuan: hari. Sakit dan Cuti dari pengajuan disetujui pada hari kerja hingga hari ini. Absent dihitung setelah pergantian hari; No Clock In termasuk Absent.', $normal, 7, $ink);
        }
        $canvas->page_text($canvas->get_width() - 94, $bottom + 7, '{PAGE_NUM} / {PAGE_COUNT}', $normal, 8, $ink);
        if (file_put_contents($path, $canvas->output()) === false) {
            throw new RuntimeException('PDF laporan kehadiran gagal disimpan.');
        }
    }

    /** @return list<string> */
    private function pdfCellLines(string $text, FontMetrics $metrics, string $font, float $width): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        $lines = [];
        while ($metrics->getTextWidth($text, $font, 8) > $width) {
            $length = 1;
            while ($metrics->getTextWidth(mb_substr($text, 0, $length + 1), $font, 8) <= $width) {
                $length++;
            }
            $separator = mb_strrpos(mb_substr($text, 0, $length + 1), ' ');
            $length = $separator ?: $length;
            $lines[] = rtrim(mb_substr($text, 0, $length));
            $text = ltrim(mb_substr($text, $length));
        }
        $lines[] = $text;

        return $lines;
    }
}
