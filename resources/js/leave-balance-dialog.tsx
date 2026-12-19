import React, { useEffect, useRef, useState } from 'react';
import { useForm } from '@inertiajs/react';
import { CalendarDays, Info, X } from 'lucide-react';
import { DataTable } from './components';
import { NumberControl, SelectControl } from './controls';

export type LeaveSummary = {
    year: number; granted_days: number; used_days: number; remaining_days: number; pending_days: number; unlimited?: boolean;
};

type LeaveTypeSummary = LeaveSummary & { leave_type_id: number; name: string; active: boolean };

export default function LeaveBalanceDialog({ employee, initial, years, onClose }: {
    employee: { id: number; name: string; nip: string }; initial: LeaveSummary; years: number[]; onClose: () => void;
}) {
    const ref = useRef<HTMLElement>(null);
    const form = useForm({ year: initial.year, days: initial.granted_days, leave_type_id: 1 });
    const [summaries, setSummaries] = useState<LeaveTypeSummary[]>([]);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState('');
    const [reload, setReload] = useState(0);
    useEffect(() => {
        const previous = document.activeElement as HTMLElement;
        ref.current?.querySelector<HTMLButtonElement>('[role=combobox]')?.focus();
        return () => previous?.focus();
    }, []);
    useEffect(() => {
        const handle = (event: KeyboardEvent) => { if (event.key === 'Escape' && !form.processing) onClose(); };
        document.addEventListener('keydown', handle);
        return () => document.removeEventListener('keydown', handle);
    }, [form.processing, onClose]);
    useEffect(() => {
        const abort = new AbortController();
        setLoading(true); setLoadError('');
        fetch(`/admin/employees/${employee.id}/leave-balance?year=${form.data.year}&by_type=1`, {
            signal: abort.signal, credentials: 'same-origin', headers: { Accept: 'application/json' },
        }).then(async response => {
            if (!response.ok) throw new Error('Saldo cuti belum dapat dimuat. Silakan coba lagi.');
            return response.json();
        }).then(({data}: {data: LeaveTypeSummary[]}) => {
            if (abort.signal.aborted) return;
            const selected = data.find(item => item.leave_type_id === form.data.leave_type_id) ?? data[0];
            setSummaries(data);
            if (selected) form.setData(values => ({ ...values, days: selected.granted_days, leave_type_id: selected.leave_type_id }));
            setLoading(false);
        }).catch(error => {
            if (abort.signal.aborted) return;
            setLoadError(error instanceof Error ? error.message : 'Gagal memuat saldo cuti.'); setLoading(false);
        });
        return () => abort.abort();
    }, [employee.id, form.data.year, reload]);
    const summary = summaries.find(item => item.leave_type_id === form.data.leave_type_id);
    const available = !loading && !loadError && summary?.year === form.data.year;
    const changed = available && !summary?.unlimited && form.data.days !== summary?.granted_days;
    return <div className="modal-shade"><section ref={ref} className="modal modal-wide leave-dialog" role="dialog" aria-modal="true" aria-labelledby="leave-dialog-title" aria-describedby="leave-dialog-description"
        onKeyDown={event => {
            if (event.key !== 'Tab') return;
            const items = Array.from(ref.current?.querySelectorAll<HTMLElement>('button:not([disabled]),input:not([disabled]),select:not([disabled])') || []).filter(element => element.tabIndex >= 0 && element.getClientRects().length);
            const first = items[0], last = items.at(-1);
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
            if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
        }}>
        <header><div className="leave-dialog-heading"><span className="leave-heading-icon"><CalendarDays size={22}/></span><div><h2 id="leave-dialog-title">Saldo cuti pegawai</h2><p>{employee.name}<span className="leave-employee-id">ID {employee.nip}</span></p></div></div>
            <button type="button" className="icon-button" disabled={form.processing} onClick={onClose} aria-label="Tutup saldo cuti"><X size={19}/></button></header>
        <form onSubmit={event => { event.preventDefault(); if (!changed) return; form.put(`/admin/employees/${employee.id}/leave-balance`, { preserveScroll: true, onSuccess: onClose }); }}>
            <p id="leave-dialog-description" className="leave-policy-note">Saldo dihitung per jenis cuti dan tahun. Jatah mengikuti master cuti atau pengaturan khusus pegawai.</p>
            <div className="leave-year-field"><label>Tahun cuti<SelectControl label="Tahun cuti" value={form.data.year} disabled={form.processing} required options={years.map(year=>({value:year,label:String(year)}))}
                onChange={value=>{form.clearErrors();form.setData('year',Number(value));}}/></label><span>1 Januari – 31 Desember {form.data.year}</span></div>
            {available && <div className="panel">
                <DataTable headers={['Jenis cuti', 'Jatah (hari)', 'Dipakai (hari)', 'Sisa (hari)']} scrollLabel="Saldo per jenis cuti">
                    {summaries.map(item => <tr key={item.leave_type_id}>
                        <td>{item.name}{!item.active && <small className="cell-sub">Nonaktif</small>}</td>
                        <td>{item.unlimited ? 'Tanpa batas' : item.granted_days}</td><td>{item.used_days}</td><td><strong>{item.unlimited ? 'Tanpa batas' : item.remaining_days}</strong></td>
                    </tr>)}
                </DataTable>
            </div>}
            {loading && <p className="leave-status-text" role="status">Memuat saldo tahun {form.data.year}…</p>}
            {loadError && <div className="error" role="alert">{loadError} <button type="button" className="text-button" onClick={()=>setReload(value=>value+1)}>Coba lagi</button></div>}
            {available && summary && <>
                <label className="leave-grant-field">Jenis cuti untuk penyesuaian<SelectControl label="Jenis cuti untuk penyesuaian" value={summary.leave_type_id} disabled={form.processing}
                    options={summaries.map(item => ({value: item.leave_type_id, label: item.name}))}
                    onChange={value => {
                        const selected = summaries.find(item => item.leave_type_id === Number(value));
                        if (!selected) return;
                        form.clearErrors();
                        form.setData(values => ({ ...values, leave_type_id: selected.leave_type_id, days: selected.granted_days }));
                    }}/></label>
                {summary.pending_days > 0 && <div className="leave-pending-note"><Info size={16}/><span>{summary.pending_days} hari sedang menunggu persetujuan dan belum mengurangi saldo.</span></div>}
                {summary.unlimited ? <p>Jenis cuti ini tidak memiliki batas kuota.</p> : <label className="leave-grant-field">Jatah khusus pegawai tahun ini (hari)<NumberControl label="Jatah khusus pegawai tahun ini" min={summary.used_days} max={366} required disabled={form.processing} value={form.data.days} onChange={value=>form.setData('days',Number(value))}/>
                    {changed && <span className="leave-field-help">Sisa setelah perubahan {Math.max(0, form.data.days - summary.used_days)} hari.</span>}
                    {form.errors.days&&<span className="field-error">{form.errors.days}</span>}</label>}
            </>}
            {form.errors.leave_type_id&&<div className="error">{form.errors.leave_type_id}</div>}
            {form.errors.year&&<div className="error">{form.errors.year}</div>}
            <footer><button type="button" className="secondary" disabled={form.processing} onClick={onClose}>Batal</button><button className="primary" disabled={!changed||form.processing}>{form.processing?'Menyimpan…':'Simpan jatah'}</button></footer>
        </form>
    </section></div>;
}
