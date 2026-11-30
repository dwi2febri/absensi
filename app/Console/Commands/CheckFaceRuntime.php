<?php

namespace App\Console\Commands;

use App\Services\FacePhotoMatcher;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class CheckFaceRuntime extends Command
{
    protected $signature = 'face:check';

    protected $description = 'Periksa Python, OpenCV, model wajah, dan pengolahan foto pada server ini';

    public function handle(FacePhotoMatcher $matcher): int
    {
        if (! function_exists('imagecreatefromstring')) {
            $this->error('Ekstensi PHP GD belum aktif.');

            return self::FAILURE;
        }
        if (! $matcher->available()) {
            $this->error('Mesin wajah belum siap. Isi FACE_PHOTO_PYTHON dan FACE_PHOTO_MODELS dengan path Linux server ini. Pastikan kedua berkas model ONNX sudah tersedia dan dapat dibaca oleh pengguna PHP.');

            return self::FAILURE;
        }
        if (! function_exists('proc_open')) {
            $this->error('proc_open dinonaktifkan; PHP tidak dapat menjalankan mesin pencocokan.');

            return self::FAILURE;
        }
        $script = <<<'PY'
import sys
from pathlib import Path
import cv2
cv2.setNumThreads(2)
p = Path(sys.argv[1])
cv2.FaceDetectorYN.create(str(p / 'face_detection_yunet_2023mar.onnx'), '', (320, 320))
cv2.FaceRecognizerSF.create(str(p / 'face_recognition_sface_2021dec.onnx'), '')
print('OpenCV ' + cv2.__version__ + ': kedua model berhasil dimuat.')
PY;
        $process = new Process([config('hadir.face_photo_python'), '-c', $script, config('hadir.face_photo_models')]);
        $process->setTimeout(30);
        try {
            $process->run();
        } catch (\Throwable) {
            $this->error('Python gagal dijalankan. Periksa izin executable dan konfigurasi PHP.');

            return self::FAILURE;
        }
        if (! $process->isSuccessful()) {
            $this->error('OpenCV atau model gagal dimuat: '.trim($process->getErrorOutput()));

            return self::FAILURE;
        }
        $this->info(trim($process->getOutput()));
        $this->info('Pencocokan foto 1:1 siap. Pemeriksaan wajah hidup tidak termasuk.');

        return self::SUCCESS;
    }
}
