# Relasi data utama

```mermaid
erDiagram
 users ||--o| employees : akun
 branches ||--o{ offices : struktur
 offices ||--o{ employees : penempatan
 employees ||--o{ employee_assignments : riwayat
 offices ||--o{ attendance_locations : titik
 employees ||--o{ employee_attendance_locations : izin
 attendance_locations ||--o{ employee_attendance_locations : ditugaskan
 employees ||--o{ work_schedules : jadwal
 shifts ||--o{ work_schedules : shift
 employees ||--o{ employee_devices : perangkat
 employees ||--o| face_enrollments : biometrik
 employees ||--o{ attendance_challenges : challenge
 employees ||--o{ attendance_sessions : sesi
 attendance_sessions ||--o{ attendance_events : transaksi
 attendance_locations ||--o{ attendance_events : snapshot
 employees ||--o{ employee_requests : pengajuan
 employee_requests ||--o{ approval_actions : keputusan
 employees ||--o{ leave_balances : saldo
 leave_balances ||--o{ leave_ledger : mutasi
 employee_requests ||--o| leave_ledger : pemakaian
 users ||--o{ user_offices : cakupan
 offices ||--o{ user_offices : akses
 users ||--o{ report_exports : laporan
 users ||--o{ notifications : notifikasi
 users ||--o{ audit_logs : audit
 users ||--o{ idempotency_records : retry
```

Migrations adalah sumber skema resmi. Dokumen dan pengumuman dapat bercakupan satu kantor atau seluruh kantor. Requests menyimpan jenis cuti/sakit/izin/lembur/klaim/koreksi dengan detail JSON yang sesuai. Keputusan koreksi memperbarui sesi hasil efektif dan mencatat audit, sementara attendance_events asli tetap tersimpan.

Aturan atomik: user row lock untuk idempotensi, employee row lock untuk absensi/penugasan lokasi/pengajuan, request dan leave balance row locks untuk approval. Unique constraint sesi pegawai+tanggal kerja, event sesi+aksi, dan ledger per pengajuan mencegah duplikasi. Penugasan yang bertumpang tindih ditolak dalam transaksi sambil mengunci pegawai. Simpan UTC; work_date dan tanggal berlaku mengikuti Asia/Jakarta.
