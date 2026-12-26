import {router, useHttp} from '@inertiajs/react';
import {Download, X} from 'lucide-react';
import {useEffect, useId, useRef, useState} from 'react';
import {labels} from './components';

type ImportResult = {
    total: number;
    ready: number;
    reimported: number;
    attendance_changed: number;
    attendance_overwritten: number;
    by_type: Record<string, number>;
    by_status: Record<string, number>;
    skipped: Record<string, number>;
    warnings: Record<string, number>;
    issues: {row: number; message: string; skipped: boolean}[];
    applied: boolean;
    preview_token: string | null;
};

const endpoint = '/admin/attendance/import-requests';

export default function AttendanceRequestImportDialog({onClose}: {onClose: () => void}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    const form = useHttp<{file: File | null; preview_token: string | null; reimport_existing: boolean}, ImportResult>({
        file: null, preview_token: null, reimport_existing: false,
    });
    const [result, setResult] = useState<ImportResult | null>(null);
    const [error, setError] = useState('');

    useEffect(() => {
        const previousFocus = document.activeElement as HTMLElement | null;
        dialog.current?.showModal();
        return () => previousFocus?.focus();
    }, []);

    function submit() {
        if (!form.data.file || form.processing || result?.applied) return;

        setError('');
        void form.post(endpoint, {
            headers: {Accept: 'application/json'},
            onSuccess: response => {
                setResult(response);
                form.setData('preview_token', response.preview_token);
                if (response.applied) router.reload({only: ['data']});
            },
            onError: errors => {
                setError(Object.values(errors).flat().join(' '));
                setResult(null);
                form.setData('preview_token', null);
            },
            onHttpException: response => {
                const messages: Record<number, string> = {
                    401: 'Sesi admin berakhir. Muat ulang halaman dan masuk kembali.',
                    403: 'Akun ini tidak memiliki akses impor pengajuan.',
                    404: 'Endpoint impor pengajuan tidak ditemukan. Periksa versi aplikasi dan konfigurasi server.',
                    413: 'Ukuran file melebihi batas unggahan server.',
                    419: 'Sesi admin berakhir. Muat ulang halaman dan masuk kembali.',
                    429: 'Terlalu banyak permintaan. Tunggu sebentar lalu coba kembali.',
                    500: 'Proses impor mengalami kesalahan server. Periksa log Laravel dan PHP untuk penyebabnya.',
                    502: 'Server tidak menerima respons PHP yang valid. Periksa log PHP dan Nginx.',
                    503: 'Layanan impor sedang tidak tersedia. Coba kembali setelah layanan pulih.',
                    504: 'Proses impor melewati batas waktu server. Periksa batas waktu PHP dan Nginx.',
                };
                setError(`${messages[response.status] ?? 'Pengajuan belum dapat diimpor.'} (HTTP ${response.status})`);
                setResult(null);
                form.setData('preview_token', null);
                return false;
            },
            onNetworkError: () => {
                setError('Koneksi terputus. Periksa hasilnya sebelum mencoba lagi.');
                return false;
            },
        }).catch(() => {});
    }

    function counts(values: Record<string, number>) {
        return Object.entries(values).map(([value, count]) => (labels[value] ?? value) + ' ' + count.toLocaleString('id-ID')).join(', ');
    }

    return <dialog ref={dialog} className="modal employee-password-dialog" aria-labelledby={titleId} onCancel={event => {
        event.preventDefault();
        if (!form.processing) onClose();
    }}>
        <header>
            <div><h2 id={titleId}>Impor pengajuan</h2><p className="muted">Cek pengajuan dari Excel sebelum menyimpan.</p></div>
            <button type="button" className="icon-button" aria-label="Tutup" disabled={form.processing} onClick={onClose}><X size={20}/></button>
        </header>
        <form onSubmit={event => {event.preventDefault(); submit();}}>
            <div className="space-y-4">
                <a className="secondary" href={endpoint + '/template'} download><Download size={17}/>Unduh template Excel</a>
                <label>File pengajuan (.xlsx)
                    <input type="file" accept=".xlsx" disabled={form.processing} onChange={event => {
                        form.setData({...form.data, file: event.target.files?.[0] ?? null, preview_token: null});
                        setResult(null);
                        setError('');
                    }}/>
                </label>
                <p className="muted">Gunakan ekspor Ruang Hadir atau template SEMAR. Pengajuan yang disetujui dapat mengganti jam atau status kehadiran yang sudah tercatat.</p>
                <label className="checkbox-field">
                    <input type="checkbox" checked={form.data.reimport_existing} disabled={form.processing} onChange={event => {
                        form.setData({...form.data, reimport_existing: event.target.checked, preview_token: null});
                        setResult(null);
                        setError('');
                    }}/>
                    <span>Impor ulang pengajuan yang sudah tercatat. Status, tanggal, dan jenis cuti di SEMAR tetap dipakai.</span>
                </label>
                {result && <div className="space-y-2" role="status">
                    <strong>{result.applied ? 'Hasil impor' : 'Pratinjau impor'}</strong>
                    <p>{result.ready.toLocaleString('id-ID')} pengajuan {result.applied ? 'diimpor' : 'siap diimpor'} dari {result.total.toLocaleString('id-ID')} baris Excel.</p>
                    {result.reimported > 0 && <p>{result.reimported.toLocaleString('id-ID')} pengajuan lama {result.applied ? 'diproses ulang' : 'akan diproses ulang'}.</p>}
                    <p>{result.attendance_changed.toLocaleString('id-ID')} perubahan pada catatan kehadiran.</p>
                    {result.attendance_overwritten > 0 && <p>{result.attendance_overwritten.toLocaleString('id-ID')} perubahan menyentuh catatan kehadiran yang sudah ada.</p>}
                    {result.ready > 0 && <><p>{counts(result.by_type)}</p><p>{counts(result.by_status)}</p></>}
                    {Object.keys(result.skipped).length > 0 && <ul className="list-disc pl-5">
                        {Object.entries(result.skipped).map(([reason, count]) => <li key={reason}>{count.toLocaleString('id-ID')} dilewati. {reason}</li>)}
                    </ul>}
                    {Object.keys(result.warnings ?? {}).length > 0 && <ul className="list-disc pl-5">
                        {Object.entries(result.warnings).map(([reason, count]) => <li key={reason}>{count.toLocaleString('id-ID')} pengajuan dengan catatan. {reason}</li>)}
                    </ul>}
                    {result.issues.length > 0 && <details>
                        <summary className="cursor-pointer">Lihat catatan per baris</summary>
                        <ul className="max-h-48 list-disc overflow-auto pl-5">
                            {result.issues.map((issue, index) => <li key={index}>Baris {issue.row}. {issue.skipped ? 'Dilewati. ' : ''}{issue.message}</li>)}
                        </ul>
                    </details>}
                </div>}
                {error && <p className="field-error" role="alert">{error}</p>}
            </div>
            <footer>
                <button type="button" className="secondary" disabled={form.processing} onClick={onClose}>Tutup</button>
                {!result?.applied && <button className="primary" disabled={!form.data.file || form.processing || result?.ready === 0}>
                    {form.processing ? 'Memproses…' : form.data.preview_token ? 'Jalankan impor' : 'Lihat pratinjau'}
                </button>}
            </footer>
        </form>
    </dialog>;
}

