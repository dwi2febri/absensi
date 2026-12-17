<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\AttendanceImport;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceImportController extends Controller
{
    public function template(Request $request): StreamedResponse
    {
        Access::manage($request->user());

        return response()->streamDownload(function (): void {
            $book = new Spreadsheet;
            $sheet = $book->getActiveSheet()->setTitle('Impor Kehadiran');
            $sheet->fromArray(AttendanceImport::HEADERS);
            $sheet->getStyle('A1:D1')->getFont()->setBold(true);
            $sheet->freezePane('A2');
            foreach (['A' => 20, 'B' => 22, 'C' => 20, 'D' => 26] as $column => $width) {
                $sheet->getColumnDimension($column)->setWidth($width);
                $sheet->getStyle($column.':'.$column)->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            }
            (new Xlsx($book))->save('php://output');
            $book->disconnectWorksheets();
        }, 'template-impor-kehadiran.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function store(Request $request, AttendanceImport $import): JsonResponse
    {
        $actor = $request->user();
        Access::manage($actor);
        $data = $request->validate([
            'file' => ['required', 'file', 'extensions:csv,xlsx', 'mimes:csv,txt,xlsx', 'max:20480'],
            'preview_token' => ['nullable', 'string', 'max:1024'],
            'record_without_times' => ['sometimes', 'boolean'],
            'include_approved_leave' => ['sometimes', 'boolean'],
            'corrections' => ['sometimes', 'array', 'max:100'],
            'corrections.*' => ['required', 'string', 'max:19'],
        ]);
        $file = $data['file'];
        $recordWithoutTimes = (bool) ($data['record_without_times'] ?? false);
        $includeApprovedLeave = (bool) ($data['include_approved_leave'] ?? false);
        $corrections = $data['corrections'] ?? [];
        ksort($corrections);
        $fingerprint = $actor->id.':'.hash_file('sha256', $file->getPathname()).':'.hash('sha256', serialize([
            $recordWithoutTimes, $includeApprovedLeave, $corrections,
        ]));
        $token = $data['preview_token'] ?? null;
        if ($token !== null) {
            try {
                $preview = Crypt::decryptString($token);
            } catch (DecryptException) {
                $preview = '';
            }
            if (! hash_equals($fingerprint, $preview)) {
                throw ValidationException::withMessages(['file' => 'Pratinjau tidak cocok dengan file atau opsi impor. Buat pratinjau ulang.']);
            }
        }

        return response()->json([
            ...$import->process($actor, $file, $token !== null, $recordWithoutTimes, $includeApprovedLeave, $corrections),
            'applied' => $token !== null,
            'preview_token' => $token === null ? Crypt::encryptString($fingerprint) : null,
        ]);
    }
}
