import {router, useHttp} from '@inertiajs/react';
import {Download, X} from 'lucide-react';
import {useEffect, useId, useRef, useState} from 'react';

type OrderConflict = {
    name: string;
    nip: string;
    date: string;
    entry: string;
    exit: string;
    entry_row: number | null;
    exit_row: number | null;
};

type ImportResult = {
    total: number;
    filled: number;
    created: number;
    current_office: number;
    presence_only: number;
    presence_only_rows: number;
    approved_leave_rows: number;
    order_conflicts: OrderConflict[];
    skipped: Record<string, number>;
    preview_token: string | null;
    applied: boolean;
};

const skipLabels: Record<string, string> = {
    invalid: 'Tanggal, aksi, atau jam tidak valid',
    employee: 'ID pegawai tidak ditemukan atau ambigu',
    scope: 'Penempatan tidak ditemukan atau di luar cakupan akses',
    leave: 'Sudah ada cuti, sakit, atau izin yang disetujui',
    filled: 'Jam sudah terisi',
    existing_session: 'Sudah punya catatan kehadiran',
    covered: 'Jam tidak valid, tanggal yang sama tercatat dari baris lain',
    duplicate: 'Baris duplikat',
    conflict: 'Jam berbeda untuk aksi yang sama',
    order: 'Clock Out tidak setelah Clock In',
};

export default function AttendanceImportDialog({onClose}: {onClose: () => void}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    const form = useHttp<{
        file: File | null;
        preview_token: string | null;
        record_without_times: boolean;
        include_approved_leave: boolean;
        corrections: Record<number, string>;
    }, ImportResult>({
        file: null, preview_token: null, record_without_times: false, include_approved_leave: false, corrections: {},
    });
    const [result, setResult] = useState<ImportResult | null>(null);
    const [error, setError] = useState('');
    const noChanges = form.data.preview_token !== null && result !== null && result.created === 0 && result.filled === 0;

    useEffect(() => {
        const previousFocus = document.activeElement as HTMLElement | null;
        dialog.current?.showModal();
        return () => previousFocus?.focus();
    }, []);

    function correctTime(row: number, value: string) {
        form.setData(current => {
            const corrections = {...current.corrections};
            if (value.trim() === '') {
                delete corrections[row];
            } else {
                corrections[row] = value;
            }
            return {...current, corrections, preview_token: null};
        });
        setError('');
    }

    function submit() {
        if (!form.data.file || form.processing || result?.applied || noChanges) return;
        setError('');
        void form.post('/admin/attendance/import', {
            headers: {Accept: 'application/json'},
            onSuccess: response => {
                if (typeof response?.filled !== 'number') {
                    setError('Hasil impor belum dapat dipastikan. Periksa laporan sebelum mencoba lagi.');
                    return;
                }
                setResult(response);
                form.setData('preview_token', response.preview_token);
                if (response.applied) router.reload({only: ['data']});
            },
            onError: errors => setError(Object.values(errors).flat().join(' ')),
            onHttpException: response => {
                const messages: Record<number, string> = {
                    413: 'Ukuran file melebihi batas unggahan server.',
                    419: 'Sesi admin berakhir. Muat ulang halaman dan masuk kembali.',
                };
                setError(messages[response.status] ?? 'Impor belum dapat diselesaikan.');
                return false;
            },
            onNetworkError: () => {
                setError('Koneksi terputus. Periksa laporan kehadiran sebelum mencoba lagi.');
                return false;
            },
        }).catch(() => {});
    }

    return <dialog ref={dialog} className="modal employee-password-dialog" aria-labelledby={titleId} onCancel={event => {
        event.preventDefault();
        if (!form.processing) onClose();
    }}>
        <header>
            <div><h2 id={titleId}>Impor kehadiran</h2><p className="muted">Buat catatan kehadiran baru atau isi jam yang masih kosong.</p></div>
            <button type="button" className="icon-button" aria-label="Tutup" disabled={form.processing} onClick={onClose}><X size={20}/></button>
        </header>
        <form onSubmit={event => {event.preventDefault(); submit();}}>
            <div className="space-y-4">
                <a className="secondary" href="/admin/attendance/import/template" download><Download size={17}/>Unduh template Excel</a>
                <label>Pilih file CSV atau Excel (.xlsx)
                    <input type="file" accept=".csv,.xlsx" disabled={form.processing} onChange={event => {
                        form.setData(current => ({...current, file: event.target.files?.[0] ?? null, preview_token: null, corrections: {}}));
                        setResult(null);
                        setError('');
                    }}/>
                </label>
                <p className="muted">Maksimal 20 MB per file, 50.000 baris untuk Excel atau 100.000 baris untuk CSV. Gunakan tanggal YYYY-MM-DD dan jam WIB. Aksi diisi Clock In atau Clock Out.</p>
                <label className="checkbox-field">
                    <input type="checkbox" checked={form.data.record_without_times} disabled={form.processing} onChange={event => {
                        const checked = event.target.checked;
                        form.setData(current => ({...current, record_without_times: checked, preview_token: null}));
                        setResult(null);
                        setError('');
                    }}/>
                    <span>Impor hanya catatan baru. Tandai Hadir tanpa jam jika jam bentrok atau tidak valid, selama pegawai dan tanggalnya cocok.</span>
                </label>
                <label className="checkbox-field">
                    <input type="checkbox" checked={form.data.include_approved_leave} disabled={form.processing} onChange={event => {
                        const checked = event.target.checked;
                        form.setData(current => ({...current, include_approved_leave: checked, preview_token: null}));
                        setResult(null);
                        setError('');
                    }}/>
                    <span>Impor jam pada tanggal cuti, sakit, atau izin yang disetujui. Status pengajuan tetap disetujui.</span>
                </label>
                {result && <div className="space-y-2" role="status">
                    <strong>{result.applied ? 'Hasil impor' : form.data.preview_token ? 'Pratinjau impor' : 'Pratinjau sebelumnya'}</strong>
                    <p>{result.filled.toLocaleString('id-ID')} dari {result.total.toLocaleString('id-ID')} jam {result.applied ? 'berhasil diisi' : 'siap diisi'}.</p>
                    {result.created > 0 && <p>{result.created.toLocaleString('id-ID')} catatan kehadiran baru {result.applied ? 'dibuat' : 'akan dibuat'}.</p>}
                    {result.presence_only > 0 && <p>{result.presence_only.toLocaleString('id-ID')} hari {result.applied ? 'dicatat' : 'akan dicatat'} Hadir tanpa jam dari {result.presence_only_rows.toLocaleString('id-ID')} baris yang jamnya bentrok atau tidak valid.</p>}
                    {result.current_office > 0 && <p>{result.current_office.toLocaleString('id-ID')} dari catatan baru {result.applied ? 'memakai' : 'akan memakai'} kantor pegawai saat ini karena riwayat penempatan pada tanggal absensi belum tersedia.</p>}
                    {result.approved_leave_rows > 0 && <p>{result.approved_leave_rows.toLocaleString('id-ID')} jam pada tanggal pengajuan yang disetujui {result.applied ? 'berhasil diisi' : 'siap diisi'}.</p>}
                    {Object.keys(result.skipped).length > 0 && <ul className="list-disc pl-5">
                        {Object.entries(result.skipped).map(([reason, count]) =>
                            <li key={reason}>{count.toLocaleString('id-ID')} {skipLabels[reason]}</li>)}
                    </ul>}
                </div>}
                {!!result?.order_conflicts.length && <details className="space-y-2">
                    <summary className="cursor-pointer font-semibold">Lihat dan koreksi jam bentrok</summary>
                    <p className="muted">Masukkan jam yang benar dalam WIB (HH:MM). Untuk Clock Out keesokan hari, masukkan tanggal dan jam (YYYY-MM-DD HH:MM). Lihat pratinjau ulang setelah mengoreksi.</p>
                    <div className="max-h-64 space-y-3 overflow-auto">
                        {result.order_conflicts.map(conflict => <fieldset className="space-y-2" key={conflict.entry_row ?? conflict.exit_row}>
                            <legend className="font-semibold">{conflict.name} ({conflict.nip}) · {conflict.date}</legend>
                            {[
                                {label: 'Clock In', time: conflict.entry, row: conflict.entry_row},
                                {label: 'Clock Out', time: conflict.exit, row: conflict.exit_row},
                            ].map(({label, time, row}) => row === null
                                ? <p key={label}>{label} SEMAR {time}</p>
                                : <label key={label}>{label} usulan {time}
                                    <input type="text" placeholder="Jam koreksi" maxLength={19} disabled={form.processing}
                                        value={form.data.corrections[row] ?? ''} onChange={event => correctTime(row, event.target.value)}/>
                                </label>)}
                        </fieldset>)}
                    </div>
                </details>}
                {error && <p className="field-error" role="alert">{error}</p>}
            </div>
            <footer>
                <button type="button" className="secondary" disabled={form.processing} onClick={onClose}>Tutup</button>
                {!result?.applied && <button className="primary" disabled={!form.data.file || form.processing || noChanges}>
                    {form.processing ? 'Memproses…' : form.data.preview_token ? 'Jalankan impor' : 'Lihat pratinjau'}
                </button>}
            </footer>
        </form>
    </dialog>;
}
