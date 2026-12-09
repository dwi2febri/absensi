import { useEffect, useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { router } from '@inertiajs/react';
import { Clock3, MapPin, X } from 'lucide-react';
import { Badge, DataTable } from './components';

type Employee = {id: number; name: string; nip: string};
type Assignment = {id: number; employee_id: number; attendance_location_id: number; valid_from: string; valid_until: string | null};
type Placement = {id: number; employee_id: number; office_id: number; valid_from: string; valid_until: string | null};
type NamedRecord = {id: number; name: string};
type Props = {
    mode: 'locations' | 'placements'; employees: Employee[]; assignments: Assignment[]; history: Placement[];
    locations: NamedRecord[]; offices: NamedRecord[]; canManage: boolean; today: string; onClose: () => void;
};

export default function EmployeeHistoryDialog({mode, employees, assignments, history, locations, offices, canManage, today, onClose}: Props) {
    const dialog = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    const [pending, setPending] = useState<number | null>(null);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const isLocations = mode === 'locations';
    const title = isLocations ? 'Penugasan lokasi tambahan' : 'Riwayat penempatan';
    const count = isLocations ? assignments.length : history.length;
    const employeeMap = new Map(employees.map(employee => [employee.id, employee]));
    const locationMap = new Map(locations.map(location => [location.id, location.name]));
    const officeMap = new Map(offices.map(office => [office.id, office.name]));
    useEffect(() => {
        const previous = document.activeElement as HTMLElement | null;
        const overflow = document.body.style.overflow;
        const element = dialog.current;
        document.body.style.overflow = 'hidden';
        element?.showModal();
        return () => {
            element?.close();
            document.body.style.overflow = overflow;
            if (previous?.isConnected) previous.focus({preventScroll: true});
        };
    }, []);
    const identity = (id: number) => <><strong>{employeeMap.get(id)?.name || `Pegawai #${id}`}</strong><small className="cell-sub">{employeeMap.get(id)?.nip}</small></>;
    const revoke = (id: number) => {
        if (pending !== null) return;
        setPending(id); setError(''); setNotice('');
        router.delete(`/admin/location-assignments/${id}`, {
            preserveScroll: true,
            onSuccess: () => setNotice('Penugasan lokasi berhasil dicabut.'),
            onError: errors => setError(Object.values(errors).join(' ')),
            onFinish: () => setPending(null),
        });
    };
    return createPortal(<dialog ref={dialog} aria-labelledby={titleId}
        className="rounded-2xl border border-slate-200 bg-white p-0 text-slate-900 shadow-2xl backdrop:bg-slate-900/45"
        style={{width: 'min(1100px, calc(100vw - 32px))', maxHeight: '90dvh', margin: 'auto'}}
        onCancel={event => {event.preventDefault(); if (pending === null) onClose();}}>
        <header className="flex items-start justify-between gap-4 border-b border-slate-200 p-5">
            <div><h2 id={titleId} className="flex items-center gap-2 text-lg font-semibold">{isLocations ? <MapPin size={20}/> : <Clock3 size={20}/>} {title}</h2>
                <p className="mt-2 text-sm text-slate-500">{count.toLocaleString('id-ID')} catatan · Mengikuti pegawai pada halaman dan filter yang sedang ditampilkan.</p></div>
            <button type="button" className="secondary" aria-label={`Tutup ${title.toLocaleLowerCase('id-ID')}`} disabled={pending !== null} onClick={onClose}><X size={18}/></button>
        </header>
        {(error || notice) && <div className="px-5 pt-4">{error ? <p role="alert" className="error">{error}</p> : <p role="status" className="success">{notice}</p>}</div>}
        <div className="max-h-[60dvh] overflow-auto">
            {isLocations ? <DataTable headers={['Pegawai', 'Lokasi', 'Masa berlaku', 'Status', ...(canManage ? ['Tindakan'] : [])]}
                scrollLabel={title} empty={!assignments.length} emptyTitle="Belum ada penugasan lokasi tambahan" emptyDescription="Tidak ada penugasan untuk pegawai pada halaman ini.">
                {assignments.map(assignment => {
                    const from = assignment.valid_from.slice(0, 10);
                    const until = assignment.valid_until?.slice(0, 10);
                    const ended = !!until && until < today;
                    const upcoming = from > today;
                    return <tr key={assignment.id}><td>{identity(assignment.employee_id)}</td><td>{locationMap.get(assignment.attendance_location_id) || `Lokasi #${assignment.attendance_location_id}`}</td>
                        <td>{from}<small className="cell-sub">s.d. {until || 'seterusnya'}</small></td>
                        <td><Badge value={ended ? 'Selesai' : upcoming ? 'Akan datang' : true}/></td>
                        {canManage && <td>{!ended && <button type="button" className="text-button danger" disabled={pending !== null} onClick={() => revoke(assignment.id)}>{pending === assignment.id ? 'Mencabut…' : 'Cabut'}</button>}</td>}
                    </tr>;
                })}
            </DataTable> : <DataTable headers={['Pegawai', 'Kantor', 'Periode']} scrollLabel={title} empty={!history.length}
                emptyTitle="Belum ada riwayat penempatan" emptyDescription="Tidak ada riwayat untuk pegawai pada halaman ini.">
                {history.map(placement => <tr key={placement.id}><td>{identity(placement.employee_id)}</td><td>{officeMap.get(placement.office_id) || `Kantor #${placement.office_id}`}</td>
                    <td>{placement.valid_from.slice(0, 10)}<small className="cell-sub">s.d. {placement.valid_until?.slice(0, 10) || 'sekarang'}</small></td></tr>)}
            </DataTable>}
        </div>
        <footer className="flex justify-end border-t border-slate-200 p-4"><button type="button" className="secondary" disabled={pending !== null} onClick={onClose}>Tutup</button></footer>
    </dialog>, document.body);
}
