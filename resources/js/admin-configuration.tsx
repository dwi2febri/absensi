import React, {useState, useEffect, useRef} from 'react';
import {createPortal} from 'react-dom';
import { useForm } from '@inertiajs/react';
import { Badge, DataTable } from './components';
import { SelectControl } from './controls';
import { ChevronsRight, Plus, Pencil, X, ArrowUp, ArrowDown, Trash2 } from 'lucide-react';

type ApprovalFlow = {id: string; name: string; applicant: string; position: string | null; steps: string[]; active: boolean};

export type AdminConfigurationData = {
    roles?: {id: number; name: string; base_role: string}[];
    adminSettings?: {menus: Record<string, string[]>; approvals: Record<string, string>; approval_flows?: Record<string, ApprovalFlow>} | null;
    menuOptions?: Record<string, string>;
    positionOptions?: string[];
    requestTypes?: Record<string, string>;
};

export default function AdminConfiguration({data, tab, canEdit}: {data: AdminConfigurationData; tab: 'menus' | 'approvals'; canEdit: boolean}) {
    const [editing, setEditing] = useState<ApprovalFlow | null | undefined>(undefined);
    const menuOptions = data.menuOptions ?? {};
    const roles = [{value: 'super_admin', label: 'Super Admin'}, {value: 'admin_sdm', label: 'Admin SDM'}, {value: 'admin', label: 'Admin pemantau'}, ...(data.roles ?? []).map(role => ({value: `custom:${role.id}`, label: role.name}))];
    const form = useForm({section: 'menus', menu_matrix: Object.fromEntries(roles.filter(role => role.value !== 'super_admin').map(role => [role.value, data.adminSettings?.menus[role.value] ?? Object.keys(menuOptions)])) as Record<string, string[]>});
    if (!canEdit) return <div className="info-line">Pengaturan ini hanya dapat diubah oleh Super Admin.</div>;
    if (tab === 'approvals') {
        const flows: ApprovalFlow[] = [{id: 'default', name: 'Semua pegawai (default)', applicant: 'all', position: null, steps: ['Admin SDM'], active: true}, ...Object.values(data.adminSettings?.approval_flows ?? {})];
        const stepRoles = [...new Set(['Kantor Cabang', 'Kantor Wilayah', 'Admin pemantau', ...(data.roles ?? []).map(role => role.name)])].filter(name => name !== 'Admin SDM');
        return <section className="panel">
            <div className="panel-heading"><div><h2>Alur Approval</h2><p className="muted">Alur aktif berlaku untuk pengajuan baru sesuai kriteria. Jika tidak ada alur yang cocok, pengajuan langsung ke Admin SDM.</p></div><button className="primary" type="button" onClick={()=>setEditing(null)}><Plus size={16}/>Tambah alur</button></div>
            <DataTable headers={['No', 'Pengaju', 'Flow Approval', 'Status', 'Tindakan']}>
                {flows.map((flow, index) => <tr key={flow.id}>
                    <td>{index + 1}</td><td><strong>{flow.name}</strong>{flow.position && <small className="cell-sub">Jabatan: {flow.position}</small>}</td>
                    <td><ol className="flex min-w-max items-center justify-center gap-2" aria-label={`Alur persetujuan ${flow.name}`}>
                        {flow.steps.map((step, stepIndex) => <li key={`${stepIndex}-${step}`} className="flex items-center gap-2">
                            {stepIndex > 0 && <ChevronsRight size={20} className="shrink-0 text-slate-400" aria-hidden="true"/>}
                            <span className="rounded-md bg-blue-50 px-3 py-1 text-xs font-medium text-blue-600">{step}</span>
                        </li>)}
                    </ol></td>
                    <td>{flow.id === 'default' ? <Badge value={flow.active}/> : <ApprovalFlowToggle flow={flow}/>}</td><td>{flow.id === 'default' ? <span className="muted">Default</span> : <button type="button" className="secondary" onClick={()=>setEditing(flow)}><Pencil size={15}/>Ubah</button>}</td>
                </tr>)}
            </DataTable>
            {editing !== undefined && <ApprovalFlowEditor key={editing?.id ?? 'new'} flow={editing} roles={stepRoles} positions={data.positionOptions ?? []} onClose={()=>setEditing(undefined)}/>}
        </section>;
    }
    return <section className="panel"><form onSubmit={event => {event.preventDefault(); form.put('/admin/user-settings', {preserveScroll: true});}}>
        <div className="panel-heading"><div><h2>Settingan Menu</h2><p className="muted">Centang menu yang ditampilkan untuk setiap role. Hak akses mengikuti profil role dan cakupan kantor.</p></div></div>
        <DataTable headers={['Menu', ...roles.map(role => role.label)]}>
            {Object.entries(menuOptions).map(([key, label]) => <tr key={key}><td>{label}</td>{roles.map(role => {
                const fixed = role.value === 'super_admin' || key === 'dashboard';
                const selected = form.data.menu_matrix[role.value] ?? [];
                return <td key={role.value} style={{textAlign: 'center'}}><input aria-label={`${role.label}: ${label}`} type="checkbox" disabled={fixed} checked={fixed || selected.includes(key)} onChange={event => form.setData('menu_matrix', {...form.data.menu_matrix, [role.value]: event.target.checked ? [...selected, key] : selected.filter(menu => menu !== key)})}/></td>;
            })}</tr>)}
        </DataTable>
        <div className="p-5"><p className="muted mb-4">Dashboard selalu tampil. Menu Super Admin selalu tersedia.</p>
            {Object.entries(form.errors).map(([key, error]) => <p key={key} className="text-red-600" role="alert">{error}</p>)}
            <button type="submit" className="primary" disabled={form.processing}>{form.processing ? 'Menyimpan...' : 'Simpan pengaturan'}</button>
        </div>
    </form></section>;
}

function ApprovalFlowEditor({flow, roles, positions, onClose}: {flow: ApprovalFlow | null; roles: string[]; positions: string[]; onClose: ()=>void}) {
    const ref = useRef<HTMLDialogElement>(null);
    const form = useForm({section: 'approval_flows', id: flow?.id ?? null, name: flow?.name ?? '', applicant: flow?.applicant ?? 'branch_staff', position: flow?.position ?? '', steps: flow?.steps ?? ['Kantor Cabang', 'Admin SDM'], active: flow?.active ?? false});
    useEffect(()=>{ref.current?.showModal();},[]);
    const move = (index: number, offset: number) => {const steps = [...form.data.steps]; [steps[index],steps[index+offset]] = [steps[index+offset],steps[index]]; form.setData('steps', steps);};
    return createPortal(<dialog ref={ref} className="m-auto w-[min(600px,calc(100%-32px))] max-h-[90vh] overflow-y-auto rounded-xl border border-slate-200 p-6 shadow-xl backdrop:bg-slate-900/40" onCancel={event=>{event.preventDefault(); if(!form.processing) onClose();}}>
        <form onSubmit={event=>{event.preventDefault(); form.put('/admin/user-settings',{preserveScroll:true,onSuccess:onClose});}}>
            <div className="mb-5 flex items-center justify-between"><h2>{flow ? 'Ubah alur approval' : 'Tambah alur approval'}</h2><button aria-label="Tutup" type="button" className="icon-button" onClick={onClose} disabled={form.processing}><X size={20}/></button></div>
            <label className="mb-4 block">Nama alur<input required maxLength={100} className="mt-1 w-full" value={form.data.name} onChange={event=>form.setData('name',event.target.value)}/></label>
            <label className="mb-4 block">Kriteria pengaju<select className="mt-1 w-full" value={form.data.applicant} onChange={event=>form.setData({...form.data, applicant: event.target.value, ...(event.target.value==='head_office' ? {steps: ['Admin SDM']} : {})})}><option value="branch_head">Kepala Cabang</option><option value="branch_staff">Staf KC / kantor kas</option><option value="head_office">Pegawai Kantor Pusat</option><option value="position">Jabatan tertentu</option></select></label>
            {form.data.applicant==='position' && <label className="mb-4 block">Nama jabatan<SelectControl label="Nama jabatan" required placeholder="Pilih jabatan" value={form.data.position} onChange={value=>form.setData('position',String(value))} options={[...new Set([...positions, ...(flow?.position ? [flow.position] : [])])].map(position=>({value:position,label:position}))}/></label>}
            <p className="mb-2 font-medium">Urutan persetujuan</p>
            <ol className="grid gap-3">{form.data.steps.map((step,index)=><li key={index} className="flex items-center gap-2"><span>{index+1}.</span><select aria-label={`Role tahap ${index+1}`} disabled={index===form.data.steps.length-1} className="min-w-0 flex-1" value={step} onChange={event=>form.setData('steps',form.data.steps.map((value,i)=>i===index?event.target.value:value))}>{[...new Set([...roles,'Admin SDM',step])].map(role=><option key={role}>{role}</option>)}</select>{index<form.data.steps.length-1 && <><button type="button" className="icon-button" aria-label="Naikkan tahap" disabled={index===0} onClick={()=>move(index,-1)}><ArrowUp size={16}/></button><button type="button" className="icon-button" aria-label="Turunkan tahap" disabled={index>=form.data.steps.length-2} onClick={()=>move(index,1)}><ArrowDown size={16}/></button><button type="button" className="icon-button" aria-label="Hapus tahap" onClick={()=>form.setData('steps',form.data.steps.filter((_,i)=>i!==index))}><Trash2 size={16}/></button></>}</li>)}</ol>
            <button type="button" className="secondary mt-3" disabled={form.data.steps.length>=8 || !roles.length} onClick={()=>form.setData('steps',[...form.data.steps.slice(0,-1),roles[0],'Admin SDM'])}><Plus size={16}/>Tambah tahap</button>
            <div className="my-4 flex items-center gap-3"><FlowSwitch active={form.data.active} disabled={form.processing} label="Aktifkan alur approval" onChange={()=>form.setData('active',!form.data.active)}/><span>{form.data.active?'Aktif':'Nonaktif'}</span></div><p className="muted mb-4">Berlaku untuk pengajuan baru. Pengajuan yang sudah masuk tetap mengikuti alur sebelumnya. Persetujuan akhir tetap Admin SDM.</p>
            {Object.entries(form.errors).map(([key,error])=><p className="mb-2 text-red-600" role="alert" key={key}>{error}</p>)}
            <div className="flex justify-end gap-3"><button type="button" className="secondary" onClick={onClose} disabled={form.processing}>Batal</button><button type="submit" className="primary" disabled={form.processing}>{form.processing?'Menyimpan...':'Simpan alur'}</button></div>
        </form>
    </dialog>,document.body);
}

function FlowSwitch({active, disabled, label, onChange}: {active: boolean; disabled: boolean; label: string; onChange: ()=>void}) {
    return <button type="button" role="switch" aria-checked={active} aria-label={label} disabled={disabled} onClick={onChange} className="inline-flex h-6 w-11 shrink-0 items-center rounded-full bg-slate-300 p-0.5 transition-colors aria-checked:bg-teal-700 disabled:cursor-wait disabled:opacity-50"><span aria-hidden="true" className={`h-5 w-5 rounded-full bg-white shadow transition-transform ${active?'translate-x-5':'translate-x-0'}`}/></button>;
}

function ApprovalFlowToggle({flow}: {flow: ApprovalFlow}) {
    const form = useForm({section: 'approval_flow_status', id: flow.id, active: flow.active});
    return <div><div className="flex items-center gap-2"><FlowSwitch active={flow.active} disabled={form.processing} label={`Aktifkan alur ${flow.name}`} onChange={()=>{form.transform(()=>({section: 'approval_flow_status', id: flow.id, active: !flow.active})); form.put('/admin/user-settings',{preserveScroll:true});}}/><span className="text-xs">{flow.active?'Aktif':'Nonaktif'}</span></div>{Object.entries(form.errors).map(([key,error])=><small className="block text-red-600" role="alert" key={key}>{error}</small>)}</div>;
}
