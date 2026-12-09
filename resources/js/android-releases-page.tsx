import { useForm } from '@inertiajs/react';
import { useRef } from 'react';
import { Download, Upload } from 'lucide-react';
import { DataTable, dateTime } from './components';

type Release = {id: number; version: string; build_number: number; size: number; notes: string | null; created_at: string; download_url: string};

export default function AndroidReleasesPage({releases}: {releases: Release[]}) {
    const fileInput = useRef<HTMLInputElement>(null);
    const form = useForm<{version: string; build_number: string; notes: string; apk: File | null}>({version: '', build_number: '', notes: '', apk: null});
    return <>
        <section className="panel p-6">
            <h2>Terbitkan APK Android</h2>
            <p className="muted mt-2">Rilis terbaru menjadi pembaruan wajib untuk APK yang sudah mendukung pemeriksaan versi. PWA tidak terpengaruh.</p>
            <form className="mt-6 grid gap-5 sm:grid-cols-2" onSubmit={event => {
                event.preventDefault();
                form.post('/admin/apk-releases', {
                    forceFormData: true, preserveScroll: true,
                    onSuccess: () => {form.reset(); if (fileInput.current) fileInput.current.value = '';},
                    onHttpException: response => {
                        if (response.status === 413) {
                            form.setError('apk', 'Ukuran APK melebihi batas unggah server. Minta pengelola server menaikkan batas unggah.');
                            return false;
                        }
                    },
                });
            }}>
                <label>Versi aplikasi<input required placeholder="1.1.2" value={form.data.version} onChange={e => form.setData('version', e.target.value)}/><small className="field-error">{form.errors.version}</small></label>
                <label>Nomor build<input required type="number" min={Number(releases[0]?.build_number ?? 0) + 1} step="1" placeholder="3011" value={form.data.build_number} onChange={e => form.setData('build_number', e.target.value)}/><small className="field-error">{form.errors.build_number}</small></label>
                <label className="sm:col-span-2">File APK (maksimal 150 MB)<input ref={fileInput} required type="file" accept=".apk" onChange={e => form.setData('apk', e.target.files?.[0] ?? null)}/><small className="field-error">{form.errors.apk}</small></label>
                <label className="sm:col-span-2">Catatan pembaruan<textarea rows={3} maxLength={5000} value={form.data.notes} onChange={e => form.setData('notes', e.target.value)}/><small className="field-error">{form.errors.notes}</small></label>
                <div className="sm:col-span-2"><p className="muted mb-4">Isi versi dan nomor build sesuai APK. Gunakan identitas aplikasi serta tanda tangan yang sama. Setelah diterbitkan, pengguna APK lama diminta mengunduh dan menyetujui instalasi Android.</p>
                    {form.progress && <p role="status" className="mb-3">Mengunggah {form.progress.percentage}%</p>}
                    <button className="primary" disabled={form.processing}><Upload size={17}/>{form.processing ? 'Menerbitkan…' : 'Unggah & terbitkan (wajib update)'}</button>
                </div>
            </form>
        </section>
        <section className="panel"><DataTable headers={['Versi / build', 'Ukuran', 'Catatan pembaruan', 'Diterbitkan (WIB)', 'APK']} empty={!releases.length} emptyTitle="Belum ada rilis APK" emptyDescription="Unggah APK pertama untuk mengaktifkan informasi versi.">
            {releases.map((release, index) => <tr key={release.id}><td><strong>{release.version}</strong><small className="cell-sub">Build {release.build_number}{index === 0 ? ' · Terbaru' : ''}</small></td><td>{(release.size / 1048576).toFixed(1)} MB</td><td className="whitespace-pre-wrap">{release.notes || '—'}</td><td>{dateTime(release.created_at)}</td><td><a className="secondary" href={release.download_url}><Download size={16}/>Unduh</a></td></tr>)}
        </DataTable></section>
    </>;
}
