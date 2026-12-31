import React from 'react';
import {router} from '@inertiajs/react';
import {Bell, RefreshCw} from 'lucide-react';

export type PushStatus = {
    enabled: boolean; tables_ready: boolean; key_readable: boolean; credentials_set: boolean;
    queue_connection: string; queue_async: boolean; devices: number;
    counts: Record<string, number>;
    recent: {id: number; status: string; failure_reason: string | null; failure_hint?: string | null; created_at: string; sent_at: string | null}[];
};
export type ApnsStatus = PushStatus & {bundle_id: string};
export default function ApnsStatusPanel({status}: {status: ApnsStatus}) {
    const checks = [
        ['APNs dari konfigurasi server', status.enabled ? 'Aktif' : 'Nonaktif'],
        ['Tabel database', status.tables_ready ? 'Tersedia' : 'Migration belum dijalankan'],
        ['File key privat', status.key_readable ? 'Dapat dibaca' : 'Belum dapat dibaca'],
        ['Key ID dan Team ID', status.credentials_set ? 'Terisi' : 'Belum lengkap'],
        ['Bundle ID', status.bundle_id],
        ['Koneksi antrean', `${status.queue_connection} (${status.queue_async ? 'asinkron' : 'perlu diperiksa'})`],
    ];
    return <PushStatusPanel status={status} checks={checks} title="Notifikasi iOS / APNs" description="Pemantauan konfigurasi dan pengiriman notifikasi iOS." provider="APNs" deliveryNote="Diterima APNs berarti Apple menerima pengiriman, bukan konfirmasi tampil di iPhone."/>;
}

export function PushStatusPanel({status, checks, title, description, provider, deliveryNote}: {status: PushStatus; checks: string[][]; title: string; description: string; provider: string; deliveryNote: string}) {
    const labels: Record<string, string> = {pending: 'Menunggu', processing: 'Diproses', sent: `Diterima ${provider}`, failed: 'Gagal', cancelled: 'Dibatalkan'};
    return <section className="panel">
        <div className="panel-heading"><div><h2><Bell size={20}/>{title}</h2><p>{description}</p></div><button type="button" className="secondary" onClick={() => router.reload({only: ['data']})}><RefreshCw size={16}/>Perbarui</button></div>
        <div className="settings-content">
            <dl className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">{checks.map(([label, value]) => <div key={label} className="rounded-xl border border-slate-200 p-4"><dt className="text-sm text-slate-500">{label}</dt><dd className="mt-2 break-words font-semibold">{value}</dd></div>)}</dl>
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">{[['Perangkat terdaftar', status.devices], ['Menunggu / diproses', (status.counts.pending ?? 0) + (status.counts.processing ?? 0)], [`Diterima ${provider}`, status.counts.sent ?? 0], ['Gagal', status.counts.failed ?? 0]].map(([label, value]) => <div key={label} className="rounded-xl bg-slate-50 p-4"><p className="text-sm text-slate-500">{label}</p><p className="mt-2 text-2xl font-semibold">{Number(value).toLocaleString('id-ID')}</p></div>)}</div>
            <p className="muted">Konfigurasi dikelola melalui environment server. Worker antrean push dan scheduler harus tetap berjalan. Halaman ini tidak memeriksa proses worker secara langsung. {deliveryNote}</p>
            <p className="muted">Cakupan: pengumuman, dokumen baru, pengajuan dan persetujuan, pembatalan, absensi berhasil, perubahan keamanan akun, saldo cuti, serta slip gaji baru. Pengumuman dan dokumen mengikuti akses kantor atau pegawai.</p>
            <h3>25 pengiriman terbaru</h3>
            {!status.recent.length ? <p className="muted">Belum ada riwayat pengiriman.</p> : <div className="overflow-x-auto"><table><thead><tr><th>ID</th><th>Status</th><th>Dibuat (WIB)</th><th>Dikirim (WIB)</th><th>Keterangan</th></tr></thead><tbody>{status.recent.map(item => <tr key={item.id}><td>#{item.id}</td><td>{labels[item.status] ?? item.status}</td><td>{item.created_at}</td><td>{item.sent_at ?? '-'}</td><td>{item.failure_reason ?? '-'}{item.failure_hint && <p className="muted mt-1 max-w-md">{item.failure_hint}</p>}</td></tr>)}</tbody></table></div>}
        </div>
    </section>;
}
