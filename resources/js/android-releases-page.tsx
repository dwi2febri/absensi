import { router, useForm } from '@inertiajs/react';
import { useEffect, useId, useRef, useState } from 'react';
import { Download, Trash2, Upload, X } from 'lucide-react';
import { DataTable, dateTime } from './components';

type Release = {id: number; version: string; build_number: number; size: number; notes: string | null; created_at: string; download_url: string};
const chunkBytes = 768 * 1024;
const maxBytes = 150 * 1024 * 1024;

function retryAfterSeconds(header: string | null): number {
    if (header && /^\d+$/.test(header)) return Math.max(1, Number(header));
    const retryAt = header ? Date.parse(header) : NaN;
    return Number.isFinite(retryAt) ? Math.max(1, Math.ceil((retryAt - Date.now()) / 1000)) : 60;
}

function waitForRetry(seconds: number, signal: AbortSignal): Promise<void> {
    return new Promise((resolve, reject) => {
        signal.throwIfAborted();
        const cancel = () => {
            clearTimeout(timer);
            reject(signal.reason);
        };
        const timer = setTimeout(() => {
            signal.removeEventListener('abort', cancel);
            resolve();
        }, seconds * 1000);
        signal.addEventListener('abort', cancel, {once: true});
    });
}

function uploadError(status: number): string {
    if (status === 404) return 'Alamat unggah APK tidak ditemukan di server. Pastikan backend dan build web admin sudah diperbarui, lalu muat ulang halaman.';
    if (status === 413) return 'Server menolak ukuran bagian APK. Atur batas unggah PHP dan web server minimal 2 MB.';
    if ([401, 403, 419].includes(status)) return 'Sesi atau izin admin tidak berlaku. Masuk kembali sebelum mengunggah.';
    if (status === 429) return 'Server membatasi jumlah unggahan. Tunggu satu menit, lalu coba lagi.';
    return `Server gagal menerima unggahan (HTTP ${status}). Coba lagi.`;
}

function DeleteReleaseDialog({release, latest, onClose}: {release: Release; latest: boolean; onClose: () => void}) {
    const dialogRef = useRef<HTMLDialogElement>(null);
    const cancelRef = useRef<HTMLButtonElement>(null);
    const titleId = useId();
    const descriptionId = useId();
    const [deleting, setDeleting] = useState(false);
    const [error, setError] = useState('');

    useEffect(() => {
        const previousFocus = document.activeElement as HTMLElement | null;
        const dialog = dialogRef.current;
        dialog?.showModal();
        cancelRef.current?.focus();
        return () => {
            dialog?.close();
            previousFocus?.focus();
        };
    }, []);

    function submit() {
        if (deleting) return;
        setDeleting(true);
        setError('');
        router.delete(`/admin/apk-releases/${release.id}`, {
            preserveScroll: true,
            onSuccess: onClose,
            onError: errors => setError(Object.values(errors).join(' ') || 'Rilis APK gagal dihapus.'),
            onHttpException: response => {
                setError(response.status === 404
                    ? 'Rilis ini sudah tidak tersedia. Muat ulang daftar rilis.'
                    : 'Rilis APK gagal dihapus. Periksa sesi admin lalu coba lagi.');
                return false;
            },
            onNetworkError: () => {
                setError('Status penghapusan belum dapat dipastikan. Periksa daftar rilis setelah koneksi pulih.');
                return false;
            },
            onFinish: () => setDeleting(false),
        });
    }

    return <dialog ref={dialogRef} aria-labelledby={titleId} aria-describedby={descriptionId} onCancel={event => {
        event.preventDefault();
        if (!deleting) onClose();
    }} className="rounded-2xl border border-slate-200 bg-white text-slate-900 shadow-xl backdrop:bg-slate-900/40"
        style={{width: 'min(470px, calc(100% - 32px))', margin: 'auto', maxHeight: '90dvh', overflow: 'auto'}}>
        <header className="flex items-center justify-between gap-3 border-b border-slate-200 p-5">
            <div className="flex items-center gap-3">
                <span className="grid size-11 shrink-0 place-items-center rounded-xl bg-red-50 text-red-700"><Trash2 size={21} aria-hidden="true"/></span>
                <h2 id={titleId} className="text-lg font-semibold">Hapus rilis APK?</h2>
            </div>
            <button type="button" className="icon-button" aria-label="Tutup" disabled={deleting} onClick={onClose}><X size={19}/></button>
        </header>
        <div className="grid gap-4 p-5 text-sm">
            <div className="rounded-lg border border-slate-200 bg-slate-50 px-4 py-3">
                <strong className="block">SEMAR {release.version}</strong>
                <p className="mt-1 text-slate-600">Build {release.build_number} · {(release.size / 1048576).toFixed(1)} MB</p>
            </div>
            <p id={descriptionId}>File APK akan dihapus permanen dari server dan unduhannya akan dinonaktifkan.</p>
            {latest && <p className="rounded-lg bg-amber-50 px-4 py-3 text-amber-900">Pembaruan wajib akan mengikuti rilis terakhir yang masih tersedia. Jika daftar kosong, pembaruan wajib berhenti.</p>}
            {error && <p className="error" role="alert">{error}</p>}
        </div>
        <footer className="flex flex-wrap justify-end gap-2 border-t border-slate-200 px-5 py-4">
            <button ref={cancelRef} type="button" className="secondary" disabled={deleting} onClick={onClose}>Batal</button>
            <button type="button" className="danger-button" disabled={deleting} onClick={submit}>
                <Trash2 size={16} aria-hidden="true"/>{deleting ? 'Menghapus…' : 'Hapus permanen'}
            </button>
        </footer>
    </dialog>;
}

export default function AndroidReleasesPage({releases}: {releases: Release[]}) {
    const fileInput = useRef<HTMLInputElement>(null);
    const form = useForm<{notes: string; apk: File | null}>({notes: '', apk: null});
    const upload = useRef<{id: string; file: File; received: number} | null>(null);
    const running = useRef<AbortController | null>(null);
    const [stage, setStage] = useState<'upload' | 'publish' | null>(null);
    const [received, setReceived] = useState(0);
    const [retryIn, setRetryIn] = useState<number | null>(null);
    const [failure, setFailure] = useState('');
    const [releaseToDelete, setReleaseToDelete] = useState<Release | null>(null);
    useEffect(() => () => running.current?.abort(), []);

    async function publish() {
        const {apk, ...fields} = form.data;
        if (!apk || running.current) return;
        form.clearErrors();
        setFailure('');
        if (!apk.name.toLowerCase().endsWith('.apk')) {
            form.setError('apk', 'Pilih file dengan ekstensi .apk.');
            return;
        }
        if (!apk.size || apk.size > maxBytes) {
            form.setError('apk', 'Pilih APK yang ukurannya antara 1 byte dan 150 MB.');
            return;
        }
        if (upload.current?.file !== apk) upload.current = {id: crypto.randomUUID(), file: apk, received: 0};
        const current = upload.current;
        const controller = new AbortController();
        running.current = controller;
        const finish = () => {
            running.current = null;
            setStage(null);
            setRetryIn(null);
        };
        setStage('upload');
        try {
            let retries = 0;
            while (current.received < apk.size) {
                const end = Math.min(current.received + chunkBytes, apk.size);
                const index = current.received / chunkBytes;
                const body = new FormData();
                body.set('upload_id', current.id);
                body.set('index', String(index));
                body.set('chunk', apk.slice(current.received, end), 'part');
                const cookie = document.cookie.split(';').map(value => value.trim()).find(value => value.startsWith('XSRF-TOKEN='));
                const response = await fetch('/admin/apk-releases?upload=chunk', {
                    method: 'POST', body,
                    headers: {Accept: 'application/json', ...(cookie ? {'X-XSRF-TOKEN': decodeURIComponent(cookie.slice(11))} : {})},
                    signal: AbortSignal.any([controller.signal, AbortSignal.timeout(45000)]),
                });
                if (response.status === 429) {
                    const seconds = retryAfterSeconds(response.headers.get('Retry-After'));
                    if (retries >= 2 || seconds > 120) {
                        throw new Error(`Server membatasi unggahan. Tunggu ${seconds} detik, lalu klik Coba lagi di halaman ini.`);
                    }
                    retries++;
                    setRetryIn(seconds);
                    await waitForRetry(seconds, controller.signal);
                    setRetryIn(null);
                    continue;
                }
                if (!response.ok) throw new Error(uploadError(response.status));
                if (!response.headers.get('Content-Type')?.includes('application/json') || (await response.json()).index !== index) {
                    throw new Error('Server tidak mengonfirmasi bagian APK. Muat ulang halaman jika sesi sudah berakhir.');
                }
                current.received = end;
                retries = 0;
                setReceived(end);
            }
        } catch (error) {
            if (!controller.signal.aborted) {
                setFailure(error instanceof Error && error.name === 'Error'
                    ? error.message : 'Unggahan terhenti karena koneksi atau server belum merespons. Klik Coba lagi untuk melanjutkan.');
                finish();
            }
            return;
        }

        setStage('publish');
        let publishTimeout: ReturnType<typeof setTimeout> | undefined;
        router.post('/admin/apk-releases', {...fields, upload_id: current.id, upload_size: apk.size}, {
            preserveScroll: true,
            onCancelToken: token => {
                publishTimeout = setTimeout(() => {
                    setFailure('Server belum mengonfirmasi rilis. Periksa daftar rilis sebelum mencoba lagi.');
                    token.cancel();
                }, 90000);
            },
            onSuccess: () => {
                form.reset();
                upload.current = null;
                setReceived(0);
                if (fileInput.current) fileInput.current.value = '';
            },
            onError: ({upload_id, ...errors}) => {
                form.setError(errors);
                if (upload_id || errors.apk) {
                    upload.current = null;
                    setReceived(0);
                }
                if (upload_id) form.setError('apk', upload_id);
            },
            onHttpException: response => {setFailure(uploadError(response.status)); return false;},
            onNetworkError: () => {setFailure('Konfirmasi rilis terputus. Periksa daftar rilis sebelum mencoba lagi.'); return false;},
            onFinish: () => {
                clearTimeout(publishTimeout);
                finish();
            },
        });
    }

    return <>
        <section className="panel p-6">
            <h2>Terbitkan APK Android</h2>
            <p className="muted mt-2">Rilis terbaru menjadi pembaruan wajib untuk APK yang sudah mendukung pemeriksaan versi. PWA tidak terpengaruh.</p>
            <form className="mt-6 grid gap-5 sm:grid-cols-2" onSubmit={event => {
                event.preventDefault();
                void publish();
            }}>
                <label className="sm:col-span-2">File APK (maksimal 150 MB)<input ref={fileInput} required disabled={stage !== null} type="file" accept=".apk" onChange={e => {
                    upload.current = null;
                    setReceived(0);
                    setFailure('');
                    form.clearErrors('apk');
                    form.setData('apk', e.target.files?.[0] ?? null);
                }}/><small className="field-error">{form.errors.apk}</small></label>
                <label className="sm:col-span-2">Catatan pembaruan<textarea disabled={stage !== null} rows={3} maxLength={5000} value={form.data.notes} onChange={e => form.setData('notes', e.target.value)}/><small className="field-error">{form.errors.notes}</small></label>
                <div className="sm:col-span-2"><p className="muted mb-4">Versi dan nomor build dibaca otomatis dari file APK. Gunakan APK SEMAR dengan tanda tangan yang sama. Setelah diterbitkan, pengguna APK lama diminta mengunduh dan menyetujui instalasi Android.</p>
                    {form.data.apk && (stage || received > 0) && <div className="mb-3">
                        <progress className="w-full" value={received} max={form.data.apk.size} aria-label="Progres unggah APK"/>
                        <p role="status">{stage === 'publish' ? 'Unggahan selesai. Server sedang memeriksa dan menerbitkan APK.' : `${(received / 1048576).toFixed(1)} dari ${(form.data.apk.size / 1048576).toFixed(1)} MB diterima server.`}</p>
                    </div>}
                    {retryIn !== null && <p role="status" className="mb-3">Server meminta jeda. Unggahan otomatis dilanjutkan setelah {retryIn} detik.</p>}
                    {failure && <p className="field-error mb-3" role="alert">{failure}</p>}
                    <button className="primary" disabled={stage !== null}><Upload size={17}/>{stage === 'upload' ? 'Mengunggah…' : stage === 'publish' ? 'Memeriksa APK & menerbitkan…' : failure ? 'Coba lagi' : 'Unggah & terbitkan (wajib update)'}</button>
                </div>
            </form>
        </section>
        <section className="panel"><DataTable headers={['Versi / build', 'Ukuran', 'Catatan pembaruan', 'Diterbitkan (WIB)', 'APK']} empty={!releases.length} emptyTitle="Belum ada rilis APK" emptyDescription="Unggah APK pertama untuk mengaktifkan informasi versi.">
            {releases.map((release, index) => <tr key={release.id}>
                <td><strong>{release.version}</strong><small className="cell-sub">Build {release.build_number}{index === 0 ? ' · Terbaru' : ''}</small></td>
                <td>{(release.size / 1048576).toFixed(1)} MB</td>
                <td className="whitespace-pre-wrap">{release.notes || '—'}</td>
                <td>{dateTime(release.created_at)}</td>
                <td><div className="flex flex-wrap gap-2">
                    <a className="secondary" href={release.download_url}><Download size={16}/>Unduh</a>
                    <button type="button" className="secondary" disabled={stage !== null} onClick={() => setReleaseToDelete(release)} aria-label={`Hapus APK build ${release.build_number}`}><Trash2 size={16}/>Hapus</button>
                </div></td>
            </tr>)}
        </DataTable></section>
        {releaseToDelete && <DeleteReleaseDialog release={releaseToDelete}
            latest={releaseToDelete.id === releases[0]?.id} onClose={() => setReleaseToDelete(null)}/>}
    </>;
}
