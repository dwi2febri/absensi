import React, { useEffect, useRef, useState } from 'react';
import { useForm } from '@inertiajs/react';
import { CalendarDays, Info, X } from 'lucide-react';
import { NumberControl, SelectControl } from './controls';

export type LeaveSummary = {
    year: number; granted_days: number; used_days: number; remaining_days: number; pending_days: number;
};

export default function LeaveBalanceDialog({ employee, initial, years, onClose }: {
    employee: { id: number; name: string; nip: string }; initial: LeaveSummary; years: number[]; onClose: () => void;
}) {
    const ref = useRef<HTMLElement>(null);
    const form = useForm({ year: initial.year, days: initial.granted_days });
    const [summary, setSummary] = useState(initial);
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
        fetch(`/admin/employees/${employee.id}/leave-balance?year=${form.data.year}`, {
            signal: abort.signal, credentials: 'same-origin', headers: { Accept: 'application/json' },
        }).then(async response => {
            if (!response.ok) throw new Error('Saldo cuti belum dapat dimuat. Silakan coba lagi.');
            return response.json();
        }).then(({data}: {data: LeaveSummary}) => {
            if (abort.signal.aborted) return;
            setSummary(data); form.setData('days', data.granted_days); setLoading(false);
        }).catch(error => {
            if (abort.signal.aborted) return;
            setLoadError(error instanceof Error ? error.message : 'Gagal memuat saldo cuti.'); setLoading(false);
        });
        return () => abort.abort();
    }, [employee.id, form.data.year, reload]);
    const available = !loading && !loadError && summary.year === form.data.year;
    const changed = available && form.data.days !== summary.granted_days;
    const remaining = changed ? Math.max(0, form.data.days - summary.used_days) : summary.remaining_days;
    return <div className="modal-shade"><section ref={ref} className="modal modal-wide leave-dialog" role="dialog" aria-modal="true" aria-labelledby="leave-dialog-title" aria-describedby="leave-dialog-description"
        onKeyDown={event => {
            if (event.key !== 'Tab') return;
            const items = Array.from(ref.current?.querySelectorAll<HTMLElement>('button:not([disabled]),input:not([disabled]),select:not([disabled])') || []).filter(element => element.tabIndex >= 0 && element.getClientRects().length);
            const first = items[0], last = items.at(-1);
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
            if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
        }}>
        <header><div className="leave-dialog-heading"><span className="leave-heading-icon"><CalendarDays size={22}/></span><div><h2 id="leave-dialog-title">Saldo cuti tahunan</h2><p>{employee.name}<span className="leave-employee-id">ID {employee.nip}</span></p></div></div>
            <button type="button" className="icon-button" disabled={form.processing} onClick={onClose} aria-label="Tutup saldo cuti"><X size={19}/></button></header>
        <form onSubmit={event => { event.preventDefault(); if (!available) return; form.put(`/admin/employees/${employee.id}/leave-balance`, { preserveScroll: true, onSuccess: onClose }); }}>
            <p id="leave-dialog-description" className="leave-policy-note">Jatah default <strong>10 hari per tahun</strong>. Saldo dan pemakaian setiap tahun dihitung terpisah.</p>
            <div className="leave-year-field"><label>Tahun cuti<SelectControl label="Tahun cuti" value={form.data.year} disabled={form.processing} required options={years.map(year=>({value:year,label:String(year)}))}
                onChange={value=>{form.clearErrors();form.setData('year',Number(value));}}/></label><span>1 Januari – 31 Desember {form.data.year}</span></div>
            <div className="leave-summary-grid" aria-live="polite" aria-busy={loading}>
                <div><span>Jatah tahunan</span><strong>{available ? form.data.days : '—'}<small>hari</small></strong></div>
                <div><span>Sudah dipakai</span><strong>{available ? summary.used_days : '—'}<small>hari</small></strong></div>
                <div className="leave-remaining-summary"><span>Sisa cuti</span><strong>{available ? remaining : '—'}<small>hari</small></strong>{changed && <small>Setelah perubahan</small>}</div>
            </div>
            {loading && <p className="leave-status-text" role="status">Memuat saldo tahun {form.data.year}…</p>}
            {loadError && <div className="error" role="alert">{loadError} <button type="button" className="text-button" onClick={()=>setReload(value=>value+1)}>Coba lagi</button></div>}
            {available && summary.pending_days > 0 && <div className="leave-pending-note"><Info size={16}/><span>{summary.pending_days} hari sedang menunggu persetujuan dan belum mengurangi saldo.</span></div>}
            <label className="leave-grant-field">Jatah cuti tahun ini (hari)<NumberControl label="Jatah cuti tahun ini" min={available?summary.used_days:0} max={366} required disabled={!available||form.processing} value={form.data.days} onChange={value=>form.setData('days',Number(value))}/>
                <span className="leave-field-help">Sisa dihitung dari jatah dikurangi cuti yang sudah disetujui.</span>{form.errors.days&&<span className="field-error">{form.errors.days}</span>}</label>
            {form.errors.year&&<div className="error">{form.errors.year}</div>}
            <footer><button type="button" className="secondary" disabled={form.processing} onClick={onClose}>Batal</button><button className="primary" disabled={!available||form.processing}>{form.processing?'Menyimpan…':'Simpan jatah'}</button></footer>
        </form>
    </section></div>;
}
