import { useEffect, useRef, useState } from 'react';
import { RotateCcw, Smartphone, X } from 'lucide-react';
import { Badge, DataTable } from './components';

type Device = { id: number; name: string; device_id: string; platform: string; active: boolean };
type Employee = { id: number; name: string; nip: string };

async function requestDevices(url: string, options: RequestInit = {}): Promise<Device[]> {
    const csrfCookie = document.cookie.split(';').map(cookie => cookie.trim()).find(cookie => cookie.startsWith('XSRF-TOKEN='));
    const csrfToken = csrfCookie ? decodeURIComponent(csrfCookie.slice('XSRF-TOKEN='.length)) : undefined;
    const response = await fetch(url, {
        ...options,
        headers: {
            Accept: 'application/json',
            ...(options.body ? { 'Content-Type': 'application/json' } : {}),
            ...(csrfToken ? { 'X-XSRF-TOKEN': csrfToken } : {}),
        },
    });
    if (!response.ok) {
        throw new Error(response.status === 403
            ? 'Anda tidak memiliki akses untuk mengelola perangkat pegawai ini.'
            : response.status === 419
                ? 'Sesi Anda berakhir. Muat ulang halaman untuk masuk kembali.'
                : 'Perangkat belum dapat diproses. Silakan coba lagi.');
    }

    return (await response.json()).data;
}

export default function EmployeeDevicesDialog({ employee, onClose }: { employee: Employee; onClose: () => void }) {
    const dialog = useRef<HTMLElement>(null);
    const cancelReset = useRef<HTMLButtonElement>(null);
    const [devices, setDevices] = useState<Device[] | null>(null);
    const [pending, setPending] = useState<number | 'reset' | null>(null);
    const [confirmReset, setConfirmReset] = useState(false);
    const [notice, setNotice] = useState('');
    const [error, setError] = useState('');
    const [reload, setReload] = useState(0);
    const url = `/admin/employees/${employee.id}/devices`;

    useEffect(() => {
        const previousFocus = document.activeElement as HTMLElement | null;
        dialog.current?.querySelector('button')?.focus();
        return () => previousFocus?.focus();
    }, []);

    useEffect(() => {
        const request = new AbortController();
        requestDevices(url, { signal: request.signal })
            .then(setDevices)
            .catch((failure: Error) => { if (!request.signal.aborted) setError(failure.message); });
        return () => request.abort();
    }, [url, reload]);

    useEffect(() => {
        if (pending !== null) return;
        if (confirmReset) cancelReset.current?.focus();
        else dialog.current?.querySelector('button')?.focus();
    }, [confirmReset, pending]);

    async function update(device?: Device) {
        setPending(device?.id ?? 'reset');
        setError('');
        setNotice('');
        try {
            const rows = device
                ? await requestDevices(`${url}/${device.id}`, { method: 'PATCH', body: JSON.stringify({ active: !device.active }) })
                : await requestDevices(url, { method: 'DELETE', body: JSON.stringify({ confirmed: true }) });
            setDevices(rows);
            setConfirmReset(false);
            setNotice(device
                ? device.active ? 'Perangkat dinonaktifkan. Sesi aplikasi pegawai telah diakhiri.' : 'Perangkat diaktifkan kembali.'
                : 'Perangkat direset. Pegawai dapat masuk dan mendaftarkan perangkat kembali.');
        } catch (failure) {
            setError(failure instanceof Error ? failure.message : 'Perubahan belum dapat disimpan.');
        } finally {
            setPending(null);
        }
    }

    return <div className="modal-shade">
        <section ref={dialog} className="modal modal-wide face-data-dialog" role="dialog" aria-modal="true" aria-labelledby="employee-devices-title" onKeyDown={(event) => {
            if (event.key === 'Escape' && pending === null) {
                if (confirmReset) setConfirmReset(false);
                else onClose();
            }
            if (event.key !== 'Tab') return;
            const buttons = Array.from(dialog.current?.querySelectorAll<HTMLButtonElement>('button:not([disabled])') ?? []);
            const first = buttons[0], last = buttons.at(-1);
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last?.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first?.focus();
            }
        }}>
            <header>
                <div className="face-dialog-heading">
                    <span><Smartphone size={24} aria-hidden="true"/></span>
                    <div><h2 id="employee-devices-title">Perangkat pegawai</h2><p>{employee.name}<span className="face-employee-id">ID {employee.nip}</span></p></div>
                </div>
                <button type="button" className="icon-button" aria-label="Tutup perangkat pegawai" disabled={pending !== null} onClick={onClose}><X size={20}/></button>
            </header>
            <div className="face-data-content" aria-busy={devices === null && !error}>
                {notice && <p className="success notice" role="status">{notice}</p>}
                {error && <p className="error notice" role="alert">{error}</p>}
                {devices === null && !error && <p role="status">Memuat perangkat...</p>}
                {devices === null && error && <button type="button" className="secondary" onClick={() => { setError(''); setReload(value => value + 1); }}>Coba lagi</button>}
                {devices?.some(device => device.active) && <p className="muted">Menonaktifkan perangkat akan mengakhiri semua sesi aplikasi pegawai ini.</p>}
                {devices !== null && <DataTable headers={['Perangkat', 'Platform', 'Status', 'Tindakan']} empty={!devices.length} emptyTitle="Belum ada perangkat terdaftar" emptyDescription="Perangkat akan muncul setelah pegawai masuk dari aplikasi atau web.">
                    {devices.map(device => <tr key={device.id}>
                        <td>{device.name}<small className="cell-sub" style={{ overflowWrap: 'anywhere' }}>{device.device_id}</small></td>
                        <td>{{ web: 'Web', android: 'Android', ios: 'iOS' }[device.platform] ?? device.platform}</td>
                        <td><Badge value={device.active}/></td>
                        <td><button type="button" className={`secondary${device.active ? ' danger' : ''}`} disabled={pending !== null || confirmReset}
                            aria-label={`${device.active ? 'Nonaktifkan' : 'Aktifkan'} ${device.name}, ID ${device.device_id}`}
                            onClick={() => update(device)}>{pending === device.id ? 'Menyimpan...' : device.active ? 'Nonaktifkan' : 'Aktifkan'}</button></td>
                    </tr>)}
                </DataTable>}
            </div>
            <footer className="face-dialog-footer face-reset-footer">
                {confirmReset ? <div className="face-reset-confirmation">
                    <strong>Reset semua perangkat pegawai?</strong>
                    <p>Daftar perangkat dan blokir lama akan dihapus. Sesi aplikasi akan diakhiri dan perangkat didaftarkan ulang saat pegawai masuk kembali.</p>
                    <div>
                        <button ref={cancelReset} type="button" className="secondary" disabled={pending !== null} onClick={() => setConfirmReset(false)}>Batal</button>
                        <button type="button" className="danger-button" disabled={pending !== null} onClick={() => update()}>{pending === 'reset' ? 'Mereset...' : 'Ya, reset perangkat'}</button>
                    </div>
                </div> : <>
                    {devices !== null && <button type="button" className="secondary danger" disabled={pending !== null} onClick={() => setConfirmReset(true)}><RotateCcw size={16}/>Reset semua perangkat</button>}
                    <button type="button" className="secondary" disabled={pending !== null} onClick={onClose}>Tutup</button>
                </>}
            </footer>
        </section>
    </div>;
}
