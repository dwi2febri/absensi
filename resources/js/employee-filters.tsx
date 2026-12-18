import { useEffect, useId, useRef, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { Search, RotateCcw, SlidersHorizontal, X } from 'lucide-react';
import { SelectControl } from './controls';

type Option = { value: string | number; label: string };
type FilterValues = {
    q: string; branch_id: string; office_id: string; work_unit: string;
    position: string; job_level: string; job_group: string; employee_status: string; per_page: string; leave_year: string;
    location_status: string; face_status: string;
};

const filterLabels = {
    q: 'Pencarian SIMPEG', branch_id: 'Kode / cabang', office_id: 'Kantor kas', work_unit: 'Unit kerja',
    position: 'Jabatan', job_level: 'Level', job_group: 'Grup jabatan', per_page: 'Tampilkan',
    employee_status: 'Status pegawai', leave_year: 'Saldo cuti', location_status: 'Titik absensi', face_status: 'Pendaftaran wajah',
} satisfies Record<keyof FilterValues, string>;
type FilterKey = keyof FilterValues;
const filterKeys = Object.keys(filterLabels) as FilterKey[];
const visibilityKey = 'siabsen.employees.hidden-filters';

function FilterSettingsDialog({ available, hidden, onClose, onSave }: {
    available: FilterKey[]; hidden: FilterKey[]; onClose: () => void; onSave: (hidden: FilterKey[]) => void;
}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    const [draft, setDraft] = useState(hidden);

    useEffect(() => {
        const previousFocus = document.activeElement as HTMLElement | null;
        dialog.current?.showModal();
        return () => previousFocus?.focus();
    }, []);

    return <dialog ref={dialog} className="modal" aria-labelledby={titleId} onCancel={event => {
        event.preventDefault();
        onClose();
    }}>
        <header>
            <div><h2 id={titleId}>Pengaturan filter</h2><p className="muted">Centang filter yang ingin ditampilkan. Filter yang disembunyikan kembali ke nilai awal.</p></div>
            <button type="button" className="icon-button" aria-label="Tutup" onClick={onClose}><X size={20}/></button>
        </header>
        <form onSubmit={event => { event.preventDefault(); onSave(draft); }}>
            <div className="grid gap-2 sm:grid-cols-2">
                {available.map(key => <label key={key} className="flex! min-h-10 cursor-pointer items-center gap-2">
                    <input type="checkbox" className="mt-0! shrink-0" checked={!draft.includes(key)} onChange={event => {
                        const checked = event.target.checked;
                        setDraft(current => checked ? current.filter(item => item !== key) : [...current, key]);
                    }}/>
                    {filterLabels[key]}
                </label>)}
            </div>
            <footer className="flex-wrap">
                <button type="button" className="secondary" onClick={() => setDraft([])}>Tampilkan semua</button>
                <button type="button" className="secondary" onClick={onClose}>Batal</button>
                <button type="submit" className="primary">Simpan</button>
            </footer>
        </form>
    </dialog>;
}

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
    const defaults: FilterValues = {
        q: '', branch_id: '', office_id: '', work_unit: '', position: '', job_level: '', job_group: '',
        employee_status: 'active', per_page: '50', location_status: '', face_status: '',
        leave_year: new Intl.DateTimeFormat('en', { year: 'numeric', timeZone: 'Asia/Jakarta' }).format(),
    };
    const applied: FilterValues = {
        q: filters.q || '', branch_id: initialBranch, office_id: initialOffice,
        work_unit: filters.work_unit || '', position: filters.position || '', job_level: filters.job_level || '',
        job_group: filters.job_group || '', employee_status: filters.employee_status || 'active', per_page: String(filters.per_page || 50), leave_year: String(filters.leave_year || leaveYear),
        location_status: filters.location_status || '', face_status: canViewFace ? filters.face_status || '' : '',
    };
    const form = useForm<FilterValues>(applied);
    const [settingsOpen, setSettingsOpen] = useState(false);
    const [hidden, setHidden] = useState<FilterKey[]>(() => {
        try {
            const stored: unknown = JSON.parse(window.localStorage.getItem(visibilityKey) ?? '[]');
            return Array.isArray(stored) ? filterKeys.filter(key => stored.includes(key)) : [];
        } catch {
            return [];
        }
    });
    const available = filterKeys.filter(key => key !== 'face_status' || canViewFace);
    const visible = (key: FilterKey) => !hidden.includes(key) || applied[key] !== defaults[key];

    function saveVisibility(nextHidden: FilterKey[]) {
        const nextApplied = { ...applied };
        const nextDraft = { ...form.data };
        for (const key of nextHidden) {
            nextApplied[key] = defaults[key];
            nextDraft[key] = defaults[key];
        }
        setHidden(nextHidden);
        setSettingsOpen(false);
        form.setData(nextDraft);
        try {
            window.localStorage.setItem(visibilityKey, JSON.stringify(nextHidden));
        } catch {
            // Browser storage can be unavailable.
        }
        if (filterKeys.some(key => nextApplied[key] !== applied[key])) {
            router.get('/admin/employees', nextApplied, { preserveState: true, preserveScroll: true });
        }
    }
    const cashOffices = cashOfficesForBranch(form.data.branch_id);
    const choices = (column: string, all: string) => [{value: '', label: all}, ...(options[column] || [])];
    const showGrid = visible('q') || visible('branch_id') || (visible('office_id') && cashOffices.length > 0)
        || visible('work_unit') || visible('position') || visible('job_level') || visible('job_group');
    return <><form className="panel employee-filter-panel" onSubmit={event => {
        event.preventDefault();
        form.get('/admin/employees', { preserveState: true, preserveScroll: true });
    }}>
        {showGrid && <div className="employee-filter-grid">
            {visible('q') && <label className="employee-search-field">Pencarian SIMPEG
                <span className="employee-search-input"><Search size={17}/><input className="search-input" type="search" value={form.data.q} onChange={event => form.setData('q', event.target.value)} placeholder="ID pegawai, nama, kantor, unit kerja, jabatan…" maxLength={100}/></span>
            </label>}
            {visible('branch_id') && <label>Kode / cabang<SelectControl label="Kode atau cabang" value={form.data.branch_id} options={[{value:'',label:'Semua cabang'},...branches.map(branch=>({value:branch.id,label:`${branch.code} · ${branch.name}`}))]}
                onChange={value=>form.setData({...form.data,branch_id:value,office_id:''})}/></label>}
            {visible('office_id') && cashOffices.length > 0 && <label>Kantor kas<SelectControl label="Kantor kas" value={form.data.office_id} options={[{value:'',label:'Semua kantor kas'},...cashOffices.map(office=>({value:office.id,label:`${office.code} · ${office.name}`}))]} onChange={value=>form.setData('office_id',value)}/></label>}
            {visible('work_unit') && <label>Unit kerja<SelectControl label="Unit kerja" value={form.data.work_unit} options={choices('work_unit','Semua unit kerja')} onChange={value=>form.setData('work_unit',value)}/></label>}
            {visible('position') && <label>Jabatan<SelectControl label="Jabatan" value={form.data.position} options={choices('position','Semua jabatan')} onChange={value=>form.setData('position',value)}/></label>}
            {visible('job_level') && <label>Level<SelectControl label="Level jabatan" value={form.data.job_level} options={choices('job_level','Semua level')} onChange={value=>form.setData('job_level',value)}/></label>}
            {visible('job_group') && <label>Grup jabatan<SelectControl label="Grup jabatan" value={form.data.job_group} options={choices('job_group','Semua grup')} onChange={value=>form.setData('job_group',value)}/></label>}
        </div>}
        <div className={`employee-filter-footer${showGrid ? '' : ' mt-0! border-0! pt-0!'}`}>
            {visible('per_page') && <label>Tampilkan<SelectControl label="Jumlah baris" value={form.data.per_page} options={[15,25,50,100].map(value=>({value,label:`${value} baris`}))} onChange={value=>form.setData('per_page',value)}/></label>}
            {visible('employee_status') && <label>Status pegawai<SelectControl label="Status pegawai" value={form.data.employee_status} options={[{value:'active',label:'Aktif'},{value:'inactive',label:'Nonaktif'},{value:'all',label:'Semua status'}]} onChange={value=>form.setData('employee_status',value)}/></label>}
            {visible('leave_year') && <label>Saldo cuti<SelectControl label="Saldo cuti" value={form.data.leave_year} options={leaveYears.map(year=>({value:year,label:String(year)}))} onChange={value=>form.setData('leave_year',value)}/></label>}
            {visible('location_status') && <label>Titik absensi<SelectControl label="Titik absensi" value={form.data.location_status} options={[{value:'',label:'Semua titik'},{value:'missing',label:'Belum punya titik'},{value:'available',label:'Punya titik'}]} onChange={value=>form.setData('location_status',value)}/></label>}
            {canViewFace && visible('face_status') && <label>Pendaftaran wajah<SelectControl label="Pendaftaran wajah" value={form.data.face_status} options={[{value:'',label:'Semua pendaftaran'},{value:'missing',label:'Belum terdaftar'},{value:'registered',label:'Sudah terdaftar'}]} onChange={value=>form.setData('face_status',value)}/></label>}
            <div className="employee-filter-actions"><button className="primary" disabled={form.processing}><Search size={16}/>{form.processing?'Memuat…':'Terapkan'}</button>
                <button type="button" className="secondary" disabled={form.processing} onClick={()=>router.get('/admin/employees',{}, {preserveScroll:true})}><RotateCcw size={15}/>Reset filter</button>
                <button type="button" className="secondary" disabled={form.processing} onClick={() => setSettingsOpen(true)}><SlidersHorizontal size={15}/>Pengaturan filter</button>
            </div>
        </div>
    </form>
        {settingsOpen && <FilterSettingsDialog available={available} hidden={hidden.filter(key => !visible(key))} onClose={() => setSettingsOpen(false)} onSave={saveVisibility}/>}
    </>;
}
