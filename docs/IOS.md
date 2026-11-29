# Integrasi mobile Android / iOS

Import `docs/openapi.json` ke Postman/Insomnia atau generator client yang mendukung OpenAPI 3.1. Selalu kirim `Accept: application/json`. Simpan token di Keychain; hapus saat logout/401. Token berlaku 30 hari, login ulang setelah kedaluwarsa, tidak ada refresh token otomatis.

Urutan absensi:
1. Login `POST /api/v1/auth/login` dengan email, password, device_name.
2. Baca `onboarding` dari login atau `GET /me`. Jika `requires_enrollment=true`, arahkan ke pendaftaran wajah sebelum layar absensi. Daftarkan perangkat melalui `POST /devices` (`platform=android` atau `ios`).
3. Minta `POST /face/enrollment-challenges` dengan `device_id`. Jalankan kamera/SDK face recognition dan liveness dengan nonce server. Kirim `POST /face/enrollments` berisi `challenge_id`, `device_id`, `capture` hasil SDK, serta `consent=true`. Jangan kirim `employee_id`. Setelah berhasil, `data.enrolled=true` dan `data.next_step=ready`. Pendaftaran hanya sekali dan tidak bisa ditimpa oleh aplikasi. Ambil jadwal dan lokasi setelah alur ini selesai.
4. Minta GPS terbaru dengan izin pengguna. Gunakan latitude/longitude WGS84, horizontalAccuracy dalam meter, captured_at ISO 8601 dengan zona waktu.
5. Minta `POST /attendance/challenges` dengan device_id dan action `check-in` atau `check-out`.
6. Jalankan SDK liveness yang mengikat capture ke nonce challenge, lalu kirim capture ke endpoint absensi.
7. Buat UUID untuk `Idempotency-Key`. Pada kegagalan jaringan, kirim ulang payload yang sama dengan kunci sama; pada hasil biometrik gagal minta challenge baru.
8. Tampilkan pesan error server. Jam dan keputusan resmi berasal dari server.

Contoh Swift (payload berasal dari hasil GPS/SDK, bukan nilai tetap):

```swift
import Foundation

func checkIn(baseURL: URL, token: String, idempotencyKey: UUID,
             payload: [String: Any]) async throws -> (Data, HTTPURLResponse) {
    var request = URLRequest(url: baseURL.appendingPathComponent("api/v1/attendance/check-in"))
    request.httpMethod = "POST"
    request.setValue("application/json", forHTTPHeaderField: "Accept")
    request.setValue("application/json", forHTTPHeaderField: "Content-Type")
    request.setValue("Bearer \(token)", forHTTPHeaderField: "Authorization")
    request.setValue(idempotencyKey.uuidString, forHTTPHeaderField: "Idempotency-Key")
    request.httpBody = try JSONSerialization.data(withJSONObject: payload)
    let (data, response) = try await URLSession.shared.data(for: request)
    guard let http = response as? HTTPURLResponse else { throw URLError(.badServerResponse) }
    return (data, http)
}
```

Gunakan HTTPS produksi. Pada perangkat fisik, 127.0.0.1 menunjuk iPhone sendiri; gunakan domain/alamat LAN server dan firewall yang sesuai. Aplikasi native tidak memerlukan CORS browser. Jangan menonaktifkan ATS secara global. SDK provider, permission description lokasi/kamera, UI mobile, APNs/push notification, serta aplikasi IPA belum termasuk source admin Laravel ini. API notifikasi tersedia sebagai polling.


## Sisa cuti

Panggil GET /api/v1/me/leave-balance?year=2026 dengan token pegawai. Respons data berisi year, granted_days, used_days, remaining_days, dan pending_days (semua integer). Tanpa year, backend memakai tahun Asia/Jakarta saat ini. Jatah default 10 hari per tahun dan pengajuan menunggu tidak mengurangi saldo. Ambil ulang ringkasan setelah pengajuan mendapat keputusan.


## Status pengenalan wajah

`GET /face/enrollments` mengembalikan `enrolled`, `requires_enrollment`, `provider_available`, `status`, `registered_at`, dan `next_step` di dalam `data`. Login dan `GET /me` menyertakan objek yang sama pada `onboarding`. Jika layanan belum dikonfigurasi, tampilkan informasi untuk menghubungi Admin SDM; jangan membuat hasil verifikasi simulasi. Challenge pendaftaran berlaku dua menit, sekali pakai dan terikat ke token login/perangkat. Sesudah kualitas/liveness gagal atau layanan gagal, minta challenge baru. Aplikasi native dan SDK kamera dikerjakan terpisah dari web admin ini.


## Lokasi kantor default

`GET /me/attendance-locations` mengembalikan lokasi kantor penempatan secara otomatis, ditambah penugasan manual yang masih berlaku. `source=office_default` berarti titik kantor yang sama dengan penempatan SIMPEG; `source=manual` berarti lokasi tambahan. `assignment` dapat null. Gunakan `permissions.allow_check_in` dan `permissions.allow_check_out`, bukan keberadaan assignment, untuk mengaktifkan tombol absensi. Setiap transaksi tetap diperiksa ulang server. Objek `default_office.status` menunjukkan ready, missing, review, inactive, unassigned, atau restricted. Titik nonaktif/belum ditinjau tidak dapat dipakai. Mutasi kantor otomatis mengubah lokasi default; tidak ada pewarisan titik cabang induk.
