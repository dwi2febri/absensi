# Validasi implementasi

Dilakukan pada 28 November 2026 di workspace lokal Laragon.

- Migrasi aplikasi MySQL 8.4.3 berhasil pada database baru absensi_hadir.
- Seeder kantor membaca 139 baris sumber. Tes membuktikan impor ulang tidak menggandakan data, 28 cabang, kode nol di depan tetap utuh, kantor (off) nonaktif, dan tidak ada koordinat rekaan.
- `php artisan test --compact`: 39 tes / 189 assertion lulus pada SQLite memory.
- Suite 39 tes / 189 assertion juga lulus pada MySQL terisolasi absensi_hadir_test. Koneksi baca-saja ke SIMPEG produksi belum diuji; identifier konfigurasi yang berbahaya ditolak sebelum membuka koneksi.
- `npm run typecheck` lulus.
- `npm run build` lulus, bundle dipecah antara login/admin; tidak ada peringatan chunk >500 KB pada build akhir.
- Laravel Pint dijalankan dengan opcache CLI dimatikan karena cache PHAR lokal merujuk proyek lain. `--dirty` tidak tersedia karena folder ini belum merupakan repository Git; formatter penuh dijalankan.

Cakupan tes: autentikasi API, impor kantor, 1/2/3 lokasi, absensi lokasi kedua/ketiga, lokasi nonaktif/kedaluwarsa/tidak ditugaskan, izin aksi, GPS buruk/tua, radius bertumpang tindih, pemilihan lokasi terdekat yang diizinkan, idempotensi, check-in ganda, lokasi pulang berbeda/kebijakan sama, shift lintas hari, wajah tidak cocok/liveness gagal dan challenge dipakai ulang, provider belum diatur, pembatasan role/cakupan, persetujuan cuti satu kali dan saldo kurang, larangan approval sendiri, penugasan overlap, sinkronisasi SIMPEG HTTP dan riwayat, rendering respons semua halaman admin, ekspor dibatasi cakupan, penghitungan cuti sesuai jadwal/libur, login/logout token, laporan privat melalui job dan signed URL, serta koreksi yang mempertahankan event awal.

Tes provider HTTP menggunakan Laravel Http fake. Koneksi SIMPEG/wajah produksi, SDK iOS, tes beban dan balapan proses bersamaan, worker produksi/Redis, browser visual/responsif, serta deployment aaPanel belum diverifikasi. Alat browser gagal memulai kernel dengan pesan `windows sandbox failed: helper_unknown_error: setup refresh had errors`. Pemeriksaan HTTP pada port 8766 berhasil: login akun lokal terautentikasi, dashboard/kantor/pegawai/pengajuan/jadwal/dokumen/pengaturan/laporan dan OpenAPI memberikan 200. Port 8000 ternyata digunakan SIMSTOK; launcher HADIR memakai 8766 dan mematikan OPCache CLI. Hasil HTTP ini tidak dianggap sebagai validasi visual.
