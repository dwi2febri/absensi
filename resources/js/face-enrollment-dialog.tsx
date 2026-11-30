import React, { useEffect, useRef, useState } from 'react';
import { useForm } from '@inertiajs/react';
import { CheckCircle2, Clock3, Info, RefreshCw, RotateCw, ScanFace, ShieldCheck, Smartphone, X } from 'lucide-react';
import { dateTime } from './components';

type FaceData = {
    enrolled: boolean; provider_available: boolean; photo_matching_available?: boolean; registration_complete?: boolean; status?: string;
    photo_url: string | null;
    registration: null | { source: string; registered_at: string | null; updated_at: string | null; registered_by: string; platform: string | null; liveness_verified_at: string | null };
    verification: { passed: number; failed: number };
    history: {id: number | string; outcome: string; created_at: string; kind: string}[];
};
const outcomes: Record<string,string> = {passed:'Berhasil',FACE_MISMATCH:'Wajah tidak cocok',LIVENESS_FAILED:'Pemeriksaan wajah perlu diulang',FACE_QUALITY_FAILED:'Kualitas wajah belum cukup',FACE_PROVIDER_UNAVAILABLE:'Layanan belum tersedia',photo_registered:'Foto tersimpan dari aplikasi',FACE_RESET:'Dibatalkan karena reset wajah',PASSWORD_RESET:'Dibatalkan karena reset password'};

export default function FaceEnrollmentDialog({employee,onClose}:{employee:{id:number;name:string;nip:string};onClose:()=>void}) {
    const ref = useRef<HTMLElement>(null);
    const [data,setData]=useState<FaceData|null>(null);
    const [loading,setLoading]=useState(true);
    const [error,setError]=useState('');
    const [photoFailed,setPhotoFailed]=useState(false);
    const [reload,setReload]=useState(0);
    const [confirmReset,setConfirmReset]=useState(false);
    const resetForm=useForm({confirmed:true});
    const rotateForm=useForm({degrees:90});
    useEffect(()=>{const previous=document.activeElement as HTMLElement;ref.current?.querySelector<HTMLButtonElement>('[data-close-face]')?.focus();return()=>previous?.focus();},[]);
    useEffect(()=>{const handler=(event:KeyboardEvent)=>{if(event.key==='Escape'&&!resetForm.processing&&!rotateForm.processing)onClose();};document.addEventListener('keydown',handler);return()=>document.removeEventListener('keydown',handler);},[onClose,resetForm.processing,rotateForm.processing]);
    useEffect(()=>{
        const abort=new AbortController();setLoading(true);setError('');setPhotoFailed(false);
        fetch(`/admin/employees/${employee.id}/face-enrollment`,{signal:abort.signal,credentials:'same-origin',headers:{Accept:'application/json'}})
            .then(async response=>{if(!response.ok)throw new Error('Data pengenalan wajah belum dapat dimuat. Silakan coba kembali.');return response.json();})
            .then(response=>{if(!abort.signal.aborted){setData(response.data);setLoading(false);}})
            .catch(cause=>{if(!abort.signal.aborted){setError(cause instanceof Error?cause.message:'Data belum dapat dimuat.');setLoading(false);}});
        return()=>abort.abort();
    },[employee.id,reload]);
    return <div className="modal-shade"><section ref={ref} className="modal modal-wide face-data-dialog" role="dialog" aria-modal="true" aria-labelledby="face-data-title" onKeyDown={event=>{
        if(event.key!=='Tab')return;
        const items=Array.from(ref.current?.querySelectorAll<HTMLButtonElement>('button:not([disabled])')??[]);const first=items[0],last=items.at(-1);
        if(event.shiftKey&&document.activeElement===first){event.preventDefault();last?.focus();}else if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first?.focus();}
    }}><header><div className="face-dialog-heading"><span><ScanFace size={24}/></span><div><h2 id="face-data-title">Data pengenalan wajah</h2><p>{employee.name}<span className="face-employee-id">ID {employee.nip}</span></p></div></div><button type="button" data-close-face className="icon-button" aria-label="Tutup data pengenalan wajah" disabled={resetForm.processing||rotateForm.processing} onClick={onClose}><X size={20}/></button></header>
        <div className="face-data-content" aria-busy={loading}>
            {loading&&<div className="face-data-loading" role="status"><ScanFace size={34}/><span>Memuat data pengenalan wajah...</span></div>}
            {error&&<div className="error" role="alert">{error}<button type="button" className="text-button" onClick={()=>setReload(value=>value+1)}><RefreshCw size={15}/>Coba lagi</button></div>}
            {!loading&&!error&&data&&<>
                <div className={`face-registration-summary ${data.enrolled?'is-enrolled':''}`}>
                    {data.photo_url&&!photoFailed
                        ? <img className="face-registration-preview" src={`${data.photo_url}?rotation=${reload}`} alt={`Foto pendaftaran wajah ${employee.name}`} onError={()=>setPhotoFailed(true)}/>
                        : <span className="face-status-visual" aria-hidden="true"><ScanFace size={42}/>{data.enrolled&&<CheckCircle2 size={18}/>}</span>}
                    <div>
                        <span className={`badge ${data.enrolled?'green':'neutral'}`}>{data.enrolled?'Terverifikasi':data.registration_complete?'Foto terdaftar':'Belum terdaftar'}</span>
                        <h3>{data.enrolled?'Wajah pegawai sudah terverifikasi':data.registration_complete?'Foto wajah didaftarkan dari aplikasi':'Belum ada data wajah'}</h3>
                        <p>{data.enrolled?'Data pengenalan wajah digunakan untuk verifikasi saat pegawai melakukan absensi.':data.registration_complete?(data.photo_matching_available?'Foto tersimpan secara privat dan dipakai sebagai referensi pencocokan saat absensi.':'Foto tersimpan secara privat. Layanan pencocokan wajah belum tersedia.'):'Pegawai akan diminta mendaftarkan wajah melalui kamera saat pertama masuk ke aplikasi Android atau iOS.'}</p>
                        {data.photo_url&&<button type="button" className="secondary" disabled={rotateForm.processing||resetForm.processing} onClick={()=>rotateForm.post(`/admin/employees/${employee.id}/face-enrollment/photo/rotate`,{preserveScroll:true,onSuccess:()=>setReload(value=>value+1)})}><RotateCw size={16}/>{rotateForm.processing?'Memutar...':'Putar foto 90°'}</button>}
                        {Object.entries(rotateForm.errors).map(([key,message])=><p className="field-error" role="alert" key={key}>{message}</p>)}
                        {photoFailed&&<p role="status">Pratinjau foto tidak dapat dimuat.</p>}
                    </div>
                </div>
                {data.registration?<dl className="face-registration-details"><div><dt><Smartphone size={15}/>Metode pendaftaran</dt><dd>{data.registration.source==='mobile'?`Aplikasi ${data.registration.platform==='ios'?'iOS':data.registration.platform==='android'?'Android':'mobile'}`:'Pendaftaran admin'}</dd></div><div><dt><Clock3 size={15}/>Tanggal pendaftaran</dt><dd>{data.registration.registered_at?dateTime(data.registration.registered_at)+' WIB':'Belum tercatat'}</dd></div><div><dt><ShieldCheck size={15}/>Pemeriksaan wajah hidup</dt><dd>{data.registration.liveness_verified_at?'Terverifikasi':'Belum tercatat'}</dd></div><div><dt>Didaftarkan oleh</dt><dd>{data.registration.registered_by}</dd></div></dl>:<div className="face-onboarding-steps"><strong>Alur pendaftaran di aplikasi</strong><ol><li><span>1</span>Masuk dengan akun pegawai</li><li><span>2</span>Daftarkan wajah melalui kamera</li><li><span>3</span>Verifikasi berhasil, lanjut ke absensi</li></ol></div>}
                {!data.provider_available&&<div className="info-line face-provider-note"><Info size={16}/><span>{data.photo_matching_available?'Pencocokan foto 1:1 aktif. Pemeriksaan wajah hidup belum diaktifkan.':'Pegawai dapat mendaftarkan foto melalui aplikasi Android/iOS. Layanan pencocokan dan pemeriksaan wajah hidup belum tersedia.'}</span></div>}
                <div className="face-verification-stats"><div><span>Verifikasi absensi berhasil</span><strong>{data.verification.passed}</strong></div><div><span>Pemeriksaan perlu diulang</span><strong>{data.verification.failed}</strong></div></div>
                <div className="face-history"><h3>Riwayat pemeriksaan</h3>{data.history.length?<ul>{data.history.map(item=><li key={item.kind+item.id}><span className={`face-history-dot ${item.outcome==='passed'?'passed':''}`}/><div><strong>{item.kind==='enrollment'?'Pendaftaran wajah':'Verifikasi absensi'}</strong><small>{outcomes[item.outcome]??'Perlu pemeriksaan ulang'}</small></div><time>{dateTime(item.created_at)}</time></li>)}</ul>:<p>Belum ada aktivitas pendaftaran atau verifikasi wajah.</p>}</div>
            </>}
        </div><footer className="face-dialog-footer face-reset-footer">
            {Object.entries(resetForm.errors).map(([key,message])=><p className="field-error" role="alert" key={key}>{message}</p>)}
            {confirmReset?<div className="face-reset-confirmation" role="alert"><strong>Reset data wajah {employee.name}?</strong><p>Referensi wajah akan dihapus. Pegawai wajib mendaftar wajah kembali dari aplikasi Android/iOS. Riwayat absensi tetap tersimpan.</p><div><button type="button" className="secondary" disabled={resetForm.processing||rotateForm.processing} onClick={()=>setConfirmReset(false)}>Batal</button><button type="button" className="danger-button" disabled={resetForm.processing||rotateForm.processing} onClick={()=>resetForm.delete(`/admin/employees/${employee.id}/face-enrollment`,{preserveScroll:true,onSuccess:onClose})}>{resetForm.processing?'Mereset...':'Ya, reset wajah'}</button></div></div>:<>{data?.registration_complete&&!loading&&!error&&<button type="button" className="secondary danger" onClick={()=>setConfirmReset(true)}><RefreshCw size={16}/>Reset wajah</button>}<button type="button" className="secondary" onClick={onClose}>Tutup</button></>}
        </footer>
    </section></div>;
}
