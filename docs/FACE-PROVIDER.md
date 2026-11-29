# Kontrak provider wajah

Provider produksi belum dipilih/dihubungkan. Aplikasi tidak menyertakan model wajah lokal, hasil acak, atau mode bypass. Tanpa konfigurasi, pendaftaran wajah mengembalikan `503 FACE_PROVIDER_UNAVAILABLE`. Akun tanpa enrollment ditolak saat absensi dengan `403 FACE_ENROLLMENT_REQUIRED`; untuk akun terdaftar, layanan verifikasi yang tidak tersedia mengembalikan 503. Tidak ada sesi absensi yang ditulis.

Konfigurasi `FACE_PROVIDER_URL` dan `FACE_PROVIDER_TOKEN` hanya di server. Provider harus memakai HTTPS untuk produksi dan menerima `Authorization: Bearer ...`. Capture adalah bukti dari SDK provider, bukan flag/score hasil klien.

`POST /enroll` menerima `subject` (ID pegawai lokal string), `capture`, `challenge` (nonce server), `device_id`, dan `request_id` (UUID challenge untuk deduplikasi). Respons wajib `{"quality_passed":true,"liveness_passed":true,"challenge":"nonce-yang-sama","reference":"opaque-reference"}`. Provider harus memvalidasi ikatan nonce pada bukti liveness, bukan hanya mengembalikan nonce. Request dengan request_id yang sama harus menghasilkan referensi yang sama, bukan identitas biometrik baru. Pegawai mendaftar melalui aplikasi mobile pada login pertama; backend menolak pemilihan employee_id oleh klien dan menolak menimpa enrollment yang sudah ada. Referensi tersimpan di database; capture mentah, foto, dan embedding tidak disimpan web admin.

`POST /verify` menerima `subject`, `reference`, `capture`, `challenge` (nonce server), dan `device_id`. Respons wajib `{"matched":true,"liveness_passed":true,"challenge":"nonce-yang-sama","verification_id":"opaque-id"}`. Missing field atau respons negatif ditolak. Error jaringan ditolak. Verifikasi harus 1:1 dan memvalidasi nonce pada bukti capture; mengembalikan nonce tanpa validasi bukti tidak memenuhi kontrak keamanan.

Provider bertanggung jawab terhadap face quality, deteksi wajah, verifikasi identitas, liveness/anti-spoofing, penyimpanan terenkripsi, lisensi model, biaya, retensi, dan penghapusan biometrik. Hal-hal ini belum diverifikasi terhadap layanan nyata. Dokumentasikan provider, lisensi, biaya, SDK iOS, dan kebijakan retensinya sebelum produksi. Aplikasi hanya menyimpan hasil boolean serta verification reference; capture dan foto tidak dicatat dalam log.

Registrasi device_id adalah inventaris instalasi, bukan jaminan perangkat terpercaya. Device attestation dan proteksi GPS mock memerlukan dukungan aplikasi mobile/provider dan belum diimplementasikan. Jangan mengklaim GPS/liveness melindungi semua bentuk manipulasi perangkat.
