import React, { useEffect, useRef, useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Camera, MapPin, RefreshCw, Undo2, X } from 'lucide-react';
import GoogleLocationMap from './google-location-map';
import { dateTime } from './components';

type Event = {id: number; action: string; server_time: string; latitude: string | number; longitude: string | number; accuracy_m: number; distance_m: number; effective: boolean; photo_url: string | null; similarity_percent: number | null; location: {name?: string; radius_m?: number}};
type Detail = {employee: {name: string; nip: string; office_name: string}; work_date: string; clocks: Record<string, {time: string | null; source: string | null; correction_id: number | null}>; cancel_correction_url: string; events: Event[]; mapConfig: {apiKey: string; mapId: string}};

function Evidence({event, mapConfig}: {event: Event; mapConfig: Detail['mapConfig']}) {
    const [photoFailed, setPhotoFailed] = useState(false);
    const score = event.similarity_percent == null ? null : Number(event.similarity_percent);
    return <section className="panel overflow-hidden">
        <div className="panel-heading"><div><h3>{event.action === 'check-in' ? 'Clock In' : 'Clock Out'}</h3><p>{dateTime(event.server_time)} WIB</p></div>{score !== null && <span className="badge" style={{background: `hsl(${score * 1.2} 65% 93%)`, color: `hsl(${score * 1.2} 80% 26%)`}}>{score.toLocaleString('id-ID', {maximumFractionDigits: 1})}%</span>}</div>
        <div className="p-5 space-y-4">
            {event.photo_url && !photoFailed ? <img src={event.photo_url} alt={`Foto ${event.action === 'check-in' ? 'Clock In' : 'Clock Out'}`} className="w-full rounded-xl bg-slate-50 object-contain" style={{height: 280}} onError={() => setPhotoFailed(true)}/> : <div className="flex h-48 items-center justify-center gap-2 rounded-xl bg-slate-50 text-slate-500"><Camera size={24}/>{photoFailed ? 'Foto belum dapat dimuat.' : 'Foto transaksi belum tersedia.'}</div>}
            <div><strong className="flex items-center gap-2"><MapPin size={17}/>{event.location.name || 'Titik absensi'}</strong><p className="muted">{event.latitude}, {event.longitude}</p><small className="muted">Akurasi GPS {event.accuracy_m} m · Jarak dari titik kantor {event.distance_m} m</small></div>
            <GoogleLocationMap apiKey={mapConfig.apiKey} mapId={mapConfig.mapId} latitude={Number(event.latitude)} longitude={Number(event.longitude)} radius={0}/>
            <a className="text-link" target="_blank" rel="noreferrer" href={`https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(`${event.latitude},${event.longitude}`)}`}>Buka koordinat di Google Maps</a>
        </div>
    </section>;
}

export default function AttendanceDetailDialog({id, onClose}: {id: number; onClose: () => void}) {
    const ref = useRef<HTMLElement>(null);
    const [data, setData] = useState<Detail | null>(null);
    const [error, setError] = useState('');
    const [reload, setReload] = useState(0);
    const [cancelAction, setCancelAction] = useState<string | null>(null);
    const cancellation = useForm({clock: '', correction_id: 0, reason: ''});
    const startCancellation = (action: string) => {
        cancellation.clearErrors();
        cancellation.setData({clock: action, correction_id: data?.clocks[action]?.correction_id || 0, reason: ''});
        setCancelAction(action);
    };
    const close = useRef(onClose);
    close.current = onClose;
    useEffect(() => {
        if (cancelAction) ref.current?.querySelector<HTMLTextAreaElement>('#cancel-correction-reason')?.focus();
    }, [cancelAction]);
    useEffect(() => {
        const previous = document.activeElement as HTMLElement;
        const overflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        ref.current?.querySelector<HTMLButtonElement>('button')?.focus();
        const escape = (event: KeyboardEvent) => {if (event.key === 'Escape') close.current();};
        document.addEventListener('keydown', escape);
        return () => {document.body.style.overflow = overflow; document.removeEventListener('keydown', escape); if (previous?.isConnected) previous.focus({preventScroll: true});};
    }, []);
    useEffect(() => {
        const controller = new AbortController();
        setData(null); setError('');
        fetch(`/admin/attendance/${id}/detail`, {signal: controller.signal, credentials: 'same-origin', headers: {Accept: 'application/json'}})
            .then(async response => {if (!response.ok) throw new Error('Detail absensi belum dapat dimuat.'); return response.json();})
            .then(response => {if (!controller.signal.aborted) setData(response.data);})
            .catch(cause => {if (!controller.signal.aborted) setError(cause instanceof Error ? cause.message : 'Detail absensi belum dapat dimuat.');});
        return () => controller.abort();
    }, [id, reload]);
    const additional = data?.events.filter(event => !event.effective) || [];
    return <div className="modal-shade"><section ref={ref} className="modal modal-wide face-data-dialog" style={{width: 'min(1180px, 96vw)'}} role="dialog" aria-modal="true" aria-labelledby="attendance-detail-title" onKeyDown={event => {
        if (event.key !== 'Tab') return;
        const elements = Array.from(ref.current?.querySelectorAll<HTMLElement>('button:not([disabled]), a[href], summary, [tabindex="0"]') || []);
        const first = elements[0], last = elements.at(-1);
        if (event.shiftKey && document.activeElement === first) {event.preventDefault(); last?.focus();}
        else if (!event.shiftKey && document.activeElement === last) {event.preventDefault(); first?.focus();}
    }}>
        <header><div><h2 id="attendance-detail-title">Detail kehadiran</h2>{data && <p>{data.employee.name} · {data.employee.nip}<small className="cell-sub">{data.employee.office_name} · {data.work_date}</small></p>}</div><button className="icon-button" aria-label="Tutup detail kehadiran" onClick={onClose}><X size={20}/></button></header>
        <div className="face-data-content" aria-busy={!data && !error}>
            {!data && !error && <p role="status">Memuat foto dan koordinat absensi…</p>}
            {error && <div className="error" role="alert">{error}<button className="text-button" onClick={() => setReload(value => value + 1)}><RefreshCw size={16}/>Coba lagi</button></div>}
            {data && cancelAction && <form className="panel p-5 mb-5 space-y-4" onSubmit={event => {
                event.preventDefault();
                cancellation.post(data.cancel_correction_url, {preserveScroll: true, onSuccess: () => {setCancelAction(null); cancellation.reset(); setReload(value => value + 1);}});
            }}>
                <h3>Batalkan koreksi admin {cancelAction === 'check-in' ? 'Clock In' : 'Clock Out'}?</h3>
                <p className="muted">Jam dikembalikan ke sebelum koreksi admin terakhir. Jika sebelumnya kosong dan ada transaksi kamera, jam kamera dipakai kembali. Foto dan riwayat tetap disimpan.</p>
                <label htmlFor="cancel-correction-reason">Alasan pembatalan<textarea id="cancel-correction-reason" required maxLength={1000} value={cancellation.data.reason} onChange={event => cancellation.setData('reason', event.target.value)} disabled={cancellation.processing}/></label>
                {Object.entries(cancellation.errors).map(([field, message]) => <p key={field} className="error" role="alert">{message}</p>)}
                <div className="flex flex-wrap justify-end gap-3"><button type="button" className="secondary" disabled={cancellation.processing} onClick={() => setCancelAction(null)}>Kembali</button><button className="danger-button" disabled={cancellation.processing}>{cancellation.processing ? 'Membatalkan…' : 'Ya, batalkan koreksi'}</button></div>
            </form>}
            {data && <><div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-2">{['check-in', 'check-out'].map(action => {
                const event = data.events.find(item => item.action === action && item.effective);
                return <div key={action} className="space-y-3">{event ? <Evidence key={event.id} event={event} mapConfig={data.mapConfig}/> : <section className="panel p-5"><h3>{action === 'check-in' ? 'Clock In' : 'Clock Out'}</h3>{data.clocks?.[action]?.time ? <><p className="mt-2 font-semibold">{dateTime(data.clocks[action].time!)} WIB</p><span className="badge neutral mt-2">{data.clocks[action].source==='request'?'Pengajuan disetujui':data.clocks[action].source==='admin'?'Koreksi admin':'Jam sudah tercatat'}</span><p className="muted mt-3">Tidak ada foto, koordinat kamera, atau skor wajah untuk jam ini. Bukti kamera hanya tersedia jika absensi dilakukan melalui kamera.</p></> : <p className="muted">Belum ada jam kehadiran yang tercatat.</p>}</section>}{data.clocks?.[action]?.correction_id && <button type="button" className="danger-button" disabled={cancellation.processing} onClick={() => startCancellation(action)}><Undo2 size={16}/>Batalkan koreksi admin {action === 'check-in' ? 'Clock In' : 'Clock Out'}</button>}</div>;
            })}</div>{additional.length > 0 && <details className="mt-5"><summary className="cursor-pointer font-semibold">Transaksi tambahan ({additional.length})</summary><div className="mt-4 grid grid-cols-1 items-start gap-5 lg:grid-cols-2">{additional.map(event => <Evidence key={event.id} event={event} mapConfig={data.mapConfig}/>)}</div></details>}</>}
        </div>
        <footer className="face-dialog-footer"><button className="secondary" onClick={onClose}>Tutup</button></footer>
    </section></div>;
}
