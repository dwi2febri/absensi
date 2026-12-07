import React from 'react';
import { router, useForm } from '@inertiajs/react';
import { Search, RotateCcw } from 'lucide-react';
import { SelectControl } from './controls';

type Option = { value: string | number; label: string };
type FilterValues = {
    q: string; branch_id: string; office_id: string; work_unit: string;
    position: string; job_level: string; job_group: string; employee_status: string; per_page: string; leave_year: string;
    location_status: string; face_status: string;
};

export default function EmployeeFilters({ filters, offices, branches, options, leaveYear, leaveYears, canViewFace }: {
    filters: Partial<FilterValues>;
    offices: {id: number; code: string; name: string; type: string; branch_id: number | null; active: boolean}[];
    branches: {id: number; code: string; name: string}[];
    options: Record<string, Option[]>; leaveYear: number; leaveYears: number[];
    canViewFace: boolean;
}) {
    const cashOfficesForBranch = (branchId: string) => offices.filter(office => office.type === 'KK' && office.active && !/\(\s*(off|nonaktif)\s*\)/i.test(office.name)
        && (!branchId || (Number(branchId) > 0 && String(office.branch_id) === branchId)));
    const initialBranch = String(filters.branch_id || '');
    const initialOffice = cashOfficesForBranch(initialBranch).some(office => String(office.id) === String(filters.office_id))
        ? String(filters.office_id) : '';
    const form = useForm<FilterValues>({
        q: filters.q || '', branch_id: initialBranch, office_id: initialOffice,
        work_unit: filters.work_unit || '', position: filters.position || '', job_level: filters.job_level || '',
        job_group: filters.job_group || '', employee_status: filters.employee_status || 'active', per_page: String(filters.per_page || 50), leave_year: String(filters.leave_year || leaveYear),
        location_status: filters.location_status || '', face_status: canViewFace ? filters.face_status || '' : '',
    });
    const cashOffices = cashOfficesForBranch(form.data.branch_id);
    const choices = (column: string, all: string) => [{value: '', label: all}, ...(options[column] || [])];
    return <form className="panel employee-filter-panel" onSubmit={event => {
        event.preventDefault();
        form.get('/admin/employees', { preserveState: true, preserveScroll: true });
    }}>
        <div className="employee-filter-grid">
            <label className="employee-search-field">Pencarian SIMPEG
                <span className="employee-search-input"><Search size={17}/><input className="search-input" type="search" value={form.data.q} onChange={event => form.setData('q', event.target.value)} placeholder="ID pegawai, nama, kantor, unit kerja, jabatan…" maxLength={100}/></span>
            </label>
            <label>Kode / cabang<SelectControl label="Kode atau cabang" value={form.data.branch_id} options={[{value:'',label:'Semua cabang'},...branches.map(branch=>({value:branch.id,label:`${branch.code} · ${branch.name}`}))]}
                onChange={value=>form.setData({...form.data,branch_id:value,office_id:''})}/></label>
            {cashOffices.length > 0 && <label>Kantor kas<SelectControl label="Kantor kas" value={form.data.office_id} options={[{value:'',label:'Semua kantor kas'},...cashOffices.map(office=>({value:office.id,label:`${office.code} · ${office.name}`}))]} onChange={value=>form.setData('office_id',value)}/></label>}
            <label>Unit kerja<SelectControl label="Unit kerja" value={form.data.work_unit} options={choices('work_unit','Semua unit kerja')} onChange={value=>form.setData('work_unit',value)}/></label>
            <label>Jabatan<SelectControl label="Jabatan" value={form.data.position} options={choices('position','Semua jabatan')} onChange={value=>form.setData('position',value)}/></label>
            <label>Level<SelectControl label="Level jabatan" value={form.data.job_level} options={choices('job_level','Semua level')} onChange={value=>form.setData('job_level',value)}/></label>
            <label>Grup jabatan<SelectControl label="Grup jabatan" value={form.data.job_group} options={choices('job_group','Semua grup')} onChange={value=>form.setData('job_group',value)}/></label>
        </div>
        <div className="employee-filter-footer">
            <label>Tampilkan<SelectControl label="Jumlah baris" value={form.data.per_page} options={[15,25,50,100].map(value=>({value,label:`${value} baris`}))} onChange={value=>form.setData('per_page',value)}/></label>
            <label>Status pegawai<SelectControl label="Status pegawai" value={form.data.employee_status} options={[{value:'active',label:'Aktif'},{value:'inactive',label:'Nonaktif'},{value:'all',label:'Semua status'}]} onChange={value=>form.setData('employee_status',value)}/></label>
            <label>Saldo cuti<SelectControl label="Saldo cuti" value={form.data.leave_year} options={leaveYears.map(year=>({value:year,label:String(year)}))} onChange={value=>form.setData('leave_year',value)}/></label>
            <label>Titik absensi<SelectControl label="Titik absensi" value={form.data.location_status} options={[{value:'',label:'Semua titik'},{value:'missing',label:'Belum punya titik'},{value:'available',label:'Punya titik'}]} onChange={value=>form.setData('location_status',value)}/></label>
            {canViewFace&&<label>Pendaftaran wajah<SelectControl label="Pendaftaran wajah" value={form.data.face_status} options={[{value:'',label:'Semua pendaftaran'},{value:'missing',label:'Belum terdaftar'},{value:'registered',label:'Sudah terdaftar'}]} onChange={value=>form.setData('face_status',value)}/></label>}
            <div className="employee-filter-actions"><button className="primary" disabled={form.processing}><Search size={16}/>{form.processing?'Memuat…':'Terapkan'}</button>
                <button type="button" className="secondary" disabled={form.processing} onClick={()=>router.get('/admin/employees',{}, {preserveScroll:true})}><RotateCcw size={15}/>Reset filter</button></div>
        </div>
    </form>;
}
