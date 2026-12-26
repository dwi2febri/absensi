<?php

namespace App\Services;

use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Dompdf\FontMetrics;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

class ReportWriter
{
    public function write(User $user, array $filters, string $format, string $path, ?Collection $recap = null): void
    {
        if (($filters['view'] ?? null) === 'breakdown') {
            $this->writeBreakdown($recap ?? app(ReportService::class)->attendanceRecap($user, $filters), $filters, $path);

            return;
        }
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
                $employee['sakit'], $employee['cuti'], $employee['izin'] ?? 0,
                $employee['late_clock_in'], $employee['early_clock_out'], $employee['no_clock_in'], $employee['no_clock_out'],
            ]);
            $headers = ['NIP', 'Pegawai', 'Kantor', 'Hari kerja', 'Kehadiran', 'Absent', 'Sakit', 'Cuti', 'Izin', 'Late Clock In', 'Early Clock Out', 'No Clock In', 'No Clock Out'];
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

    private function writeBreakdown(Collection $rows, array $filters, string $path): void
    {
        $dates = AttendanceBreakdown::dates($filters);
        $identity = AttendanceBreakdown::IDENTITY;
        $totals = AttendanceBreakdown::TOTALS;
        $firstDate = count($identity) + 2;
        $firstTotal = $firstDate + count($dates);
        $lastColumn = Coordinate::stringFromColumnIndex($firstTotal + count($totals) - 1);
        $spreadsheet = new Spreadsheet;
        try {
            $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11)->getColor()->setRGB('24415F');
            $sheet = $spreadsheet->getActiveSheet()->setTitle('Rekap Breakdown');
            $sheet->setShowGridlines(false);
            $sheet->getDefaultRowDimension()->setRowHeight(38);
            $sheet->mergeCells('A1:'.$lastColumn.'1')->setCellValue('A1', 'SEMAR BKK Jateng - Rekap Breakdown Kehadiran');
            $sheet->mergeCells('A2:'.$lastColumn.'2')->setCellValue('A2', $filters['from'].' s.d. '.$filters['to'].(($filters['period_mode'] ?? 'month') === 'range' ? ' | Rentang tanggal' : ' | Cutoff tanggal '.$filters['cutoff_day']));
            $legend = AttendanceBreakdown::legend();
            $sheet->mergeCells('A3:'.$lastColumn.'3')->setCellValue('A3', implode(' | ', array_map(fn (string $code, string $label): string => $code.' = '.$label, array_keys($legend), $legend)));

            foreach (['No', ...array_values($identity)] as $index => $label) {
                $column = Coordinate::stringFromColumnIndex($index + 1);
                $sheet->mergeCells($column.'4:'.$column.'5')->setCellValue($column.'4', $label);
                $sheet->getColumnDimension($column)->setWidth([6, 15, 38, 28, 26, 32, 23, 18, 20, 34][$index]);
            }
            $column = $firstDate;
            foreach (collect($dates)->groupBy('month') as $month => $days) {
                $start = Coordinate::stringFromColumnIndex($column);
                $end = Coordinate::stringFromColumnIndex($column + $days->count() - 1);
                if ($start !== $end) {
                    $sheet->mergeCells($start.'4:'.$end.'4');
                }
                $sheet->setCellValue($start.'4', $month);
                foreach ($days as $date) {
                    $sheet->setCellValueExplicit([$column, 5], (int) $date['day'], DataType::TYPE_NUMERIC);
                    $sheet->getColumnDimensionByColumn($column++)->setWidth(12);
                }
            }
            $sheet->mergeCells(Coordinate::stringFromColumnIndex($firstTotal).'4:'.$lastColumn.'4')
                ->setCellValue([$firstTotal, 4], 'Total (hari)');
            foreach (array_values($totals) as $index => $label) {
                $sheet->setCellValue([$firstTotal + $index, 5], $label);
                $sheet->getColumnDimensionByColumn($firstTotal + $index)->setWidth(18);
            }
            foreach ($rows as $index => $employee) {
                $rowNumber = $index + 6;
                $sheet->getRowDimension($rowNumber)->setRowHeight(38);
                $sheet->getStyle('A'.$rowNumber.':'.$lastColumn.$rowNumber)->getFill()->setFillType('solid')
                    ->getStartColor()->setRGB(substr(AttendanceBreakdown::COLORS[$index % 2 ? 'even' : 'odd'], 1));
                $colorRanges = [];
                $cells = [$index + 1];
                foreach (array_keys($identity) as $field) {
                    $cells[] = $employee[$field] ?? '';
                }
                foreach (array_keys($dates) as $date) {
                    $code = $employee['daily_codes'][$date] ?? '';
                    $color = AttendanceBreakdown::codeColor($code);
                    $column = count($cells) + 1;
                    $lastRange = array_key_last($colorRanges);
                    if ($lastRange !== null && $colorRanges[$lastRange]['color'] === $color) {
                        $colorRanges[$lastRange]['end'] = $column;
                    } else {
                        $colorRanges[] = ['start' => $column, 'end' => $column, 'color' => $color];
                    }
                    $cells[] = $code;
                }
                foreach (array_keys($totals) as $metric) {
                    $cells[] = $employee[$metric];
                }
                foreach ($cells as $indexInRow => $value) {
                    if ($value !== '') {
                        $sheet->setCellValueExplicit([$indexInRow + 1, $index + 6], $value, is_int($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
                    }
                }
                foreach ($colorRanges as $range) {
                    $sheet->getStyle(Coordinate::stringFromColumnIndex($range['start']).$rowNumber.':'.Coordinate::stringFromColumnIndex($range['end']).$rowNumber)
                        ->getFill()->setFillType('solid')->getStartColor()->setRGB(substr($range['color'], 1));
                }
            }
            $sheet->getStyle('A4:'.$lastColumn.'5')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '31869B']],
                'alignment' => ['horizontal' => 'center', 'vertical' => 'center', 'wrapText' => true],
            ]);
            $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(15);
            $sheet->getRowDimension(1)->setRowHeight(28);
            $sheet->getRowDimension(2)->setRowHeight(22);
            $sheet->getRowDimension(3)->setRowHeight(26);
            $sheet->getStyle('A3')->getFont()->setSize(9);
            $sheet->getRowDimension(4)->setRowHeight(26);
            $sheet->getRowDimension(5)->setRowHeight(42);
            $lastRow = max(6, $rows->count() + 5);
            $sheet->getStyle('A6:'.$lastColumn.$lastRow)->getAlignment()->setVertical('center')->setHorizontal('center');
            $sheet->getStyle('C6:F'.$lastRow)->getAlignment()->setHorizontal('left');
            $sheet->getStyle('C6:H'.$lastRow)->getAlignment()->setWrapText(true);
            $sheet->setAutoFilter('A5:'.$lastColumn.($rows->count() + 5));
            $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A3)->setFitToWidth(1)->setFitToHeight(0)
                ->setRowsToRepeatAtTopByStartAndEnd(4, 5)->setPrintArea('A1:'.$lastColumn.$lastRow);
            foreach (array_values($dates) as $index => $date) {
                if ($date['highlight'] === null) {
                    continue;
                }
                $column = Coordinate::stringFromColumnIndex($firstDate + $index);
                $sheet->getStyle($column.'5')->getFill()->setFillType('solid')
                    ->getStartColor()->setRGB(substr($date['highlight'], 1));
                $sheet->getStyle($column.'5')->getFont()->getColor()->setRGB('18263A');
            }
            $sheet->freezePane('D6');
            (new Xlsx($spreadsheet))->save($path);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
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
            ? [0.08, 0.19, 0.14, 0.064, 0.064, 0.05, 0.048, 0.048, 0.047, 0.071, 0.072, 0.06, 0.066]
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
