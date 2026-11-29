# HADIR BKK Jateng

Aplikasi admin absensi Laravel dengan dashboard React/Inertia dan REST API `/api/v1` untuk aplikasi iOS/Android. Desain mengikuti referensi teal?navy yang diberikan. Seluruh angka dashboard berasal dari database; tidak ada pegawai atau transaksi contoh pada database aplikasi.

## Menjalankan di Laragon

MySQL lokal sudah disiapkan pada database `absensi_hadir`. SQL kantor telah diimpor: 28 cabang, 106 kantor kas, 4 kantor wilayah, dan 1 kantor pusat. Source tetap berada di `C:\laragon\www\absensi`.

```powershell
.\serve.bat
```

Buka `http://127.0.0.1:8766/login`. Akun awal lokal tercatat di `storage/app/private/setup-account.txt`; file ini privat dan diabaikan Git. Tidak ada password default di source. Laragon virtual host dapat diarahkan ke folder `public`; akses subdirektori `/absensi/public` belum didukung navigasi frontend yang menggunakan path dari root domain.

Launcher lokal memakai port 8766 karena port 8000 digunakan proyek lain. OPCache CLI dinonaktifkan pada launcher untuk menghindari cache kode antarproyek di konfigurasi PHP lokal. Alternatif perintah: `php -d opcache.enable_cli=0 -S 127.0.0.1:8766 -t public public/router.php`.

Build frontend sudah tersedia di `public/build`. Untuk pengembangan frontend, jalankan `npm run dev` pada terminal lain. Untuk ekspor besar jalankan worker:

```powershell
php artisan queue:work --tries=1 --timeout=600
php artisan schedule:work
```

## Instalasi baru

PHP 8.4+, ekstensi PDO MySQL, mbstring, XML, GD, ZIP, fileinfo; Composer dan Node.js diperlukan. Versi yang benar-benar digunakan: PHP 8.4.27, Composer 2.8.12, Node 24.15.0, MySQL 8.4.3, Laravel 13.44.1, Inertia Laravel 3.8.0 / React 3.11.0, React 19.3.1, TypeScript 7.0.2, Tailwind 4.3.5, Vite 8.4.0, Sanctum 4.5.0. Lockfile mengunci versi dependensi.

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
# Buat database MySQL baru; isi DB_* sesuai lingkungan Anda.
php artisan migrate --seed
npm ci
npm run build
php artisan hadir:admin admin@example.com --name="Admin SDM"
```

Perintah admin meminta password minimal 12 karakter. Jangan menggunakan `--local-setup` di produksi. `migrate --seed` tidak menghapus data; jangan gunakan `migrate:fresh` pada database yang berisi data penting.

## Fitur yang tersedia

- Login admin berbasis session/CSRF; API mobile dengan token kedaluwarsa 30 hari dan pencabutan token.
- Struktur KP/KW/KC/KK berdasarkan SQL asli, edit kantor, beberapa titik absensi per kantor, koordinat/radius dengan input dan Google Maps interaktif (klik peta atau geser pin).
- Pegawai dari SIMPEG melalui HTTP snapshot atau MySQL baca-saja, riwayat penempatan, penugasan lokasi individu/massal/sementara, izin masuk/pulang dan pencabutan akses.
- Shift, penugasan jadwal, hari libur, shift lintas tengah malam.
- API absensi dengan validasi server: GPS, radius seluruh lokasi yang diizinkan, pemilihan titik terdekat yang cocok, challenge biometrik, idempotensi, snapshot pegawai/lokasi/jadwal, serta transaksi/unique constraints.
- Pengajuan cuti/sakit/izin/lembur/klaim/koreksi, approver ditentukan server, keputusan tunggal, larangan approval sendiri, saldo/ledger cuti dengan locking.
- Koreksi memperbarui sesi efektif dan audit; event absensi asli tetap dipertahankan.
- Dokumen privat, pengumuman per kantor, notifikasi in-app melalui API.
- Lima peran tetap, cakupan per kantor untuk kepala cabang/approver/Admin SDM, audit aktivitas. Pengelolaan akun hanya Super Admin.
- Laporan transaksi harian/bulanan dengan filter periode/cabang/kantor/status, Excel/PDF/CSV. Lebih dari 5.000 sesi diproses lewat antrean; file privat, unduhan khusus pemilik, URL bertanda tangan dan masa berlaku 24 jam.

Tidak ada fitur penggajian.

## Urutan konfigurasi operasional

1. Hubungkan SIMPEG sesuai [panduan integrasi](docs/SIMPEG.md), lalu jalankan `php artisan simpeg:sync`.
2. Isi koordinat kantor berdasarkan lokasi sebenarnya. SQL sumber tidak menyediakan koordinat; tidak ada lokasi GPS yang dibuat otomatis.
3. Buat akun dan hubungkan ke pegawai SIMPEG. Tentukan cakupan kantor kepala cabang/approver. Lokasi aktif dan sudah disetujui pada kantor penempatan otomatis diizinkan. Penugasan manual dipakai untuk lokasi tambahan dan pembatasan izin masuk/pulang.
4. Tugaskan lokasi dan jadwal pegawai, Jatah cuti default 10 hari per pegawai per tahun disiapkan saat sinkronisasi. Penyesuaian individual tersedia pada modal Saldo cuti.
5. Pilih dan hubungkan provider wajah/liveness sesuai [kontrak provider](docs/FACE-PROVIDER.md), hubungkan pendaftaran wajah mandiri saat login pertama, dan uji SDK Android/iOS terhadap provider sebenarnya.
6. Integrasikan aplikasi iOS memakai [OpenAPI](docs/openapi.json) dan [panduan iOS](docs/IOS.md).

Dokumentasi OpenAPI juga tersedia setelah login melalui `/docs/openapi`. Skema relasi utama: [ERD](docs/ERD.md). Contoh konfigurasi server: [deployment](docs/DEPLOYMENT.md).

## Pengujian

```powershell
php artisan test --compact
npm run typecheck
npm run build
php -d opcache.enable_cli=0 vendor/bin/pint --format agent
```

Suite memakai SQLite memory secara default. MySQL diuji pada `absensi_hadir_test` yang terpisah; jangan pernah menimpa DB_DATABASE dengan database operasional saat menjalankan tes. Laravel akan melakukan refresh skema pada database uji.

Hasil dan batas verifikasi dicatat di [VALIDATION.md](docs/VALIDATION.md).

## Status integrasi dan batas implementasi

Koneksi SIMPEG MySQL lokal sudah disamakan dengan SIMSTOK dan berhasil mengimpor 1.467 pegawai dengan jabatan aktif. Identitas yang ditampilkan pada halaman Pegawai adalah id_peg/ID SIMPEG; pemetaan kolom NIP resmi tetap perlu disesuaikan jika digunakan. Adapter HTTP membutuhkan penyesuaian jika API sumber menggunakan pagination/kontrak berbeda.

Provider biometrik/SDK mobile belum diberikan. Absensi sengaja mengembalikan 503 ketika provider belum siap; tidak ada bypass atau skor dummy. Lisensi model, kualitas wajah/liveness nyata, retensi data provider, dan biaya belum dapat dinilai.

Source ini mencakup admin dan backend, bukan aplikasi iOS/IPA. Belum ada push APNs, device attestation, lampiran per pengajuan/klaim rinci per item, export rekap semua jenis pengajuan/lokasi, permission granular yang dapat diedit, atau report ketidakhadiran historis berdasarkan status kepegawaian di masa lalu. Dashboard belum absen berarti pegawai aktif yang belum memiliki transaksi/pengajuan disetujui pada hari terpilih, termasuk pegawai yang belum diberi jadwal. Laporan transaksi memakai snapshot historis; angka populasi pegawai dashboard memakai data aktif SIMPEG saat laporan dibuka.

Peta memakai Maps JavaScript API dengan browser key di GOOGLE_MAPS_BROWSER_KEY. Aktifkan API dan billing Google Cloud, lalu batasi key ke Maps JavaScript API dan HTTP referrer aplikasi. Key browser tetap terlihat pada request peta sehingga pembatasan domain harus dikonfigurasi. Gunakan Map ID sendiri melalui GOOGLE_MAPS_MAP_ID untuk produksi; DEMO_MAP_ID hanya untuk pengembangan. Tombol Gunakan lokasi saya memakai navigator.geolocation, bukan Google Geolocation API. Input koordinat tetap dapat digunakan tanpa peta. Backend/build/tests sudah diverifikasi; pemeriksaan tampilan browser dan responsif secara visual belum dapat diselesaikan karena alat browser gagal pada setup sandbox.


## Saldo cuti tahunan

Jatah default 10 hari per pegawai per tahun. Tabel Pegawai dan modal Saldo cuti menampilkan tahun, jatah, hari disetujui/terpakai, sisa, serta pengajuan menunggu. Tahun dapat dipilih melalui dropdown. Pengajuan menunggu dan ditolak tidak mengurangi saldo; persetujuan mengurangi saldo dalam transaksi.

`php artisan leave:initialize` membuat saldo tahun Asia/Jakarta saat ini bagi pegawai yang belum memiliki saldo. Tambahkan argumen tahun, misalnya `php artisan leave:initialize 2027`, bila ingin menyiapkan tahun tertentu. Perintah tidak mereset saldo yang sudah digunakan. Scheduler Laravel menjadwalkannya setiap 1 Januari pukul 00.05 WIB; worker scheduler/cron harus aktif. Bila belum diinisialisasi, ringkasan dan persetujuan tetap menggunakan kebijakan default 10 hari; pembuatan saldo terjadi saat persetujuan pertama, bukan pada GET.

Tahun dihitung terpisah tanpa carry-over. Penyesuaian jatah oleh Admin SDM/Super Admin tidak boleh lebih kecil dari cuti yang sudah disetujui dan tercatat dalam audit. Pegawai baru dari sinkronisasi SIMPEG otomatis memperoleh saldo tahun berjalan. API iOS: GET /api/v1/me/leave-balance?year=2026.
