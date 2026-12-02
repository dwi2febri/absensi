import {useEffect, useId, useRef, useState} from 'react';
import {useHttp} from '@inertiajs/react';
import {X} from 'lucide-react';

type Employee = {id: number; name: string; nip: string};
type ResetResult = {message: string; temporary_password: string | null};

export default function EmployeePasswordResetDialog({employee, onClose}: {employee: Employee; onClose: () => void}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    const reset = useHttp<{confirmed: boolean}, ResetResult>({confirmed: true});
    const [result, setResult] = useState<ResetResult | null>(null);
    const [error, setError] = useState('');

    useEffect(() => {
        const previousFocus = document.activeElement as HTMLElement | null;
        dialog.current?.showModal();
        return () => previousFocus?.focus();
    }, []);

    function submit() {
        if (reset.processing || result) return;
        setError('');
        void reset.post(`/admin/employees/${employee.id}/reset-password`, {
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
            },
            onSuccess: response => {
                if (typeof response?.message === 'string') setResult(response);
                else setError('Hasil reset belum dapat dipastikan. Periksa status di SSO sebelum mengulang.');
            },
            onError: errors => setError(Object.values(errors).flat().join(' ')),
            onHttpException: response => {
                let message = response.status === 419
                    ? 'Sesi admin berakhir. Muat ulang halaman dan masuk kembali.'
                    : 'Reset SSO belum dapat diselesaikan.';
                try {
                    const body = JSON.parse(response.data);
                    if (typeof body.error?.message === 'string') message = body.error.message;
                } catch {
                    // Use the default message for responses outside the API contract.
                }
                setError(message);
                return false;
            },
            onNetworkError: () => {
                setError('Hasil reset belum dapat dipastikan. Periksa koneksi dan status di SSO sebelum mengulang.');
                return false;
            },
        }).catch(() => {});
    }

    return <dialog ref={dialog} className="modal employee-password-dialog" aria-labelledby={titleId} onCancel={event => {
        event.preventDefault();
        if (!reset.processing) onClose();
    }}>
        <header>
            <div><h2 id={titleId}>Reset password SSO</h2><p className="muted">{employee.name} · {employee.nip}</p></div>
            <button type="button" className="icon-button" aria-label="Tutup" disabled={reset.processing} onClick={onClose}><X size={20}/></button>
        </header>
        <form onSubmit={event => {event.preventDefault(); submit();}}>
            {result ? <div role="status">
                <p>{result.message}</p>
                {result.temporary_password
                    ? <p>Password sementara <strong><code>{result.temporary_password}</code></strong>. Sampaikan secara pribadi kepada pegawai dan minta untuk segera menggantinya.</p>
                    : <p>SSO mengatur password sementara dalam format tanggal lahir DDMMYY.</p>}
            </div> : <p>SSO akan mengatur password sementara berdasarkan tanggal lahir (DDMMYY). Perubahan berlaku pada aplikasi yang memakai akun SSO ini. Sesi Ruang Hadir pegawai akan diakhiri.</p>}
            {error && <p className="field-error" role="alert">{error}</p>}
            <footer>
                <button type="button" className="secondary" onClick={onClose} disabled={reset.processing} autoFocus>{result ? 'Tutup' : 'Batal'}</button>
                {!result && <button className="primary" disabled={reset.processing}>{reset.processing ? 'Memproses…' : 'Ya, reset password SSO'}</button>}
            </footer>
        </form>
    </dialog>;
}
