<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\AttendanceRequestImport;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceRequestImportController extends Controller
{
    public function template(Request $request): StreamedResponse
    {
        Access::manage($request->user());

        return response()->streamDownload(function (): void {
            $book = new Spreadsheet;
            $sheet = $book->getActiveSheet()->setTitle('Impor Pengajuan');
            $sheet->fromArray(AttendanceRequestImport::HEADERS);
            $sheet->getStyle('A1:N1')->getFont()->setBold(true);
            $sheet->freezePane('A2');
            $sheet->getDefaultColumnDimension()->setWidth(24);
            $sheet->getStyle('A:N')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            (new Xlsx($book))->save('php://output');
            $book->disconnectWorksheets();
        }, 'template-impor-pengajuan.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public function store(Request $request, AttendanceRequestImport $import): JsonResponse
    {
        $actor = $request->user();
        Access::manage($actor);
        $data = $request->validate([
            'file' => ['required', 'file', 'extensions:xlsx', 'mimes:xlsx', 'max:20480'],
            'preview_token' => ['nullable', 'string', 'max:1024'],
            'reimport_existing' => ['sometimes', 'boolean'],
        ]);
        $file = $data['file'];
        $reimportExisting = (bool) ($data['reimport_existing'] ?? false);
        $fingerprint = 'request-import:'.$actor->id.':'.hash_file('sha256', $file->getPathname()).':'.(int) $reimportExisting;
        $token = $data['preview_token'] ?? null;
        $confirmedPlan = null;
        if ($token !== null) {
            try {
                $payload = Crypt::decryptString($token);
            } catch (DecryptException) {
                $payload = '';
            }
            if (! str_starts_with($payload, $fingerprint.':')) {
                throw ValidationException::withMessages(['file' => 'Pratinjau tidak cocok dengan file. Buat pratinjau baru.']);
            }
            $confirmedPlan = substr($payload, strlen($fingerprint) + 1);
        }

        $result = $import->process($actor, $file, $confirmedPlan, $reimportExisting);
        $plan = $result['fingerprint'];
        unset($result['fingerprint']);

        return response()->json([
            ...$result,
            'applied' => $token !== null,
            'preview_token' => $token === null && $result['ready'] > 0 ? Crypt::encryptString($fingerprint.':'.$plan) : null,
        ]);
    }
}
