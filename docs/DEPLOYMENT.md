# Deployment Linux / aaPanel

Belum ada deployment produksi yang dilakukan. Gunakan source Laravel ini di server PHP/MySQL, bukan hosting file statis. Document root wajib mengarah ke `public/`.

1. Pasang PHP 8.4+ dengan PDO MySQL, mbstring, XML, GD, ZIP, fileinfo; MySQL, Redis, Composer, Node untuk build, Nginx/PHP-FPM.
2. Salin source dan install `composer install --no-dev --optimize-autoloader`, lalu `npm ci && npm run build`. Salin hasil public/build bila build dilakukan pada mesin lain.
3. Isi `.env`, `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://domain-organisasi`, `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`. Buat APP_KEY sekali dan simpan aman. Gunakan akun MySQL aplikasi khusus; SIMPEG memakai akun SELECT terpisah.
4. Buat database kosong lalu `php artisan migrate --seed --force`. OfficeSeeder tidak menimpa kantor yang sudah diedit. Buat admin dengan `php artisan hadir:admin email-organisasi` secara interaktif. Jangan menyalin setup-account lokal ke produksi.
5. Isi konfigurasi SIMPEG dan provider wajah. Redis dapat diaktifkan melalui `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `REDIS_*`. Database queue/cache tersedia sebagai alternatif. `retry_after` default 660 detik, melebihi timeout job 600 detik.
6. Beri PHP-FPM izin tulis hanya pada storage dan bootstrap/cache; jangan membuat storage privat menjadi symlink publik. Jalankan `php artisan optimize`. Setelah source/config berubah jalankan `php artisan queue:restart`.
7. Atur HTTPS, Nginx try_files, PHP-FPM, worker, scheduler. Sesuaikan user dan socket PHP pada contoh di bawah dengan aaPanel setempat.
8. Health route `/up` memeriksa bootstrap Laravel. Monitoring konektivitas MySQL/Redis/provider harus ditambahkan pada infrastruktur; `/up` bukan verifikasi semua integrasi.

Contoh blok Nginx (tambahkan konfigurasi sertifikat HTTPS melalui aaPanel):

```nginx
server {
    listen 80;
    server_name hadir.example.com;
    root /www/wwwroot/absensi/public;
    index index.php;
    client_max_body_size 12m;
    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_pass unix:/tmp/php-cgi-84.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
    }
    location ~ /\.(?!well-known).* { deny all; }
}
```

Contoh Supervisor:

```ini
[program:hadir-worker]
command=php /www/wwwroot/absensi/artisan queue:work --sleep=3 --tries=1 --timeout=600
user=www
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
stopwaitsecs=660
redirect_stderr=true
stdout_logfile=/www/wwwroot/absensi/storage/logs/worker.log
```

Cron scheduler setiap menit:

```cron
* * * * * cd /www/wwwroot/absensi && php artisan schedule:run >> /dev/null 2>&1
```

Scheduler membersihkan challenge kedaluwarsa, token expired, dan ekspor kedaluwarsa. Tidak ada sinkronisasi SIMPEG terjadwal secara otomatis. Atur jadwal sinkronisasi setelah kontrak sumber dipastikan lengkap.

## Backup dan restore

Backup MySQL secara konsisten (`mysqldump --single-transaction`, gunakan prompt password atau file kredensial privat), storage/app/private, serta APP_KEY/.env melalui secret storage yang aman. Enkripsi backup dan uji pemulihan pada database terpisah. Jangan memasukkan password pada argumen shell atau repositori. File ekspor berumur pendek tidak harus dipulihkan.

Untuk restore, hentikan worker dan aktifkan maintenance mode, pulihkan database serta private storage, pasang versi source yang cocok, pulihkan APP_KEY yang sama, jalankan migrasi jika diperlukan, clear/cache config, hidupkan worker dan akhiri maintenance mode. Jangan menjalankan migrate:fresh untuk restore.

Audit log, riwayat kehadiran, dan verifikasi belum memiliki kebijakan penghapusan otomatis; tetapkan masa retensi organisasi sebelum produksi. Retensi biometrik mentah ditangani provider yang dipilih.


## Google Maps untuk titik absensi

Atur GOOGLE_MAPS_BROWSER_KEY dan GOOGLE_MAPS_MAP_ID. Aktifkan Maps JavaScript API dan billing pada Google Cloud project. Batasi API key ke Maps JavaScript API serta website HTTP referrers yang digunakan: http://127.0.0.1:8766/* untuk lokal dan https://domain-produksi/* untuk produksi. Bila memakai localhost, tambahkan origin localhost yang sesuai. Gunakan key terpisah untuk web dan SDK iOS/Android dengan restriction masing-masing. Jangan menggunakan browser key untuk API server yang tidak diperlukan.

DEMO_MAP_ID digunakan untuk pengembangan; buat Map ID JavaScript milik proyek sendiri untuk produksi. Radius disimpan dan diperiksa backend dalam meter; tidak perlu mengaktifkan Google Geolocation API untuk perhitungan radius atau GPS perangkat. Geolokasi browser memerlukan izin pengguna dan secure context (HTTPS atau localhost).

Peta hanya diinisialisasi saat halaman kantor dibuka, lalu instance yang sama dipakai ketika berganti kantor atau mengubah radius. Map load tetap mengikuti penggunaan/billing Google. Kuota gratis bukan pembatas biaya otomatis; pasang quota limit dan pantau billing. Ketentuan saat implementasi: Dynamic Maps 10.000 pemuatan gratis per bulan; lihat harga Google terbaru sebelum deployment: https://developers.google.com/maps/billing-and-pricing/pricing . Billing, aktivasi API, dan restriction pada proyek Google belum terverifikasi dari lingkungan ini.
