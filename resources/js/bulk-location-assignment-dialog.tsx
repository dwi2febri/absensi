import React, { useEffect, useRef, useState } from 'react';
import { useForm } from '@inertiajs/react';
import { X, Search, Users, MapPin, CalendarDays, Check, LoaderCircle } from 'lucide-react';
import { DateControl, NumberControl, SelectControl } from './controls';
import GoogleLocationMap from './google-location-map';
import '../css/bulk-location-assignment.css';

type Office = {id: number; code: string; name: string; type: string; active: boolean};
type Employee = {id: number; name: string; nip: string; office_id: number; position: string | null};
type Location = {id: number; office_id: number; name: string; active: boolean; requires_review: boolean; assignment_only: boolean; latitude: number; longitude: number; radius_m: number};
type Props = {offices: Office[]; locations: Location[]; today: string; mapConfig?: {apiKey: string; mapId?: string}; onClose: () => void};

export default function BulkLocationAssignmentDialog({offices, locations, today, mapConfig, onClose}: Props) {
    const [officeIds, setOfficeIds] = useState<string[]>([]);
    const [employees, setEmployees] = useState<Employee[]>([]);
    const [loading, setLoading] = useState(false);
    const [loadError, setLoadError] = useState('');
    const [query, setQuery] = useState('');
    const ref = useRef<HTMLElement>(null);
    const form = useForm({employee_ids: [] as number[], location_mode: 'existing', location_ids: [] as number[],
        map_location: {name: '', latitude: '', longitude: '', radius_m: 100}, valid_from: today, valid_until: today,
        allow_check_in: true, allow_check_out: true, assignment_reason: ''});
    const officeKey = officeIds.slice().sort().join(',');
    useEffect(() => {
        const abort = new AbortController();
        setEmployees([]); setLoadError(''); setQuery(''); form.setData('employee_ids', []);
        if (!officeKey) {setLoading(false); return;}
        setLoading(true);
        const params = new URLSearchParams();
        officeKey.split(',').forEach(id => params.append('office_ids[]', id));
        fetch(`/admin/location-assignment-options?${params}`, {signal: abort.signal, headers: {Accept: 'application/json'}, credentials: 'same-origin'})
            .then(async response => {if (!response.ok) throw new Error('Daftar pegawai belum dapat dimuat. Periksa akses kantor dan coba lagi.'); return response.json();})
            .then(result => {if (abort.signal.aborted) return; setEmployees(result.employees); form.setData('employee_ids', result.employees.map((employee: Employee) => employee.id));})
            .catch(error => {if (!abort.signal.aborted) setLoadError(error.message);})
            .finally(() => {if (!abort.signal.aborted) setLoading(false);});
        return () => abort.abort();
    }, [officeKey]);
    useEffect(() => {
        const previous = document.activeElement as HTMLElement;
        const overflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden'; ref.current?.querySelector<HTMLButtonElement>('button')?.focus();
        return () => {document.body.style.overflow = overflow; previous?.focus();};
    }, []);
    const officeName = (id: number) => offices.find(office => office.id === id)?.name || 'Kantor';
    const search = query.trim().toLocaleLowerCase('id-ID');
    const visible = employees.filter(employee => `${employee.name} ${employee.nip} ${employee.position || ''}`.toLocaleLowerCase('id-ID').includes(search));
    const selected = new Set(form.data.employee_ids);
    const readyLocations = locations.filter(location => location.active && !location.requires_review && !location.assignment_only && offices.some(office => office.id === location.office_id && office.active));
    const currentLocation = readyLocations.find(location => location.id === form.data.location_ids[0]);
    const allVisibleSelected = visible.length > 0 && visible.every(employee => selected.has(employee.id));
    function toggleVisible() {
        const next = new Set(selected); visible.forEach(employee => allVisibleSelected ? next.delete(employee.id) : next.add(employee.id));
        form.setData('employee_ids', [...next]);
    }
    return <div className="modal-shade"><section ref={ref} className="modal modal-wide bulk-location-dialog" role="dialog" aria-modal="true" aria-labelledby="bulk-location-title" onKeyDown={event => {
        if (event.key === 'Escape' && !form.processing) onClose();
        if (event.key !== 'Tab') return;
        const elements = Array.from(ref.current?.querySelectorAll<HTMLElement>('button:not([disabled]),input:not([disabled]),textarea:not([disabled]),[tabindex="0"]') || []).filter(element => element.getClientRects().length);
        const first = elements[0], last = elements.at(-1);
        if (event.shiftKey && document.activeElement === first) {event.preventDefault(); last?.focus();}
        else if (!event.shiftKey && document.activeElement === last) {event.preventDefault(); first?.focus();}
    }}>
        <header><div><h2 id="bulk-location-title">Penugasan lokasi massal</h2><p>Pilih kantor dan peserta, lalu tentukan lokasi serta masa penugasan.</p></div><button type="button" className="icon-button" aria-label="Tutup penugasan massal" disabled={form.processing} onClick={onClose}><X size={20}/></button></header>
        <form onSubmit={event => {event.preventDefault(); if (loading || !selected.size) return; form.post('/admin/location-assignments/bulk', {preserveScroll: true, onSuccess: onClose});}}>
            <fieldset disabled={form.processing} className="bulk-location-fields">
                <section className="bulk-participants"><h3><Users size={18}/>1. Pilih pegawai</h3>
                    <label className="bulk-field">Kantor penempatan <span className="required">*</span><SelectControl label="Pilih kantor penempatan" multiple value={officeIds} onChange={value => setOfficeIds(value.map(String))} placeholder="Pilih kantor pusat, wilayah, cabang, atau kas" options={offices.filter(office => office.active).map(office => ({value: String(office.id), label: `${office.code} - ${office.name}`}))}/></label>
                    <p className="bulk-help">Semua pegawai aktif di kantor terpilih otomatis dicentang. Hapus centang pegawai yang tidak ikut.</p>
                    <div className="bulk-roster"><div className="bulk-roster-toolbar"><div className="bulk-search"><Search size={16}/><input className="search-input" aria-label="Cari peserta penugasan" placeholder="Cari nama, ID, atau jabatan..." value={query} onChange={event => setQuery(event.target.value)}/></div><label className="checkbox-field"><input type="checkbox" checked={allVisibleSelected} disabled={loading || !visible.length} onChange={toggleVisible}/>Pilih semua yang tampil <strong>{selected.size}/{employees.length}</strong></label></div>
                        <div className="bulk-roster-list" aria-busy={loading}>{loading ? <p className="bulk-empty" role="status"><LoaderCircle size={18}/>Memuat pegawai...</p> : loadError ? <p className="bulk-empty error" role="alert">{loadError}</p> : !employees.length ? <p className="bulk-empty">{officeIds.length ? 'Tidak ada pegawai aktif di kantor yang dipilih.' : 'Pilih kantor untuk menampilkan daftar pegawai.'}</p> : !visible.length ? <p className="bulk-empty">Pegawai tidak ditemukan.</p> : visible.map(employee => <label className={`bulk-employee ${selected.has(employee.id) ? 'is-selected' : ''}`} key={employee.id}><input type="checkbox" checked={selected.has(employee.id)} onChange={event => {const next = new Set(selected); event.target.checked ? next.add(employee.id) : next.delete(employee.id); form.setData('employee_ids', [...next]);}}/><span><strong>{employee.name}</strong><small>ID {employee.nip}{employee.position ? ` - ${employee.position}` : ''}</small><small>{officeName(employee.office_id)}</small></span></label>)}</div>
                    </div>
                </section>
                <section className="bulk-destination"><h3><MapPin size={18}/>2. Tentukan lokasi</h3>
                    <div className="bulk-location-modes" role="group" aria-label="Sumber lokasi penugasan">{[{value: 'existing', label: 'Titik kantor yang tersedia'}, {value: 'map', label: 'Titik acara di peta'}].map(mode => <button type="button" key={mode.value} aria-pressed={form.data.location_mode === mode.value} onClick={() => form.setData('location_mode', mode.value)}>{mode.label}</button>)}</div>
                    {form.data.location_mode === 'existing' ? <><label className="bulk-field">Titik absensi kantor <span className="required">*</span><SelectControl label="Pilih titik kantor atau kantor kas" required value={form.data.location_ids[0] || ''} onChange={value => form.setData('location_ids', value ? [Number(value)] : [])} options={readyLocations.map(location => ({value: location.id, label: `${officeName(location.office_id)} - ${location.name}`}))} placeholder="Cari titik kantor / kantor kas..."/></label>{currentLocation && <><p className="bulk-help">{currentLocation.name} / radius {currentLocation.radius_m} meter</p><GoogleLocationMap apiKey={mapConfig?.apiKey || ''} mapId={mapConfig?.mapId} latitude={Number(currentLocation.latitude)} longitude={Number(currentLocation.longitude)} radius={currentLocation.radius_m}/></>}</> : <>
                        <label className="bulk-field">Nama lokasi acara <span className="required">*</span><input required maxLength={255} placeholder="Contoh Acara Simpang Lima" value={form.data.map_location.name} onChange={event => form.setData('map_location', {...form.data.map_location, name: event.target.value})}/></label>
                        <GoogleLocationMap apiKey={mapConfig?.apiKey || ''} mapId={mapConfig?.mapId} latitude={form.data.map_location.latitude === '' ? null : Number(form.data.map_location.latitude)} longitude={form.data.map_location.longitude === '' ? null : Number(form.data.map_location.longitude)} radius={form.data.map_location.radius_m} onMove={(latitude, longitude) => form.setData(current => ({...current, map_location: {...current.map_location, latitude: String(latitude), longitude: String(longitude)}}))}/>
                        <div className="bulk-coordinate-fields"><label className="bulk-field">Latitude<input type="number" required min={-90} max={90} step="any" value={form.data.map_location.latitude} onChange={event => form.setData('map_location', {...form.data.map_location, latitude: event.target.value})}/></label><label className="bulk-field">Longitude<input type="number" required min={-180} max={180} step="any" value={form.data.map_location.longitude} onChange={event => form.setData('map_location', {...form.data.map_location, longitude: event.target.value})}/></label></div>
                        <label className="bulk-field">Radius (meter)<NumberControl label="Radius lokasi acara" min={10} max={2000} required value={form.data.map_location.radius_m} onChange={value => form.setData('map_location', {...form.data.map_location, radius_m: Number(value)})}/></label>
                        <p className="bulk-help">Titik acara berlaku hanya untuk peserta terpilih selama masa penugasan.</p>
                    </>}
                </section>
                <section className="bulk-period"><h3><CalendarDays size={18}/>3. Masa penugasan</h3><div className="bulk-coordinate-fields"><label className="bulk-field">Tanggal mulai <span className="required">*</span><DateControl label="Tanggal mulai penugasan" required value={form.data.valid_from} onChange={value => form.setData(current => ({...current, valid_from: value, valid_until: current.valid_until < value ? value : current.valid_until}))}/></label><label className="bulk-field">Tanggal berakhir <span className="required">*</span><DateControl label="Tanggal akhir penugasan" required min={form.data.valid_from} value={form.data.valid_until} onChange={value => form.setData('valid_until', value)}/></label></div>
                    <p className="bulk-expiry-note">Berlaku sampai pukul 23.59 WIB pada tanggal akhir. Setelah itu, lokasi penugasan otomatis tidak tersedia untuk absensi. Riwayat penugasan tetap tersimpan.</p>
                    <div className="bulk-permissions"><label className="checkbox-field"><input type="checkbox" checked={form.data.allow_check_in} onChange={event => form.setData('allow_check_in', event.target.checked)}/>Izinkan Clock In</label><label className="checkbox-field"><input type="checkbox" checked={form.data.allow_check_out} onChange={event => form.setData('allow_check_out', event.target.checked)}/>Izinkan Clock Out</label></div>
                    <label className="bulk-field">Alasan penugasan <span className="required">*</span><textarea required maxLength={1000} rows={2} placeholder="Contoh Penugasan acara sehari di Simpang Lima" value={form.data.assignment_reason} onChange={event => form.setData('assignment_reason', event.target.value)}/></label>
                </section>
            </fieldset>
            {Object.entries(form.errors).map(([key, error]) => <p className="field-error" role="alert" key={key}>{error}</p>)}
            <footer><span className="bulk-summary">{selected.size} pegawai terpilih</span><button type="button" className="secondary" disabled={form.processing} onClick={onClose}>Batal</button><button className="primary" disabled={form.processing || loading || !!loadError || !selected.size}><Check size={17}/>{form.processing ? 'Menyimpan...' : 'Simpan penugasan'}</button></footer>
        </form>
    </section></div>;
}
