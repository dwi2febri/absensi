import React, { useEffect, useRef, useState } from 'react';
import { useForm } from '@inertiajs/react';
import { X } from 'lucide-react';
import { DateControl, SelectControl } from './controls';

type Assignment = {id: number; employee_id: number; attendance_location_id: number; valid_from: string; valid_until: string | null; allow_check_in: boolean; allow_check_out: boolean; assignment_reason: string};
type Location = {id: number; name: string};
type AttendanceLocation = Location & {office_id: number; active: boolean; requires_review: boolean};
type Office = {id: number; active: boolean};
type Employee = {id: number; name: string; nip: string};

export default function EmployeeLocationDialog({employee, assignments, locations, offices, defaultLocations = [], today, onClose}: {employee: Employee; assignments: Assignment[]; locations: AttendanceLocation[]; offices: Office[]; defaultLocations?: Location[]; today: string; onClose: () => void}) {
    const defaultIds = defaultLocations.map(location => String(location.id));
    const groups = new Map<string, Assignment[]>();
    const activeAssignments = assignments.filter(item => item.employee_id === employee.id && (!item.valid_until || item.valid_until >= today));
    const permitted = activeAssignments.filter(item => item.allow_check_in || item.allow_check_out);
    for (const assignment of activeAssignments) {
        const related = !assignment.allow_check_in && !assignment.allow_check_out
            ? permitted.find(item => item.valid_from === assignment.valid_from && item.valid_until === assignment.valid_until && item.assignment_reason === assignment.assignment_reason) ?? assignment
            : assignment;
        const key = JSON.stringify([related.valid_from, related.valid_until, related.allow_check_in, related.allow_check_out, related.assignment_reason]);
        groups.set(key, [...(groups.get(key) || []), assignment]);
    }
    const choices = Array.from(groups.values());
    const [selected, setSelected] = useState(0);
    const current = choices[selected] || [];
    const initial = (items: Assignment[]) => ({
        employee_ids: [employee.id], replace_defaults: true, assignment_ids: items.map(item => item.id), location_ids: Array.from(new Set([...defaultIds.filter(id => !items.some(item => String(item.attendance_location_id) === id && !item.allow_check_in && !item.allow_check_out)), ...items.filter(item => item.allow_check_in || item.allow_check_out).map(item => String(item.attendance_location_id))])),
        valid_from: items[0]?.valid_from || today, valid_until: items[0]?.valid_until || '',
        allow_check_in: items.find(item => item.allow_check_in || item.allow_check_out)?.allow_check_in ?? true, allow_check_out: items.find(item => item.allow_check_in || item.allow_check_out)?.allow_check_out ?? true,
        assignment_reason: items[0]?.assignment_reason || '',
    });
    const form = useForm(initial(current));
    const ref = useRef<HTMLElement>(null);
    const errorSummary = useRef<HTMLDivElement>(null);
    const activeOfficeIds = new Set(offices.filter(office => office.active).map(office => office.id));
    const availableLocations = locations.filter(location => location.active && !location.requires_review && activeOfficeIds.has(location.office_id));
    const availableIds = new Set(availableLocations.map(location => String(location.id)));
    const locationOptions = [
        ...defaultLocations.filter(location => availableIds.has(String(location.id))).map(location => ({value: String(location.id), label: `${location.name} (Default kantor)`})),
        ...availableLocations.filter(location => !defaultIds.includes(String(location.id))).map(location => ({value: String(location.id), label: location.name})),
        ...form.data.location_ids.filter(id => !availableIds.has(id)).map(id => ({
            value: id,
            label: `${locations.find(location => String(location.id) === id)?.name ?? `Lokasi #${id}`} (tidak tersedia)`,
        })),
    ];
    useEffect(() => {
        errorSummary.current?.focus();
    }, [form.errors]);
    useEffect(() => {
        const previous = document.activeElement as HTMLElement;
        const previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        ref.current?.querySelector<HTMLButtonElement>('button')?.focus();
        return () => {document.body.style.overflow = previousOverflow; previous?.focus();};
    }, []);
    return <div className="modal-shade"><section ref={ref} className="modal modal-wide" role="dialog" aria-modal="true" aria-labelledby="employee-location-title" onKeyDown={event => {
        if (event.key === 'Escape' && !form.processing) onClose();
        if (event.key !== 'Tab') return;
        const elements = Array.from(ref.current?.querySelectorAll<HTMLElement>('button:not([disabled]), input:not([disabled]), textarea:not([disabled])') || []);
        const first = elements[0], last = elements.at(-1);
        if (event.shiftKey && document.activeElement === first) {event.preventDefault(); last?.focus();}
        else if (!event.shiftKey && document.activeElement === last) {event.preventDefault(); first?.focus();}
    }}>
        <header><div><h2 id="employee-location-title">Edit lokasi pegawai</h2><p className="muted">{employee.name} ({employee.nip})</p><p className="muted">Centang lokasi yang diizinkan. Lokasi default kantor bisa dilepas atau diganti khusus pegawai ini selama masa berlaku penugasan.</p></div><button type="button" className="icon-button" disabled={form.processing} aria-label="Tutup edit lokasi" onClick={onClose}><X size={20}/></button></header>
        <form noValidate onSubmit={event => {
            event.preventDefault();
            const options = {preserveScroll: true, onSuccess: onClose};
            form.put(`/admin/employees/${employee.id}/location-assignments`, options);
        }}>
            <fieldset className="form-fields" disabled={form.processing} style={{border: 0, margin: 0, minWidth: 0}}>
                {form.hasErrors && <div ref={errorSummary} className="error" role="alert" tabIndex={-1}>
                    <strong>Perubahan belum tersimpan</strong>
                    {Array.from(new Set(Object.values(form.errors))).map(error => <p key={error}>{error}</p>)}
                </div>}
                {choices.length > 1 && <label>Penugasan tersimpan<SelectControl label="Pilih penugasan tersimpan" value={String(selected)} options={choices.map((group, index) => ({value: String(index), label: `${group.map(item => locations.find(location => location.id === item.attendance_location_id)?.name || `Lokasi #${item.attendance_location_id}`).join(', ')} (${group[0].valid_from})`}))} onChange={value => {const index = Number(value); setSelected(index); form.setData(initial(choices[index] || [])); form.clearErrors();}}/></label>}
                <label>Lokasi yang diizinkan <span className="required">*</span><SelectControl label="Lokasi yang diizinkan" multiple required value={form.data.location_ids} options={locationOptions} disabled={!locationOptions.length} onChange={(value: string[]) => form.setData('location_ids', value)}/>
                    {!availableLocations.length && <small className="muted">Belum ada titik yang bisa dipakai. Aktifkan dan setujui titik di Cabang &amp; kantor.</small>}
                </label>
                <label>Berlaku mulai <span className="required">*</span><DateControl label="Berlaku mulai" required value={form.data.valid_from} onChange={value => form.setData('valid_from', value)}/></label>
                <label>Berlaku sampai (opsional)<DateControl label="Berlaku sampai" value={form.data.valid_until} min={form.data.valid_from} onChange={value => form.setData('valid_until', value)}/></label>
                <label className="checkbox-field"><input type="checkbox" checked={form.data.allow_check_in} onChange={event => form.setData('allow_check_in', event.target.checked)}/>Izinkan Clock In</label>
                <label className="checkbox-field"><input type="checkbox" checked={form.data.allow_check_out} onChange={event => form.setData('allow_check_out', event.target.checked)}/>Izinkan Clock Out</label>
                <label>Alasan penugasan <span className="required">*</span><textarea required maxLength={1000} value={form.data.assignment_reason} onChange={event => form.setData('assignment_reason', event.target.value)}/></label>
            </fieldset>
            <footer><button type="button" className="secondary" onClick={onClose} disabled={form.processing}>Batal</button><button className="primary" disabled={form.processing}>{form.processing ? 'Menyimpan...' : 'Simpan perubahan'}</button></footer>
        </form>
    </section></div>;
}
