# Integrasi SIMPEG

Konfigurasi lokal HADIR memakai koneksi SIMPEG MySQL yang sama dengan SIMSTOK. Pembacaan sumber dan sinkronisasi awal berhasil untuk 1.467 pegawai dengan jabatan aktif. Semua kode kantor cocok dengan master kantor HADIR, tanpa duplikasi ID sumber. Kredensial hanya tersimpan pada .env yang diabaikan Git. Adapter HTTP snapshot tetap tersedia sebagai alternatif.

Isi `SIMPEG_URL` dengan endpoint snapshot pegawai dan `SIMPEG_TOKEN` di `.env`. Jangan masukkan token ke frontend. Kemudian jalankan `php artisan simpeg:sync` atau tombol Sinkronkan SIMPEG di admin.

Kontrak respons yang diharapkan (contoh, bukan pegawai yang diimpor):

```json
{"data":[{"id":"identitas-simpeg","nip":"000123","nama":"Nama Pegawai","email":"pegawai@example.com","jabatan":"Staf","kode_kantor_detail":"001000","aktif":true}]}
```

`id`, `nip`, dan `kode_kantor_detail` harus berupa string. `aktif` boolean. Email dan jabatan opsional. Endpoint harus mengembalikan snapshot penuh dalam satu respons; konektor saat ini belum mengikuti pagination. Jika SIMPEG menggunakan pagination atau nama kolom lain, tambahkan adapter berdasarkan kontrak SIMPEG sebenarnya sebelum menjalankan sinkronisasi produksi.

Semua baris divalidasi sebelum transaksi. Kode kantor yang tidak ditemukan membatalkan seluruh batch. Penempatan baru menutup riwayat lama dan menambah riwayat baru. Riwayat hari penempatan menggunakan tanggal inklusif; jika ada mutasi pada hari sama, gunakan waktu `created_at` untuk urutannya. Lokasi default mengikuti kantor penempatan terbaru, tanpa membuat baris penugasan lokasi manual. Titik harus aktif dan sudah ditinjau; lokasi cabang induk tidak diwariskan. Penugasan lokasi tambahan dipertahankan. Sinkronisasi tidak membuat password. Saldo cuti tahunan yang belum tersedia diinisialisasi sesuai kebijakan 10 hari.

Pegawai nonaktif yang tercantum dalam snapshot dinonaktifkan dan tokennya dicabut. Pegawai yang tidak tercantum tidak otomatis dihapus/nonaktif (untuk mencegah kehilangan akses akibat respons parsial). Reaktivasi akun dilakukan oleh Super Admin. Akun HADIR dihubungkan manual ke pegawai SIMPEG melalui Pengaturan.

SQL kantor sumber tidak dieksekusi sebagai query. Data diparsing menjadi `database/imports/offices.json`, lalu OfficeSeeder melakukan impor idempoten. 28 KC, 106 KK, 4 KW, 1 KP. Nama `(off)` menghasilkan kantor nonaktif. Kode asli dan metadata sumber tetap disimpan. Tidak ada koordinat dalam sumber, sehingga lokasi wajib disurvei dan diisi admin.

## Opsi MySQL baca-saja

Isi `SIMPEG_DRIVER=mysql`, `SIMPEG_DB_HOST`, `SIMPEG_DB_PORT`, `SIMPEG_DB_DATABASE`, `SIMPEG_DB_USERNAME`, `SIMPEG_DB_PASSWORD`. Gunakan user database yang hanya memiliki SELECT pada tabel sumber. Aktifkan TLS/jaringan privat sesuai deployment database organisasi; konfigurasi TLS khusus provider database belum termasuk.

Query menggabungkan `tb_jabatan` dengan `tb_pegawai`, `tb_master_jabatan`, dan `tb_kantor`, dengan `status_jab=Aktif`. Transaksi sumber dipaksa READ ONLY lalu di-rollback. Tidak ada perubahan pada SIMPEG. Maksimal 10.000 baris; roster kosong/berlebih atau beberapa jabatan aktif dengan ID sama ditolak agar tidak memilih penempatan sembarang.

`id_peg` menjadi identitas sumber. `SIMPEG_NIP_COLUMN` menentukan kolom resmi NIP di tb_pegawai; default `id_peg` menampilkan ID pegawai yang sebenarnya, bukan NIP yang dibuat. Jika organisasi memiliki kolom NIP berbeda, isi nama kolom tersebut setelah verifikasi. Adapter ini tidak mengambil email dari skema yang belum diketahui. Kode kantor dipadatkan ke enam digit kemudian dicocokkan dengan SQL kantor yang diberikan. Baris pegawai nonaktif/tanpa jabatan aktif tidak tercantum dalam adapter ini sehingga tidak otomatis dinonaktifkan; lifecycle akun harus dikonfirmasi dengan sistem SIMPEG produksi.


## Profil dan filter pegawai

Sinkronisasi MySQL mengambil nama, id_peg, kantor, nama_jabatan, nama_unit_kerja, level, dan group_jabatan. Halaman Pegawai menyediakan pencarian lintas kolom, filter cabang/kantor/unit/jabatan/level/grup/status, serta pilihan 15/25/50/100 baris (default 50). ID sumber ditampilkan sebagai ID SIMPEG; id_peg tidak diklaim sebagai NIP resmi.

Sinkronisasi manual memakai tombol Sinkronkan SIMPEG atau `php artisan simpeg:sync`. Operasi dikunci agar tidak berjalan bersamaan. Password, role, relasi akun, dan penugasan lokasi HADIR tidak diubah oleh pemutakhiran profil aktif. Tidak ada pembuatan akun massal, password default pegawai, atau scheduler Windows yang dipasang. Hak sinkronisasi seluruh roster hanya diberikan kepada admin dengan akses seluruh kantor.
