import InternalApiDocumentation from '../internal-api-documentation';
import ApiDocumentation from '../api-documentation';
import {branchFilterOptions, workplaceFilterOptions} from '../workplace-filter-options';
import AttendanceRecap from '../attendance-recap';
import AttendanceBreakdown from '../attendance-breakdown';
import AndroidReleasesPage from '../android-releases-page';
import StoragePage from '../storage-page';
import AdminErrorBoundary from '../admin-error-boundary';
import DashboardOverview from '../dashboard-overview';
import RequestAttachment from '../request-attachment';
import BulkLocationAssignmentDialog from '../bulk-location-assignment-dialog';
import EmployeeHistoryDialog from '../employee-history-dialog';
import ApplicationSettingsForm from '../application-settings-form';
import '../../css/application-theme.css';
import ApplicationTheme from '../application-theme';
import React, { useEffect, useState } from 'react';
import { Head, Link, router, useForm, usePage, usePoll } from '@inertiajs/react';
import { LayoutDashboard, Users, CalendarDays, ClipboardList, Building2, Clock3, Layers, Folder, ChartNoAxesCombined, Settings, Search, Bell, ChevronDown, Download, Plus, CheckCircle2, CircleHelp, LogOut, Menu, MapPin, Check, X, RefreshCw, Info, ShieldCheck, FileText, ChevronRight, SlidersHorizontal, ArrowUpRight, CircleDollarSign, ScanFace, PanelLeftClose, PanelLeftOpen, Camera, Trash2, KeyRound, Power, Smartphone, Pencil, BookOpen } from 'lucide-react';
import { AuditLogs, UserManagement } from '../admin-management';
import AttendanceDetailDialog from '../attendance-detail-dialog';
import AttendanceImportDialog from '../attendance-import-dialog';
import AttendanceRequestImportDialog from '../attendance-request-import-dialog';
import EmployeeLocationDialog from '../employee-location-dialog';
import SchedulePage from '../schedule-page';
import EmployeeLocationStatus, { locationMessages } from '../employee-location-status';
import EmployeeFilters from '../employee-filters';
import FaceEnrollmentDialog from '../face-enrollment-dialog';
import EmployeeDevicesDialog from '../employee-devices-dialog';
import EmployeePasswordResetDialog from '../employee-password-reset-dialog';
import LeaveBalanceDialog from '../leave-balance-dialog';
import GoogleLocationMap from '../google-location-map';
import { DateControl, NumberControl, SelectControl } from '../controls';
import { ActionForm, Badge, DataTable, Empty, Field, FormSpec, Pagination, dateTime, labels, money } from '../components';

const menu = [{key:'dashboard',name:'Dashboard',icon:LayoutDashboard},{key:'employees',name:'Pegawai',icon:Users},{key:'attendance',name:'Laporan kehadiran',icon:ChartNoAxesCombined},{key:'requests',name:'Pengajuan',icon:ClipboardList},{key:'offices',name:'Cabang & kantor',icon:Building2},{key:'schedules',name:'Jadwal kerja',icon:Clock3},{key:'claims',name:'Klaim',icon:Layers},{key:'overtime',name:'Lembur',icon:Clock3},{key:'documents',name:'Dokumen',icon:Folder},{key:'leave-types',name:'Master pengajuan cuti',icon:CalendarDays},{key:'audit-logs',name:'Audit Logs',icon:ShieldCheck},{key:'users',name:'Manajemen Pengguna',icon:Users},{key:'settings',name:'Pengaturan',icon:Settings},{key:'api-docs',name:'Dokumentasi API',icon:BookOpen},{key:'storage',name:'Penyimpanan',icon:Folder},{key:'apk-releases',name:'Rilis APK',icon:Smartphone}];
const headings: {[key:string]:[string,string]} = {dashboard:['Ringkasan kehadiran','Pantau kehadiran dan aktivitas pegawai di seluruh kantor.'],offices:['Cabang & kantor','Kelola struktur kantor dan titik lokasi absensi pegawai.'],employees:['Data pegawai','Data induk bersumber dari SIMPEG. Kelola akses dan penugasan lokasi absensi.'],attendance:['Laporan kehadiran','Pantau transaksi masuk, pulang, dan Absent berdasarkan waktu server.'],requests:['Persetujuan pengajuan','Tinjau pengajuan cuti dan koreksi jam Clock In atau Clock Out.'],claims:['Klaim & reimbursement','Tinjau penggantian biaya dan pantau status persetujuan.'],overtime:['Pengajuan lembur','Tinjau jam lembur pegawai dan berikan keputusan pengajuan.'],schedules:['Jadwal kerja','Atur hari kerja mingguan dan kalender libur pegawai.'],documents:['Dokumen & pengumuman','Bagikan dokumen internal dan informasi untuk pegawai.'],'leave-types':['Master pengajuan cuti','Kelola jenis cuti yang tersedia di aplikasi pegawai.'],'audit-logs':['Audit Logs','Telusuri aktivitas dan perubahan data oleh pengguna dashboard.'],users:['Manajemen Pengguna','Kelola akun admin yang bertugas memantau dashboard.'],storage:['Penyimpanan','Lihat foto absensi, lampiran pengajuan, foto registrasi wajah, dan data di recycle bin.'],'apk-releases':['Rilis APK','Kelola pembaruan wajib aplikasi Android SEMAR.'],settings:['Pengaturan','Kelola akun, cakupan akses, integrasi, dan jejak audit.'],'api-docs':['Dokumentasi API','Panduan integrasi dan akses data SEMAR melalui REST API.']};
const f=(name:string,label:string,type='text',extra:Partial<Field>={}):Field=>({name,label,type,required:true,...extra});

type LeaveType = { id: number; name: string; active: boolean | number; default_days: number; breakdown_code: string | null; unlimited: boolean | number };

function LeaveTypes({rows, open}: {rows: {data: LeaveType[]}; open: (spec: FormSpec) => void}) {
    const edit = (leaveType?: LeaveType) => open({
        title: leaveType ? 'Ubah jenis cuti' : 'Tambah jenis cuti',
        url: leaveType ? `/admin/leave-types/${leaveType.id}` : '/admin/leave-types',
        method: leaveType ? 'put' : 'post',
        initial: {name: leaveType?.name ?? '', breakdown_code: leaveType?.breakdown_code ?? '', default_days: leaveType?.default_days ?? 10, unlimited: Boolean(leaveType?.unlimited), active: leaveType ? Boolean(leaveType.active) : true},
        fields: [
            f('name', 'Nama jenis cuti'),
            f('breakdown_code', 'Kode breakdown', 'text', {required: false}),
            f('unlimited', 'Tanpa batas kuota', 'checkbox', {required: false}),
            f('default_days', 'Jatah default per pegawai per tahun (hari)', 'number', {min: 0, max: 366, visibleWhen: values => !values.unlimited}),
            f('active', 'Tampilkan di aplikasi pegawai', 'checkbox', {required: false}),
        ],
    });

    return <>
        <div className="section-toolbar">
            <span className="muted">Jatah default berlaku per pegawai untuk setiap jenis cuti dan tahun.</span>
            <button type="button" className="primary" onClick={()=>edit()}><Plus size={17}/>Tambah jenis cuti</button>
        </div>
        <section className="panel">
            <DataTable headers={['Jenis cuti', 'Kode breakdown', 'Jatah default', 'Status', 'Tindakan']} empty={!rows.data.length} emptyTitle="Belum ada jenis cuti" emptyDescription="Tambahkan jenis cuti yang dapat diajukan pegawai.">
                {rows.data.map(leaveType=><tr key={leaveType.id}>
                    <td><strong>{leaveType.name}</strong></td>
                    <td>{leaveType.breakdown_code || '—'}</td>
                    <td>{leaveType.unlimited ? 'Tanpa batas' : `${leaveType.default_days} hari`}</td>
                    <td><Badge value={Boolean(leaveType.active)}/></td>
                    <td><button type="button" className="text-button" aria-label={`Ubah ${leaveType.name}`} onClick={()=>edit(leaveType)}>Ubah</button></td>
                </tr>)}
            </DataTable>
            <Pagination rows={rows}/>
        </section>
    </>;
}

function attendanceClock(value: string | null, workDate: string) {
    if (!value) return {date: workDate, time: ''};
    const parts = new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Asia/Jakarta', year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    }).formatToParts(new Date(value));
    const part = (type: string) => parts.find(item => item.type === type)?.value ?? '';
    return {date: `${part('year')}-${part('month')}-${part('day')}`, time: `${part('hour')}:${part('minute')}`};
}

function attendanceEditSpec(row: any): FormSpec {
    const entry = attendanceClock(row.check_in_at, row.work_date);
    const exit = attendanceClock(row.check_out_at, row.work_date);
    return {
        title: 'Edit Clock In / Clock Out',
        description: `${row.employee_snapshot.name} ? ${row.work_date}. Semua waktu dalam WIB. Perubahan disimpan ke audit log.`,
        url: `/admin/attendance/${row.id}/times`, method: 'put', submitLabel: 'Simpan perubahan',
        initial: {check_in_date: entry.date, check_in_time: entry.time, check_out_date: exit.date, check_out_time: exit.time, reason: ''},
        fields: [
            f('check_in_date', 'Tanggal Clock In', 'date', {required: false}),
            f('check_in_time', 'Jam Clock In (WIB)', 'time', {required: false}),
            f('check_out_date', 'Tanggal Clock Out', 'date', {required: false}),
            f('check_out_time', 'Jam Clock Out (WIB)', 'time', {required: false}),
            f('reason', 'Alasan perubahan', 'textarea'),
        ],
    };
}

function attendanceDuration(value: number | null | undefined): string {
    if (value == null) {
        return '\u2014';
    }
    const minutes = Math.max(0, Math.floor(Number(value)));
    const hours = Math.floor(minutes / 60);
    const remainder = minutes % 60;
    return hours === 0 ? `${minutes} menit` : remainder === 0 ? `${hours} jam` : `${hours} jam ${remainder} menit`;
}

function EmployeeSearch({value, onSearch, includeNip = false}: {value: string; onSearch: (value: string)=>void; includeNip?: boolean}) {
    const [name, setName] = useState(value);
    const inputId = includeNip ? 'request-employee-search' : 'attendance-name-search';
    useEffect(()=>setName(value), [value]);
    return <form className="filter-field attendance-search" role="search" onSubmit={event=>{event.preventDefault();onSearch(name.trim());}}>
        <label htmlFor={inputId}>{includeNip ? 'Nama pegawai / NIP' : 'Nama pegawai'}</label>
        <div className="attendance-search-control">
            <Search size={17} aria-hidden="true"/>
            <input className="search-input" id={inputId} type="search" placeholder={includeNip ? 'Cari nama atau NIP...' : 'Cari nama...'} maxLength={100} value={name} onChange={event=>{const next=event.target.value;setName(next);if(!next&&value){onSearch('');}}}/>
            {value&&<button type="button" className="attendance-search-clear" aria-label="Hapus pencarian pegawai" onClick={()=>{setName('');onSearch('');}}><X size={15}/></button>}
            <button type="submit" className="attendance-search-submit">Cari</button>
        </div>
    </form>;

}

function SimpegSyncStatus({status, liveInterval}: {status: any; liveInterval?: number}) {
    const state = status?.state || 'waiting';
    const lastSuccess = status?.last_success_at ? Date.parse(status.last_success_at) : null;
    const overdue = !liveInterval && state === 'success' && lastSuccess !== null && Date.now() - lastSuccess > 3 * 60 * 1000;
    const text = state === 'running' ? 'Sedang menyinkronkan' : state === 'failed' ? (status?.failure ? 'Sinkronisasi gagal. ' + status.failure : 'Sinkronisasi gagal. Periksa koneksi SIMPEG.') : overdue ? 'Belum ada sinkronisasi berhasil dalam 3 menit terakhir. Periksa log Cron aaPanel.' : state === 'success' ? `${status.count.toLocaleString('id-ID')} pegawai berhasil disinkronkan` : liveInterval ? 'Menunggu halaman Pegawai dibuka' : 'Menunggu sinkronisasi pertama. Pastikan cron berjalan setiap menit.';
    return <small className="cell-sub" role="status" style={overdue || state === 'failed' ? {color: '#a65d16'} : undefined}>{liveInterval ? `Cek setiap ${liveInterval} detik saat halaman Pegawai aktif` : 'Jadwal setiap 1 menit'} / {text}{status?.last_success_at && ` / Berhasil terakhir ${dateTime(status.last_success_at)} WIB`}</small>;
}

export default function Admin() {
    const props=usePage<any>().props; const {page,data,offices,branches,isAdmin,canManageLeaveTypes,canManageUsers,canViewAudit,filters,auth,flash,errors,serverDate}=props;
    usePoll(5000, () => ({only: ['requests', 'claims', 'overtime'].includes(page) ? ['requestNotifications', 'data'] : ['requestNotifications']}), {background: 'pause', mode: 'rest'});
    const directoryInterval = data.simpegSource === 'api-live' ? data.simpegLiveInterval * 1000 : 30000;
    useEffect(() => {
        if (page !== 'employees' && page !== 'settings') return;

        const interval = page === 'employees' ? directoryInterval : 30000;
        const poll = router.poll(interval, {only: ['data']}, {background: 'pause', mode: 'rest'});
        return () => poll.destroy();
    }, [page, directoryInterval]);
    const notifications = props.requestNotifications || {total: 0, items: []};
    const [bulkLocationOpen,setBulkLocationOpen]=useState(false);
    const [employeeHistoryMode, setEmployeeHistoryMode] = useState<'locations' | 'placements' | null>(null);
    useEffect(() => { setEmployeeHistoryMode(null); }, [page]);
    const [locationEmployee,setLocationEmployee]=useState<any>(null);
    const [passwordEmployee,setPasswordEmployee]=useState<{id:number;name:string;nip:string}|null>(null);
    const [attendanceId,setAttendanceId]=useState<number|null>(null);
    const [attendanceImport, setAttendanceImport] = useState<'clocks' | 'requests' | null>(null);
    const [form,setForm]=useState<FormSpec|null>(null); const [mobile,setMobile]=useState(false); const [search,setSearch]=useState(filters.q||''); const [bell,setBell]=useState(false); const [leaveEmployee,setLeaveEmployee]=useState<any>(null); const [faceEmployee,setFaceEmployee]=useState<any>(null);
    const [sidebarCollapsed,setSidebarCollapsed]=useState(()=>{try{return typeof window!=='undefined'&&window.localStorage.getItem('siabsen.sidebar.collapsed')==='true';}catch{return false;}});
    useEffect(()=>{try{window.localStorage.setItem('siabsen.sidebar.collapsed',String(sidebarCollapsed));}catch{/* Storage can be unavailable in private browser contexts. */}},[sidebarCollapsed]);
    const [devicesEmployee, setDevicesEmployee] = useState<{id:number; name:string; nip:string} | null>(null);
    const [dialogFailed, setDialogFailed] = useState(false);
    const dismissFailedDialog = () => {
        setForm(null); setBulkLocationOpen(false); setLocationEmployee(null); setPasswordEmployee(null);
        setAttendanceId(null); setAttendanceImport(null); setDevicesEmployee(null); setFaceEmployee(null); setLeaveEmployee(null);
        setEmployeeHistoryMode(null);
        setDialogFailed(true);
    };
    const officeOptions=offices.filter((office:any)=>office.active).filter((office:any)=>!filters.branch_id||(Number(filters.branch_id)<0?office.id===-Number(filters.branch_id):String(office.branch_id)===String(filters.branch_id))).map((o:any)=>({value:o.id,label:`${o.code} · ${o.name}`}));
    const branchOptions=branches.map((o:any)=>({value:o.id,label:o.name}));
    const employeeOfficeNames = new Map<number, string>(offices.map((office:any) => [
        office.id,
        office.type === 'KK'
            ? (office.branch_id == null ? undefined : offices.find((parent:any) => parent.type === 'KC' && parent.branch_id === office.branch_id)?.name)
                || branches.find((branch:any) => branch.id === office.branch_id)?.name
                || 'Cabang induk belum ditentukan'
            : office.name,
    ]));
    const open=(spec:FormSpec)=>setForm(spec);
    const isBreakdown=page==='attendance'&&filters.view==='breakdown';
    const update=(name:string,value:string)=>router.get(page==='dashboard'?'/admin':`/admin/${page}`,{...filters,page:undefined,...(name==='branch_id'?{office_id:undefined,work_unit:undefined}:{}),...(page==='attendance'&&name==='status'?{view:undefined}:{}),...(page==='requests'&&name==='status'?{approval_blocked:undefined}:{}),...(name==='view'?{status:undefined,similarity_range:undefined,...(value==='breakdown'&&filters.period_mode!=='range'?{from:undefined,to:undefined}:{})}:{}),...(name==='period_mode'&&value==='range'?{from:filters.from,to:filters.to}:{}),...(name==='from'&& (page==='dashboard'||value>filters.to)?{to:value}:{}),[name]:value||undefined},{preserveState:true,preserveScroll:name!=='approval_blocked'});
    const [apiAudience, setApiAudience] = useState<'external' | 'internal'>('external');
    const title=props.editingOfficeId?'Pengaturan lokasi absensi':headings[page][0];
    const attendanceBranches = branchFilterOptions(branches);
    const attendanceWorkplaces = workplaceFilterOptions(String(filters.branch_id || ''), offices, data.workUnits ?? []);
    const selectedAttendanceWorkplace = filters.office_id ? `office:${filters.office_id}` : filters.work_unit ? `unit:${filters.work_unit}` : '';
    const updateAttendanceWorkplace = (value: string) => router.get('/admin/attendance', {...filters, page: undefined,
        office_id: value.startsWith('office:') ? value.slice(7) : undefined,
        work_unit: value.startsWith('unit:') ? value.slice(5) : undefined,
    }, {preserveState: true, preserveScroll: true});
    const exportUrl=(format:string)=>`/reports/export?${new URLSearchParams({...filters,format} as any)}`;
    
    return <div className={`app-shell ${sidebarCollapsed?'sidebar-collapsed':''}`}><ApplicationTheme/><Head title={title}/><aside id="admin-sidebar" className={`sidebar ${mobile?'open':''}`}><Link href="/admin" className="brand" aria-label="SEMAR BKK Jawa Tengah"><img className="brand-logo" src="/images/semar-logo.svg" alt="SEMAR BKK Jawa Tengah" width="353" height="96" decoding="async"/><img className="brand-emblem" src="/images/semar-emblem.svg" alt="" aria-hidden="true" width="192" height="192" decoding="async"/></Link><div className="sidebar-label">RUANG ADMINISTRASI</div><nav aria-label="Menu administrasi">{menu.filter(m=>(!props.visibleMenus || props.visibleMenus.includes(m.key))&&(!['settings','storage'].includes(m.key)||isAdmin)&&(m.key!=='apk-releases'||props.canManageAndroidReleases)&&(m.key!=='users'||canManageUsers)&&(m.key!=='audit-logs'||canViewAudit)&&(m.key!=='leave-types'||canManageLeaveTypes)).map(({key,name,icon:Icon})=><Link key={key} href={key==='dashboard'?'/admin':`/admin/${key}`} className={`nav-item ${page===key?'active':''}`} aria-label={name} title={sidebarCollapsed?name:undefined} aria-current={page===key?'page':undefined} onClick={()=>setMobile(false)}><Icon size={21}/><span>{name}</span>{(notifications.counts?.[key]??0)>0&&<span className="nav-count">{notifications.counts[key]}</span>}</Link>)}</nav><div className="sidebar-bottom" title="SEMAR BKK Jateng"><ShieldCheck size={19}/><div><strong>SEMAR BKK Jateng</strong><small>Sistem Kehadiran Pegawai</small></div></div></aside>{mobile&&<div className="sidebar-overlay" onClick={()=>setMobile(false)}/>}<div className="workspace"><header className="topbar"><button type="button" className="icon-button desktop-sidebar-toggle" aria-label={sidebarCollapsed?'Perluas menu sidebar':'Ringkas menu sidebar'} title={sidebarCollapsed?'Perluas menu':'Ringkas menu'} aria-expanded={!sidebarCollapsed} aria-controls="admin-sidebar" onClick={()=>setSidebarCollapsed(!sidebarCollapsed)}>{sidebarCollapsed?<PanelLeftOpen size={21}/>:<PanelLeftClose size={21}/>}</button><button className="icon-button mobile-menu" aria-label="Buka navigasi" onClick={()=>setMobile(!mobile)}><Menu/></button><form className="global-search" onSubmit={e=>{e.preventDefault();router.get('/admin/employees',{q:search});}}><Search size={19}/><input className="search-input" aria-label="Cari pegawai" placeholder="Cari pegawai, NIP, atau kantor…" value={search} onChange={e=>setSearch(e.target.value)}/><kbd>Enter</kbd></form><div className="topbar-actions"><div className="notification-wrap"><button type="button" className="icon-button relative" aria-label={`Notifikasi, ${notifications.total} pengajuan menunggu`} aria-expanded={bell} aria-controls="request-notifications" onClick={()=>setBell(!bell)}><Bell size={23}/>{notifications.total>0&&<span className="absolute -right-1 -top-1 flex min-h-4 min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-[10px] font-bold text-white">{notifications.total>99?'99+':notifications.total}</span>}</button>{bell&&<div id="request-notifications" className="notification-panel" style={{width:'min(390px, calc(100vw - 32px))'}}><div className="flex items-center justify-between gap-3"><strong>Pengajuan menunggu</strong><span className="badge amber">{notifications.total}</span><button type="button" className="icon-button" aria-label="Tutup notifikasi" onClick={()=>setBell(false)}><X size={16}/></button></div><div className="mt-3 max-h-96 overflow-y-auto">{notifications.items.length?notifications.items.map((item:any)=><Link key={item.id} href={`/admin/${item.type==='lembur'?'overtime':item.type==='klaim'?'claims':'requests'}?selected_request=${item.id}`} onClick={()=>setBell(false)} className="block border-b border-slate-100 px-1 py-3 hover:bg-slate-50"><strong className="block text-sm text-slate-900">{item.employee_name}</strong><span className="mt-1 block text-sm text-slate-600">{item.leave_type_name||labels[item.type]||item.type}</span><small className="block text-slate-500">{item.start_date}{item.end_date!==item.start_date?` s.d. ${item.end_date}`:''}</small><small className="block text-slate-500">Diajukan {dateTime(item.created_at)} WIB</small></Link>):<p className="muted">Tidak ada pengajuan yang menunggu.</p>}</div><Link className="mt-4 block" href="/admin/requests?status=submitted" onClick={()=>setBell(false)}>Lihat semua pengajuan</Link></div>}</div><span className="divider"/><div className="avatar">{auth.user.name.split(' ').map((s:string)=>s[0]).slice(0,2).join('')}</div><div className="user-info"><strong>{auth.user.name}</strong><small>{labels[auth.user.role]}</small></div><button className="icon-button" title="Keluar" aria-label="Keluar" onClick={()=>router.post('/logout')}><LogOut size={18}/></button></div></header><main className="main-content">{dialogFailed&&<div className="error notice" role="alert">Dialog ditutup karena gangguan tampilan. Silakan buka kembali.<button type="button" className="text-button" onClick={()=>setDialogFailed(false)}>Tutup</button></div>}<div className="breadcrumb">Administrasi <ChevronRight size={13}/><span>{page==='dashboard'?'Ringkasan':title}</span></div><div className="page-heading"><div><h1>{title}</h1><p>{page==='dashboard'?new Date(`${filters.from}T12:00:00+07:00`).toLocaleDateString('id-ID',{weekday:'long',day:'numeric',month:'long',year:'numeric'}):headings[page][1]}</p></div>{page==='api-docs'&&<div className="tabs api-audience-tabs" role="tablist" aria-label="Kategori dokumentasi API">{([{id:'external',label:'API eksternal'},{id:'internal',label:'API internal'}] as const).map((item,index)=><button type="button" key={item.id} id={`api-audience-${item.id}`} role="tab" aria-selected={apiAudience===item.id} aria-controls={`api-audience-panel-${item.id}`} tabIndex={apiAudience===item.id?0:-1} className={apiAudience===item.id?'active':''} onClick={()=>setApiAudience(item.id)} onKeyDown={event=>{if(['ArrowLeft','ArrowRight','Home','End'].includes(event.key)){event.preventDefault();const next=event.key==='Home'?'external':event.key==='End'?'internal':index===0?'internal':'external';setApiAudience(next);document.getElementById(`api-audience-${next}`)?.focus();}}}>{item.label}</button>)}</div>}{page==='dashboard'&&<div className="heading-note"><span className="live-dot"/> Data kehadiran aktual</div>}</div>{flash.warning&&<div className="info-line notice"><Info size={18}/>{flash.warning}</div>}{flash.success&&<div className="success notice"><CheckCircle2 size={18}/>{flash.success}</div>}{Object.keys(errors||{}).length>0&&!form&&<div className="error notice"><Info size={18}/><div>{Object.values(errors).map((e:any,i)=><div key={i}>{e}</div>)}</div></div>}
    {['dashboard','attendance','requests','claims','overtime'].includes(page)&&<div className={`filter-bar ${page==='attendance'?`attendance-filter-bar ${isBreakdown?'attendance-filter-breakdown':filters.view==='recap'?'attendance-filter-recap':''}`:''}`}><div className="filter-group">{page==='attendance'?<><label className="filter-field"><span>Kode / cabang</span><SelectControl label="Kode atau cabang" value={filters.branch_id||''} onChange={value=>update('branch_id',value)} options={[{value:'',label:'Semua cabang'},...attendanceBranches]}/></label><label className="filter-field"><span>Unit kerja / kantor kas</span><SelectControl key={String(filters.branch_id||'')} label="Unit kerja / kantor kas" value={selectedAttendanceWorkplace} options={attendanceWorkplaces.length?[{value:'',label:'Semua unit / kantor kas'},...attendanceWorkplaces]:[]} placeholder="Tidak ada pilihan" disabled={!attendanceWorkplaces.length} onChange={updateAttendanceWorkplace}/></label></>:<><label className="filter-field"><span>Cabang</span><SelectControl label="Cabang" value={filters.branch_id||''} onChange={value=>update('branch_id',value)} options={[{value:'',label:`Semua cabang (${branches.length})`},...branchOptions]}/></label><label className="filter-field"><span>Kantor</span><SelectControl label="Kantor" value={filters.office_id||''} onChange={value=>update('office_id',value)} options={[{value:'',label:'Semua kantor'},...officeOptions]}/></label></>}{page==='requests'&&<label className="filter-field"><span>Jenis pengajuan</span><SelectControl label="Jenis pengajuan" value={filters.request_type||''} onChange={value=>update('request_type',value)} options={[{value:'',label:'Semua jenis'},{value:'cuti',label:'Cuti'},{value:'koreksi',label:'Absensi'},{value:'sakit',label:'Sakit'},{value:'izin',label:'Izin'}]}/></label>}{isBreakdown&&<label className="filter-field"><span>Periode</span><SelectControl label="Jenis periode" value={filters.period_mode||'month'} options={[{value:'month',label:'Bulan rekap (cutoff)'},{value:'range',label:'Rentang tanggal'}]} onChange={value=>update('period_mode',value)}/></label>}{isBreakdown&&filters.period_mode!=='range'&&<label className="filter-field"><span>Bulan rekap</span><DateControl label="Bulan rekap" monthOnly required value={filters.period_month} onChange={value=>update('period_month',value)}/></label>}{isBreakdown&&<label className="filter-field"><span>Kode kehadiran</span><SelectControl label="Kode kehadiran" value={filters.breakdown_code||''} onChange={code=>update('breakdown_code',code)} options={[{value:'',label:'Semua kode kehadiran'},...Object.entries(data.breakdown.legend as Record<string,string>).map(([code,label])=>({value:code,label:code+' \u00b7 '+label}))]}/></label>}{(!isBreakdown||filters.period_mode==='range')&&!['requests','claims','overtime'].includes(page)&&<label className="filter-field date-filter"><span>{page==='dashboard'?'Tanggal':'Dari tanggal'}</span><DateControl label="Tanggal awal" required value={filters.from} onChange={value=>update('from',value)}/></label>}{page==='attendance'&&filters.view!=='recap'&&!isBreakdown&&<label className="filter-field"><span>Kemiripan wajah</span><SelectControl label="Rentang kemiripan wajah" value={filters.similarity_range == null ? '' : String(filters.similarity_range)} onChange={value=>update('similarity_range',value)} options={[{value:'',label:'Semua kemiripan'},...['0','25','50','75'].map(value=>({value,label:`${value}–${Number(value)+25}%`}))]}/></label>}{(!isBreakdown||filters.period_mode==='range')&&['reports','attendance'].includes(page)&&<label className="filter-field date-filter"><span>Sampai tanggal</span><DateControl label="Tanggal akhir" required value={filters.to} min={filters.from} onChange={value=>update('to',value)}/></label>}{['requests','claims','overtime'].includes(page)&&<><label className="filter-field date-filter"><span>Dari tanggal</span><DateControl label="Dari tanggal pengajuan" value={filters.from||''} onChange={value=>update('from',value)}/></label><label className="filter-field date-filter"><span>Sampai tanggal</span><DateControl label="Sampai tanggal pengajuan" value={filters.to||''} min={filters.from||undefined} onChange={value=>update('to',value)}/></label><button type="button" className="secondary" onClick={()=>router.get(`/admin/${page}`,{...filters,from:undefined,to:undefined,page:undefined},{preserveState:true,preserveScroll:true})}><X size={16}/>Semua tanggal</button></>}{['attendance','requests'].includes(page)&&<EmployeeSearch key={page} includeNip={page==='requests'} value={filters.q??''} onSearch={value=>update('q',value)}/>}</div>
        {page==='requests'&&<BulkRequestApproval ids={data.bulkApprovalIds} blocked={data.bulkApprovalBlockedCount}
            blockedOnly={Boolean(Number(filters.approval_blocked))} onToggleBlocked={()=>update('approval_blocked', Number(filters.approval_blocked) ? '' : '1')} open={open}/>}
        {!['requests','claims','overtime'].includes(page)&&<a className="primary" href={exportUrl('xlsx')}><Download size={18}/> Ekspor Excel</a>}</div>}
    {page==='dashboard'&&<><DashboardOverview data={data}/>{data.total===0&&<div className="integration-banner"><div className="square-icon"><RefreshCw size={22}/></div><div><strong>Siapkan data pegawai dari SIMPEG</strong><p>Struktur 139 kantor sudah tersedia. Hubungkan SIMPEG untuk mulai mengelola kehadiran pegawai.</p></div>{isAdmin&&<Link href="/admin/settings" className="text-button">Atur integrasi <ArrowUpRight size={16}/></Link>}</div>}<div className="dashboard-grid"><section className="panel"><div className="panel-heading"><div><h2>Kehadiran per cabang</h2><p>Ringkasan penempatan pegawai pada tanggal terpilih</p></div><Building2 size={21} className="muted"/></div><BranchTable rows={data.branches}/></section><section className="panel review-panel"><div className="panel-heading"><div><h2>Perlu ditinjau</h2><p>Pengajuan menunggu persetujuan</p></div></div><div className="review-list">{[['cuti',CalendarDays],['sakit',Plus],['izin',ClipboardList],['koreksi',CheckCircle2],['lembur',Clock3],['klaim',Layers]].map(([key,Icon]:any)=><Link href={`/admin/${key==='klaim'?'claims':'requests'}?status=submitted${key==='koreksi'?'&request_type=koreksi':''}`} className="review-item" key={key}><Icon size={21}/><span>{labels[key]}</span><span className="review-count">{data.pending[key]||0}</span></Link>)}</div><Link href="/admin/requests?status=submitted" className="secondary full">Lihat pengajuan <ChevronRight size={17}/></Link></section></div><section className="panel activity-panel"><div className="panel-heading"><div><h2>Aktivitas kehadiran terbaru</h2><p>Transaksi masuk sesuai periode dan cakupan terpilih</p></div><Link className="text-button" href="/admin/attendance">Lihat semua <ChevronRight size={16}/></Link></div><DataTable headers={['Nama pegawai','Kantor','Waktu absen (WIB)','Status','Verifikasi']} empty={!data.activity.length}>{data.activity.map((s:any)=><tr key={s.id}><td><div className="person-cell"><div className="mini-avatar">{s.employee_snapshot.name[0]}</div><strong>{s.employee_snapshot.name}</strong></div></td><td>{s.employee_snapshot.office_name}</td><td>{dateTime(s.check_in_at)}</td><td><Badge value={s.status}/></td><td><span className="valid"><CheckCircle2 size={17}/> Lokasi & wajah valid</span></td></tr>)}</DataTable></section></>}
    {page==='offices'&&<OfficePage key={props.editingOfficeId ?? 'directory'} editingOfficeId={props.editingOfficeId} {...{data,offices,branches,isAdmin,open,officeOptions,branchOptions}}/>}
    {page==='employees'&&<><div className="section-toolbar employee-source-toolbar flex-wrap gap-4"><div><strong>{data.rows.total.toLocaleString('id-ID')} pegawai</strong><small className="cell-sub">Sumber SIMPEG / {data.activeCount.toLocaleString('id-ID')} pegawai aktif dalam cakupan{data.lastSyncedAt&&` / Terakhir sinkron ${dateTime(data.lastSyncedAt)} WIB`}</small><SimpegSyncStatus status={data.simpegSync} liveInterval={data.simpegSource === 'api-live' ? data.simpegLiveInterval : undefined}/></div><div className="flex flex-wrap items-center gap-2">
        {data.faceRegistrationCounts&&<div className="muted flex flex-wrap items-center gap-x-3 gap-y-1 pr-2 text-xs" role="group" aria-label="Pendaftaran wajah sesuai filter">
            <span className="whitespace-nowrap"><strong className="tabular-nums">{data.faceRegistrationCounts.registered.toLocaleString('id-ID')}</strong> Wajah terdaftar</span>
            <span className="whitespace-nowrap"><strong className="tabular-nums">{data.faceRegistrationCounts.missing.toLocaleString('id-ID')}</strong> Belum terdaftar</span>
        </div>}
        {data.deviceCounts&&<div className="muted flex flex-wrap items-center gap-x-3 gap-y-1 pr-2 text-xs" role="group" aria-label="Perangkat aktif sesuai filter">
            <span className="whitespace-nowrap">APK <strong className="tabular-nums">{data.deviceCounts.apk.toLocaleString('id-ID')}</strong></span>
            <span className="whitespace-nowrap">PWA <strong className="tabular-nums">{data.deviceCounts.pwa.toLocaleString('id-ID')}</strong></span>
        </div>}
        <a href={data.exportUrl} className="primary"><Download size={17}/>Ekspor Excel</a>
        {isAdmin&&<button type="button" className="secondary" onClick={()=>setBulkLocationOpen(true)}><MapPin size={17}/>Penugasan massal</button>}<button type="button" className="secondary" onClick={()=>setEmployeeHistoryMode('locations')}><Layers size={17}/>Penugasan lokasi tambahan</button><button type="button" className="secondary" onClick={()=>setEmployeeHistoryMode('placements')}><Clock3 size={17}/>Riwayat penempatan</button></div></div><EmployeeFilters key={JSON.stringify(filters)} filters={filters} offices={offices} branches={branches} options={data.filterOptions} leaveYear={data.leaveYear} leaveYears={data.leaveYears} canViewFace={isAdmin}/><section className="panel"><DataTable headers={['Pegawai / ID SIMPEG','Kantor','Penempatan','Jabatan / unit kerja','Level / grup','Nomor telepon','Email','Lokasi diizinkan','Status','Tindakan']} empty={!data.rows.data.length} emptyTitle={filters.q||filters.location_status||(isAdmin&&filters.face_status)?'Pegawai tidak ditemukan':'Data pegawai belum tersedia'} emptyDescription={filters.q||filters.location_status||(isAdmin&&filters.face_status)?'Coba ID pegawai, nama, atau filter lain.':'Sinkronkan SIMPEG untuk menampilkan pegawai.'}>{data.rows.data.map((e:any)=><tr key={e.id} className={`employee-location-row-${data.locationAccess?.[e.id]?.status??'ready'}`}><td><div className="employee-identity"><span className="employee-avatar" aria-hidden="true">{String(e.name??'').trim().split(/\s+/).slice(0,2).map((part:string)=>part.charAt(0)).join('').toUpperCase()||'P'}{e.photo_url&&<img src={e.photo_url} alt="" loading="lazy" decoding="async" onError={event=>{event.currentTarget.hidden=true;}}/>}</span><div><strong>{e.name}</strong><small className="cell-sub">{e.nip}</small>{locationMessages[data.locationAccess?.[e.id]?.status]&&<small className="employee-location-warning"><MapPin size={12}/>{locationMessages[data.locationAccess[e.id].status]}</small>}</div></div></td><td>{employeeOfficeNames.get(e.office_id)||'Belum ditempatkan'}</td><td>{offices.find((o:any)=>o.id===e.office_id)?.name||'Belum ditempatkan'}</td><td>{e.position||'—'}<small className="cell-sub">{e.work_unit||'—'}</small></td><td>{e.job_level||'—'}<small className="cell-sub">{e.job_group||'—'}</small></td><td className="whitespace-nowrap">{e.phone || '—'}</td><td className="wrap-anywhere">{e.email || '—'}</td><td><EmployeeLocationStatus access={data.locationAccess?.[e.id]}/></td><td><Badge value={e.active}/></td><td>{isAdmin&&<div className="employee-actions"><button type="button" className="employee-action" title="Edit lokasi" aria-label={`Edit lokasi untuk ${e.name}`} onClick={()=>setLocationEmployee(e)}><MapPin size={18} aria-hidden="true"/></button><button type="button" className="employee-action" title="Saldo cuti" aria-label={`Saldo cuti ${e.name}`} disabled={!data.leaveBalances[e.id]} onClick={()=>setLeaveEmployee(e)}><CalendarDays size={18} aria-hidden="true"/></button><button type="button" className="employee-action" title="Data pengenalan wajah" aria-label={`Data pengenalan wajah ${e.name}`} onClick={()=>setFaceEmployee(e)}><ScanFace size={18} aria-hidden="true"/></button><button type="button" className="employee-action" title={data.ssoPasswordReset ? "Reset password SSO" : "Reset password"} aria-label={`Reset password ${e.name}`} onClick={()=>data.ssoPasswordReset ? setPasswordEmployee(e) : open({title:'Reset password pegawai',description:`Reset password ${e.name} menjadi ID pegawai (${e.nip})? Semua sesi login pegawai akan diakhiri.`,url:`/admin/employees/${e.id}/reset-password`,method:'post',submitLabel:'Ya, reset password',initial:{confirmed:true},fields:[]})}><KeyRound size={18} aria-hidden="true"/></button><button type="button" className="employee-action" title="Kelola perangkat" aria-label={`Kelola perangkat ${e.name}`} onClick={()=>setDevicesEmployee(e)}><Smartphone size={18} aria-hidden="true"/></button></div>}</td></tr>)}</DataTable><Pagination rows={data.rows}/></section></>}
    {page==='leave-types'&&<LeaveTypes rows={data.rows} open={open}/>}
    {page==='attendance'&&<><div className="section-toolbar"><div className="flex flex-wrap items-center gap-3"><div className="segmented"><button className={!filters.status&&!filters.view?'selected':''} onClick={()=>update('status','')}>Semua</button><button className={filters.status==='hadir'?'selected':''} onClick={()=>update('status','hadir')}>Hadir</button><button className={filters.status==='terlambat'?'selected':''} onClick={()=>update('status','terlambat')}>Terlambat</button><button className={filters.status==='alpha'?'selected':''} onClick={()=>update('status','alpha')}>Absent</button></div><button type="button" className={filters.view==='recap'?'primary':'secondary'} aria-pressed={filters.view==='recap'} onClick={()=>update('view','recap')}><ChartNoAxesCombined size={17}/>Rekap</button><button type="button" className={isBreakdown?'primary':'secondary'} aria-pressed={isBreakdown} onClick={()=>update('view','breakdown')}><CalendarDays size={17}/>Rekap breakdown</button></div><div className="flex flex-wrap gap-3">{isAdmin&&<button type="button" className="secondary" onClick={()=>setAttendanceImport('clocks')}>Impor kehadiran</button>}{isAdmin&&<button type="button" className="secondary" onClick={()=>setAttendanceImport('requests')}>Impor pengajuan</button>}{!isBreakdown&&<a href={exportUrl('pdf')} className="secondary"><FileText size={17}/> Unduh PDF</a>}</div></div>{isBreakdown?<AttendanceBreakdown data={data.breakdown} rows={data.rows} from={filters.from} to={filters.to} cutoff={filters.cutoff_day} singleCode={filters.breakdown_codes==='single'} onCodeModeChange={single=>update('breakdown_codes',single?'single':'all')}/>:filters.view==='recap'?<AttendanceRecap rows={data.rows} filters={filters} onDetail={setAttendanceId}/>:<><section className="panel"><DataTable headers={['Tanggal','Pegawai / NIP','Kantor','Masuk (WIB)','Pulang (WIB)','Kemiripan wajah','Status','Terlambat','Pulang awal','Absent','Detail']} empty={!data.rows.data.length} emptyTitle="Belum ada kehadiran pada periode ini" emptyDescription="Coba periode atau kantor lain untuk melihat catatan kehadiran.">{data.rows.data.map((s:any)=><tr key={s.id??`${s.work_date}-${s.employee_id}`}><td>{s.work_date}</td><td><strong>{s.employee_snapshot.name}</strong><small className="cell-sub">{s.employee_snapshot.nip}</small></td><td>{s.employee_snapshot.office_name}</td><td>{dateTime(s.check_in_at)}</td><td>{dateTime(s.check_out_at)}</td><td><div style={{display:'grid',gap:4}}><FaceSimilarity label="Masuk" score={s.check_in_similarity_percent} source={s.check_in_source}/><FaceSimilarity label="Pulang" score={s.check_out_similarity_percent} source={s.check_out_source}/></div></td><td><Badge value={s.status}/></td><td>{attendanceDuration(s.late_minutes)}</td><td>{attendanceDuration(s.early_minutes)}</td><td>{s.status==="alpha"?<span className="badge red">Ya</span>:"—"}</td><td>{s.id != null ? <div className="flex items-center gap-2 whitespace-nowrap"><button type="button" className="secondary" aria-label={`Detail kehadiran ${s.employee_snapshot.name}`} onClick={()=>setAttendanceId(Number(s.id))}><Camera size={17}/>Detail</button>{isAdmin&&<button type="button" className="employee-action" title="Edit Clock In / Clock Out" aria-label={`Edit jam kehadiran ${s.employee_snapshot.name}`} onClick={()=>open(attendanceEditSpec(s))}><Pencil size={18} aria-hidden="true"/></button>}</div> : <span className="muted">-</span>}</td></tr>)}</DataTable><Pagination rows={data.rows}/></section><div className="info-line"><Info size={16}/>Absent dihitung setelah pergantian hari (WIB) jika pegawai dijadwalkan bekerja dan belum absen masuk. Kantor mengikuti penempatan pada tanggal tersebut.</div></>}</>}
    {['requests','claims','overtime'].includes(page)&&<RequestsPage {...{data,offices,filters,update}}/>}
    {page==='apk-releases'&&<AndroidReleasesPage releases={data.releases}/>}
    {page==='schedules'&&<SchedulePage {...{data,isAdmin,serverDate,filters,offices,open}}/>}
    {page==='documents'&&<>
        <div className="section-toolbar">
            <span className="muted">Penyimpanan privat · Maks. 10 MB per dokumen</span>
            {isAdmin&&<div className="row-actions">
                <button type="button" className="secondary" onClick={()=>open({title:'Buat pengumuman',url:'/admin/announcements',fields:[f('title','Judul'),f('body','Isi pengumuman','textarea'),f('office_id','Kantor (kosong = semua)','select',{required:false,options:officeOptions})]})}><Plus size={17}/>Pengumuman</button>
                <button type="button" className="primary" onClick={()=>open({title:'Unggah dokumen',url:'/admin/documents',fields:[f('title','Judul dokumen'),f('employee_id','Pegawai (kosong = dokumen perusahaan)','select',{required:false,options:data.employees.map((e:any)=>({value:e.id,label:e.name}))}),f('office_id','Kantor (kosong = semua)','select',{required:false,options:officeOptions}),f('file','Berkas','file')]})}><Plus size={17}/>Unggah dokumen</button>
            </div>}
        </div>
        <section className="panel">
            <DataTable headers={['Dokumen','Berkas','Cakupan','Diunggah','Tindakan']} empty={!data.rows.data.length} emptyTitle="Belum ada dokumen" emptyDescription="Dokumen yang dibagikan admin akan ditampilkan di sini.">
                {data.rows.data.map((d:any)=><tr key={d.id}>
                    <td><div className="person-cell"><FileText size={20}/><strong>{d.title}</strong></div></td>
                    <td>{d.original_name}</td>
                    <td>{d.employee_id?('Pribadi: '+(data.employees.find((e:any)=>e.id===d.employee_id)?.name||'Pegawai')):(offices.find((o:any)=>o.id===d.office_id)?.name||'Seluruh kantor')}</td>
                    <td>{dateTime(d.created_at)}</td>
                    <td><div className="row-actions">
                        <a href={`/admin/documents/${d.id}/download`} className="text-button"><Download size={16}/>Unduh</a>
                        {isAdmin&&(d.employee_id||d.office_id||data.canDeleteCompanyContent)?<button type="button" className="danger-button" aria-label={`Hapus dokumen ${d.title}`} onClick={()=>open({
                            title:'Hapus dokumen?',
                            description:`Dokumen “${d.title}” dan berkasnya akan dihapus permanen.`,
                            url:`/admin/documents/${d.id}`,
                            method:'delete',submitLabel:'Hapus dokumen',fields:[],
                        })}><Trash2 size={16} aria-hidden="true"/>Hapus</button>:null}
                    </div></td>
                </tr>)}
            </DataTable>
            <Pagination rows={data.rows}/>
        </section>
        <section className="panel">
            <div className="panel-heading"><h2>Pengumuman</h2></div>
            {!data.announcements.length?<Empty title="Belum ada pengumuman"/>:data.announcements.map((a:any)=><article className="announcement flex flex-wrap items-start justify-between gap-3" key={a.id}>
                <div className="min-w-0 flex-1 wrap-break-word">
                    <span className="eyebrow">{offices.find((o:any)=>o.id===a.office_id)?.name||'SELURUH KANTOR'}</span>
                    <h3>{a.title}</h3><p>{a.body}</p><small>{dateTime(a.created_at)}</small>
                </div>
                {isAdmin&&(a.office_id||data.canDeleteCompanyContent)?<button type="button" className="danger-button" aria-label={`Hapus pengumuman ${a.title}`} onClick={()=>open({
                    title:'Hapus pengumuman?',
                    description:`Pengumuman “${a.title}” akan dihapus permanen dari daftar pegawai.`,
                    url:`/admin/announcements/${a.id}`,
                    method:'delete',submitLabel:'Hapus pengumuman',fields:[],
                })}><Trash2 size={16} aria-hidden="true"/>Hapus</button>:null}
            </article>)}
        </section>
    </>}
    {page==='attendance'&&<ReportDownloadHistory exports={data.exports ?? []} open={open}/>}{page==='users'&&<UserManagement data={data} filters={filters} open={open} auth={auth}/>} {page==='audit-logs'&&<AuditLogs data={data} filters={filters}/>} {page==='settings'&&<SettingsPage data={data}/>}{page==='api-docs'&&<><div id="api-audience-panel-external" role="tabpanel" aria-labelledby="api-audience-external" hidden={apiAudience!=='external'}><ApiDocumentation data={data}/></div><div id="api-audience-panel-internal" role="tabpanel" aria-labelledby="api-audience-internal" hidden={apiAudience!=='internal'}><InternalApiDocumentation catalog={data.internalApi ?? {endpoints:[],schemas:{}}}/></div></>} {page==='storage'&&<StoragePage data={data} filters={filters} offices={offices} branches={branches}/>}
    <footer className="page-footer"><span>SEMAR BKK Jateng <span className="footer-sep">/</span> Sistem Kehadiran Pegawai</span><span>Zona waktu Asia/Jakarta · WIB</span></footer></main></div><AdminErrorBoundary onDismiss={dismissFailedDialog}>{passwordEmployee&&<EmployeePasswordResetDialog employee={passwordEmployee} onClose={()=>setPasswordEmployee(null)}/>}{form&&<ActionForm key={form.title} spec={form} onClose={()=>setForm(null)}/>}{page==='employees'&&employeeHistoryMode&&<EmployeeHistoryDialog key={employeeHistoryMode} mode={employeeHistoryMode} employees={data.rows.data} assignments={data.assignments} history={data.history} locations={data.locations} offices={offices} canManage={isAdmin} today={serverDate} onClose={()=>setEmployeeHistoryMode(null)}/>} {bulkLocationOpen&&<BulkLocationAssignmentDialog offices={offices} locations={data.locations} mapConfig={data.mapConfig} today={serverDate} onClose={()=>setBulkLocationOpen(false)}/>} {locationEmployee&&<EmployeeLocationDialog key={locationEmployee.id} employee={locationEmployee} assignments={data.assignments} locations={data.locations} offices={offices} defaultLocations={data.locationAccess?.[locationEmployee.id]?.default_locations ?? []} today={serverDate} onClose={()=>setLocationEmployee(null)}/>} {page==='attendance'&&attendanceImport==='clocks'&&<AttendanceImportDialog onClose={()=>setAttendanceImport(null)}/>} {page==='attendance'&&attendanceImport==='requests'&&<AttendanceRequestImportDialog onClose={()=>setAttendanceImport(null)}/>} {attendanceId!==null&&<AttendanceDetailDialog id={attendanceId} onClose={()=>setAttendanceId(null)}/>} {devicesEmployee&&<EmployeeDevicesDialog key={devicesEmployee.id} employee={devicesEmployee} onClose={()=>setDevicesEmployee(null)}/>} {faceEmployee&&<FaceEnrollmentDialog employee={faceEmployee} onClose={()=>setFaceEmployee(null)}/>}{leaveEmployee&&<LeaveBalanceDialog employee={leaveEmployee} initial={data.leaveBalances[leaveEmployee.id]} years={data.leaveYears} onClose={()=>setLeaveEmployee(null)}/>}</AdminErrorBoundary>
</div>;
}

function AttendancePercentageBadge({present, total}: {present: number; total: number}) {
    const percentage = total > 0 ? Math.min(100, Math.max(0, present / total * 100)) : 0;
    const hue = percentage === 100 ? 215 : percentage * 1.4;
    const displayed = percentage < 100 ? Math.min(99.9, percentage) : percentage;
    return <span className="inline-flex min-w-16 items-center justify-center whitespace-nowrap rounded-full border px-3 py-1 text-xs font-semibold tabular-nums"
        title={`${present} hadir dari ${total} pegawai`}
        style={{color: `hsl(${hue} 75% 27%)`, backgroundColor: `hsl(${hue} 80% 95%)`, borderColor: `hsl(${hue} 65% 82%)`}}>
        {displayed.toLocaleString('id-ID', {minimumFractionDigits: 1, maximumFractionDigits: 1})}%
    </span>;
}

function BranchTable({rows: allRows}: {rows: {id: number; name: string; total: number; present: number; late: number; leave: number; missing: number}[]}) {
    const rows = allRows.filter(row => row.total > 0);
    return (
        <div className="dashboard-branch-table">
            <DataTable headers={['Cabang','Pegawai','Hadir','Terlambat','Cuti / sakit / izin','Belum absen','Persentase kehadiran']}
                scrollLabel="Tabel kehadiran per cabang" empty={!rows.length}>
                {rows.map(row => (
                    <tr key={row.id}>
                        <td><strong>{row.name.replace(/^Kc\.\s*/i, '')}</strong></td>
                        <td>{row.total}</td>
                        <td>{row.present}</td>
                        <td>{row.late}</td>
                        <td>{row.leave}</td>
                        <td>{row.missing}</td>
                        <td><AttendancePercentageBadge present={row.present} total={row.total}/></td>
                    </tr>
                ))}
            </DataTable>
        </div>
    );
}
function FaceSimilarity({label, score, source}: {label: string; score?: number | null; source?: string | null}) {
    if (score == null && source) {
        const text = source === 'request' ? 'Pengajuan disetujui' : source === 'admin' ? 'Koreksi admin' : 'Tercatat tanpa skor wajah';
        return <small className="cell-sub"><span>{label}</span><span className="badge neutral ml-2" title="Jam sudah tercatat; tidak ada skor kemiripan wajah untuk catatan ini.">{text}</span></small>;
    }
    if (score == null) {
        return <small className="cell-sub">{label} —</small>;
    }

    const hue = Math.max(0, score - 50) * 2.5;
    const percentage = new Intl.NumberFormat('id-ID', {maximumFractionDigits: 1}).format(score);
    return (
        <div style={{display:'flex',alignItems:'center',justifyContent:'space-between',gap:8,whiteSpace:'nowrap'}}>
            <small>{label}</small>
            <span className="badge" title="Skor kemiripan dari model wajah"
                style={{backgroundColor:`hsl(${hue} 75% 91%)`,color:`hsl(${hue} 80% 24%)`}}>
                {percentage}%
            </span>
        </div>
    );
}


function OfficePage({data,offices,branches,isAdmin,open,branchOptions,editingOfficeId}:any) {
    const [query,setQuery]=useState('');const [statusFilter,setStatusFilter]=useState('');const [saving,setSaving]=useState(false);const [selectedId,setSelectedId]=useState<number|undefined>((offices.find((o:any)=>o.type==='KC')||offices[0])?.id);const selected=offices.find((o:any)=>o.id===(editingOfficeId||selectedId));const [expanded,setExpanded]=useState<number[]>([selected?.branch_id]);const [locationId,setLocationId]=useState<number|undefined>();
    const locations=data.locations.filter((l:any)=>l.office_id===selected?.id);const location=locationId===0?undefined:(locations.find((l:any)=>l.id===locationId)||locations[0]);
    const [coords,setCoords]=useState({latitude:location?.latitude??'',longitude:location?.longitude??'',radius_m:location?.radius_m||100,name:location?.name||'',active:location?.active??true,coordinates_confirmed:false});
    useEffect(()=>{setCoords({latitude:location?.latitude??'',longitude:location?.longitude??'',radius_m:location?.radius_m||100,name:location?.name||`Titik absensi ${selected?.name||''}`,active:location?.active??true,coordinates_confirmed:false});},[selected?.id,location?.id,location?.updated_at]);
    const officeForm=(office?:any)=>open({title:office?'Ubah data kantor':'Tambah kantor',wide:true,url:`/admin/offices${office?'/'+office.id:''}`,method:office?'put':'post',initial:office?{code:office.code,name:office.name,type:office.type,branch_id:office.type==='KK'?(office.branch_id??''):'',address:office.address??'',active:Boolean(office.active)}:{active:true,type:'KK',branch_id:''},fields:[f('code','Kode kantor (6 digit)'),f('name','Nama kantor'),f('type','Jenis kantor','select',{options:[{value:'KP',label:'Kantor pusat'},{value:'KW',label:'Kantor wilayah'},{value:'KC',label:'Kantor cabang'},{value:'KK',label:'Kantor kas'}]}),f('branch_id','Cabang induk','select',{options:[{value:'',label:'Tanpa cabang induk'},...branchOptions.filter((option:any)=>Number(option.value)>0)],required:false,visibleWhen:values=>values.type==='KK'}),f('address','Alamat','textarea',{required:false}),f('active','Kantor aktif','checkbox')]});
    const locationStatus=(office:any)=>{
        if(!office.active)return 'inactive';
        const points=data.locations.filter((item:any)=>item.office_id===office.id);
        if(!points.length)return 'missing';
        if(points.some((item:any)=>item.requires_review))return 'review';
        return points.some((item:any)=>item.active)?'ready':'inactive';
    };
    const missingCount=offices.filter((office:any)=>locationStatus(office)==='missing').length;
    const reviewCount=offices.filter((office:any)=>locationStatus(office)==='review').length;
    const matches=(o:any)=>`${o.name} ${o.code} ${o.address||''}`.toLowerCase().includes(query.toLowerCase())&&(!statusFilter||locationStatus(o)===statusFilter);
    const branchOffices = new Map<number, number>();
    for (const office of offices) {
        if (office.type === 'KC' && office.branch_id != null && !branchOffices.has(office.branch_id)) {
            branchOffices.set(office.branch_id, office.id);
        }
    }
    const cashOfficesByParent = new Map<number, typeof offices>();
    const directoryOffices = offices.filter((office: any) => {
        if (office.type !== 'KK') return true;
        const parentId = branchOffices.get(office.branch_id);
        if (parentId === undefined) return true;
        const children = cashOfficesByParent.get(parentId) ?? [];
        children.push(office);
        cashOfficesByParent.set(parentId, children);
        return false;
    });
    const row=(office:any,child=false)=>{
        const children = cashOfficesByParent.get(office.id) ?? [];
        const hasChildren=!child&&children.length>0;
        const isExpanded=expanded.includes(office.branch_id);
        const status=locationStatus(office);
        const missingChildren=children.filter((item:any)=>locationStatus(item)==='missing').length;
        return <tr key={office.id} className={`${selected?.id===office.id&&editingOfficeId?'selected-row':''} ${child?'child-office':''} coordinate-row-${status}`}>
            <td><div className="office-name">{!child&&(hasChildren?<button type="button" className="icon-button expand-button" aria-label={`${isExpanded?'Tutup':'Buka'} kantor kas ${office.name}`} aria-expanded={isExpanded} onClick={()=>setExpanded(isExpanded?expanded.filter(id=>id!==office.branch_id):[...expanded,office.branch_id])}><ChevronRight size={16} className={isExpanded?'rotated':''}/></button>:<span className="office-expand-spacer"/>)}<Building2 size={child?18:20}/><div><strong>{office.name}</strong><small>{office.code}{!child&&office.type==='KC'&&<>{' \u00b7 '}{children.length} kantor kas</>}</small>{hasChildren&&missingChildren>0&&<small className="coordinate-child-note">{missingChildren} kantor kas belum memiliki titik</small>}</div></div></td>
            <td><span className={`coordinate-status coordinate-status-${status}`}><MapPin size={14}/>{status==='missing'?'Belum ditentukan':status==='review'?'Perlu ditinjau':status==='inactive'?'Lokasi nonaktif':'Titik tersedia'}</span></td>
            <td><Badge value={office.active}/></td>
            <td><div className="employee-actions">{isAdmin&&<button type="button" className="employee-action" title="Edit data kantor" aria-label={`Edit data kantor ${office.name}`} onClick={()=>officeForm(office)}><Pencil size={18} aria-hidden="true"/></button>}<Link className="employee-action" title="Pengaturan lokasi absensi" aria-label={`Buka peta dan pengaturan lokasi ${office.name}`} href={`/admin/offices/${office.id}/locations`}><MapPin size={18} aria-hidden="true"/></Link>{isAdmin&&<button type="button" className="secondary" style={{minHeight:34,padding:'6px 9px',fontSize:12,gap:5,whiteSpace:'nowrap'}} aria-label={`${office.active?'Nonaktifkan':'Aktifkan'} ${office.name}`} onClick={()=>open({title:`${office.active?'Nonaktifkan':'Aktifkan'} ${office.name}?`,description:office.active?'Titik absensi kantor ini tidak dapat dipakai selama kantor nonaktif. Data dan riwayat tetap tersimpan.':'Kantor akan diaktifkan kembali. Titik absensi tetap mengikuti pengaturan masing-masing lokasi.',url:`/admin/offices/${office.id}/active`,method:'patch',submitLabel:office.active?'Nonaktifkan':'Aktifkan',initial:{active:!office.active},fields:[]})}><Power size={15} aria-hidden="true"/>{office.active?'Nonaktifkan':'Aktifkan'}</button>}{isAdmin&&<button type="button" className="employee-action text-red-600" title="Hapus kantor" aria-label={`Hapus ${office.name}`} onClick={()=>open({title:`Hapus ${office.name}?`,description:'Kantor akan dihapus dari daftar dan titik absensinya dinonaktifkan. Riwayat transaksi tetap tersimpan.',url:`/admin/offices/${office.id}`,method:'delete',submitLabel:'Hapus kantor',initial:{},fields:[]})}><Trash2 size={18} aria-hidden="true"/></button>}</div></td>
        </tr>;
    };
    return <>{!editingOfficeId&&<><div className="office-summary"><span><Building2 size={19}/><strong>{branches.length} cabang</strong></span><i/><span><Layers size={19}/>{offices.filter((o:any)=>o.type==='KK').length} kantor kas</span><i/><span>{offices.filter((o:any)=>['KP','KW'].includes(o.type)).length} kantor pusat & wilayah</span></div><div className="coordinate-summary" role="status"><span><i className="coordinate-dot ready"/>Titik tersedia: <strong>{offices.filter((office:any)=>locationStatus(office)==='ready').length}</strong></span><span><i className="coordinate-dot missing"/>Belum ditentukan: <strong>{missingCount}</strong></span>{reviewCount>0&&<span><i className="coordinate-dot review"/>Perlu ditinjau: <strong>{reviewCount}</strong></span>}</div><div className="office-directory"><section className="panel office-list"><div className="office-toolbar"><div className="local-search"><Search size={18}/><input className="search-input" value={query} onChange={e=>setQuery(e.target.value)} placeholder="Cari nama atau kode kantor…" aria-label="Cari kantor"/></div><div className="coordinate-filter"><SelectControl label="Status titik absensi" value={statusFilter} onChange={value=>setStatusFilter(String(value))} options={[{value:'',label:'Semua titik absensi'},{value:'missing',label:`Belum ditentukan (${missingCount})`},{value:'review',label:`Perlu ditinjau (${reviewCount})`},{value:'ready',label:'Titik tersedia'},{value:'inactive',label:'Lokasi nonaktif'}]}/></div><a className="secondary" href={`/admin/offices/export?${new URLSearchParams({q:query,location_status:statusFilter})}`}><Download size={18}/>Ekspor Excel</a>{isAdmin&&<button className="primary" onClick={()=>officeForm()}><Plus size={18}/>Tambah kantor</button>}</div><DataTable headers={['Nama kantor (struktur)','Titik absensi','Status','Tindakan']} empty={!offices.some(matches)}>{directoryOffices.map((o:any)=>{const children=cashOfficesByParent.get(o.id)??[];if(!matches(o)&&!children.some(matches))return null;return <React.Fragment key={o.id}>{row(o)}{(expanded.includes(o.branch_id)||query||statusFilter)&&children.filter((c:any)=>matches(c)||(!statusFilter&&matches(o))).map((c:any)=>row(c,true))}</React.Fragment>;})}</DataTable><div className="office-list-footer">{offices.length} kantor dari sumber tb_kantor · kode asli dipertahankan</div></section></div></>}{editingOfficeId&&<><div className="section-toolbar"><Link href="/admin/offices" className="secondary"><ChevronRight size={16} style={{transform:'rotate(180deg)'}}/>Kembali ke daftar kantor</Link></div><section className="panel office-editor office-location-page">{selected?<><div className="panel-heading"><div className="person-cell"><div className="square-icon"><Building2 size={23}/></div><div><h2 id="office-location-title">{selected.name}</h2><p>{selected.code} · {selected.type} <span className="dot-sep">·</span> <Badge value={selected.active}/></p></div></div><div className="office-editor-actions">{isAdmin&&<button type="button" className="text-button" disabled={saving} onClick={()=>officeForm(selected)}>Ubah kantor</button>}</div></div><div className="editor-content"><p className="office-address">{selected.address||'Alamat belum tersedia dari sumber.'}</p>{location?.source_note&&<div className={`coordinate-source-note ${location.requires_review?'needs-review':''}`}><Info size={17}/><div><strong>{location.requires_review?'Periksa koordinat sebelum diaktifkan':'Catatan sumber koordinat'}</strong><p>{location.source_note}</p></div></div>}<div className="location-selector"><label>Titik absensi<SelectControl label="Titik absensi" value={location?.id||''} disabled={!locations.length} placeholder={locationId===0?'Titik baru (belum disimpan)':'Belum ada titik absensi'} options={locations.map((l:any)=>({value:l.id,label:l.name}))} onChange={value=>setLocationId(Number(value))}/></label>{isAdmin&&<button type="button" className="secondary" title="Tambah titik absensi" aria-label="Tambah titik absensi" onClick={()=>{setLocationId(0);setCoords({latitude:'',longitude:'',radius_m:100,name:`Titik absensi ${selected.name}`,active:true,coordinates_confirmed:false});}}><Plus size={18}/></button>}</div><form onSubmit={e=>{e.preventDefault();if(!isAdmin)return;const url=`/admin/locations${location?'/'+location.id:''}`;setSaving(true);router[location?'put':'post'](url,{...coords,office_id:selected.id},{preserveState:'errors',preserveScroll:'errors',onFinish:()=>setSaving(false)});}}><label>Nama lokasi<input required disabled={!isAdmin} value={coords.name} onChange={e=>setCoords({...coords,name:e.target.value})}/></label><div className="two-inputs"><label>Latitude <span className="required">*</span><input type="number" step="any" min="-90" max="90" required disabled={!isAdmin} value={coords.latitude} onChange={e=>setCoords({...coords,latitude:e.target.value})} placeholder="-7.0000000"/></label><label>Longitude <span className="required">*</span><input type="number" step="any" min="-180" max="180" required disabled={!isAdmin} value={coords.longitude} onChange={e=>setCoords({...coords,longitude:e.target.value})} placeholder="110.0000000"/></label></div><label>Radius absensi (meter)<NumberControl label="Radius absensi dalam meter" required min={10} max={2000} disabled={!isAdmin} value={coords.radius_m} onChange={value=>setCoords({...coords,radius_m:Number(value)})}/></label><GoogleLocationMap apiKey={data.mapConfig?.apiKey||''} mapId={data.mapConfig?.mapId||'DEMO_MAP_ID'} latitude={coords.latitude===''?null:Number(coords.latitude)} longitude={coords.longitude===''?null:Number(coords.longitude)} radius={Number(coords.radius_m)} onMove={isAdmin?(latitude,longitude)=>setCoords(current=>({...current,latitude,longitude})):undefined}/><div className="info-line"><Info size={16}/>{isAdmin?'Klik peta atau geser pin untuk menentukan titik. Lingkaran menunjukkan radius absensi. Simpan perubahan setelah titik sesuai.':'Lingkaran pada peta menunjukkan area absensi yang diizinkan.'}</div>{location?.requires_review&&isAdmin&&<label className="checkbox-field coordinate-confirm"><input type="checkbox" checked={coords.coordinates_confirmed} required={coords.active} onChange={event=>setCoords({...coords,coordinates_confirmed:event.target.checked})}/>Saya sudah memeriksa peta dan memastikan titik sesuai lokasi kantor.</label>}<label className="checkbox-field"><input type="checkbox" disabled={!isAdmin} checked={coords.active} onChange={e=>setCoords({...coords,active:e.target.checked})}/>Lokasi aktif</label><div className="editor-footer"><span className="muted">{location?`${data.assignments.filter((a:any)=>a.attendance_location_id===location.id).length} penugasan lokasi`:'Lokasi baru'}</span>{isAdmin&&<button className="primary" disabled={saving}><Check size={17}/>{saving?'Menyimpan...':'Simpan perubahan'}</button>}</div></form></div></>:<Empty/>}</section></>}</>;
}

type ReportDownload = { id: number; format: string; from: string | null; to: string | null; created_at: string; download_url: string; delete_url: string };

function ReportDownloadHistory({exports, open}: {exports: ReportDownload[]; open: (spec: FormSpec) => void}) {
    const [refreshing, setRefreshing] = useState(false);

    return <section className="panel" aria-busy={refreshing}>
        <div className="panel-heading">
            <div><h2>Riwayat unduhan laporan</h2><p>File tersedia selama 24 jam sejak ekspor diminta.</p></div>
            <button type="button" className="text-button" disabled={refreshing} onClick={() => {
                setRefreshing(true);
                router.reload({only: ['data.exports'], onFinish: () => setRefreshing(false)});
            }}>{refreshing ? 'Memuat...' : 'Perbarui riwayat'}</button>
        </div>
        <DataTable headers={['Diminta', 'Periode laporan', 'Format', 'Tindakan']} empty={!exports.length} emptyTitle="Belum ada laporan siap diunduh">
            {exports.map(report => <tr key={report.id}>
                <td>{dateTime(report.created_at)}</td>
                <td>{report.from && report.to && report.from !== report.to ? `${report.from} s.d. ${report.to}` : report.from ?? 'Periode tidak tersedia'}</td>
                <td>{report.format.toUpperCase()}</td>
                <td><div className="flex items-center gap-4"><a className="text-button" href={report.download_url}><Download size={15}/>Unduh ulang</a>
                    <button type="button" className="text-button text-red-600!" aria-label={`Hapus laporan ${report.format.toUpperCase()} ${dateTime(report.created_at)}`} onClick={() => open({
                        title: 'Hapus riwayat unduhan?', description: 'Riwayat dan file ekspor laporan ini akan dihapus. Anda dapat membuat ekspor baru dari laporan kehadiran.',
                        url: report.delete_url, method: 'delete', submitLabel: 'Hapus', initial: {}, fields: [],
                    })}><Trash2 size={15}/>Hapus</button>
                </div></td>
            </tr>)}
        </DataTable>
    </section>;
}

function RequestEmployeeAvatar({employee, large = false}: {employee?: {id: number; name: string; photo_url?: string | null}; large?: boolean}) {
    const [failedPhoto, setFailedPhoto] = useState<string | null>(null);
    const initials = String(employee?.name ?? '').trim().split(/\s+/).slice(0, 2).map(part => part.charAt(0)).join('').toUpperCase() || 'PG';
    return <span className="employee-avatar" aria-hidden="true" style={large ? {width: 56, height: 56, flexBasis: 56, fontSize: 16} : undefined}>
        {initials}
        {employee?.photo_url && failedPhoto !== employee.photo_url && <img src={employee.photo_url} alt="" loading="lazy" decoding="async" onError={() => setFailedPhoto(employee.photo_url ?? null)}/>}
    </span>;
}

function BulkRequestApproval({ids, blocked, blockedOnly, onToggleBlocked, open}: {
    ids: number[];
    blocked: number;
    blockedOnly: boolean;
    onToggleBlocked: () => void;
    open: (spec: FormSpec) => void;
}) {
    if (ids.length === 0 && blocked === 0 && !blockedOnly) return null;
    const bulkCount = ids.length.toLocaleString('id-ID');
    const confirmBulkApproval = () => open({
        title: 'Setujui semua pengajuan',
        description: `Setujui ${bulkCount} pengajuan yang memenuhi syarat sesuai filter aktif, termasuk di halaman berikutnya. Koreksi absensi mengisi jam yang masih kosong dan cuti memakai saldo yang tersedia.`,
        url: '/admin/requests/approve-all',
        method: 'post',
        submitLabel: `Ya, setujui ${bulkCount} pengajuan`,
        initial: {confirmed: true, request_ids: ids},
        fields: [],
    });
    return <div className="ml-auto flex shrink-0 flex-wrap items-center justify-end gap-3">
        {(blocked > 0 || blockedOnly) && <button type="button" className="badge amber whitespace-nowrap"
            aria-pressed={blockedOnly} onClick={onToggleBlocked}>
            {blocked.toLocaleString('id-ID')} tidak bisa disetujui
            {blockedOnly && <X size={14} aria-label="Hapus filter"/>}
        </button>}
        <button type="button" className="primary" disabled={ids.length === 0} onClick={confirmBulkApproval}>
            <Check size={16} aria-hidden="true"/>Setujui semua ({bulkCount})
        </button>
    </div>;
}

type EditableLeaveType = {id: number; name: string; default_days: number; unlimited: boolean | number};

function ChangeRequestLeaveType({requestId, currentType, options, busy}: {
    requestId: number;
    currentType: number;
    options: EditableLeaveType[];
    busy: boolean;
}) {
    const [editing, setEditing] = useState(false);
    const form = useForm({leave_type_id: String(currentType)});

    if (!editing) {
        return <button type="button" className="secondary" disabled={busy} onClick={() => {
            form.setData('leave_type_id', String(currentType));
            setEditing(true);
        }}>Ubah jenis cuti</button>;
    }

    return <form className="space-y-2" onSubmit={event => {
        event.preventDefault();
        form.patch('/admin/requests/' + requestId + '/leave-type', {
            preserveScroll: true,
            onSuccess: () => setEditing(false),
        });
    }}>
        <label>Jenis cuti
            <select value={form.data.leave_type_id} disabled={form.processing}
                onChange={event => form.setData('leave_type_id', event.target.value)}>
                {options.map(option => <option key={option.id} value={option.id}>{option.name} ({option.unlimited ? 'Tanpa batas' : `${option.default_days} hari`})</option>)}
            </select>
        </label>
        {form.errors.leave_type_id && <p className="field-error" role="alert">{form.errors.leave_type_id}</p>}
        <div className="flex flex-wrap gap-2">
            <button type="button" className="secondary" disabled={form.processing} onClick={() => {
                form.clearErrors();
                setEditing(false);
            }}>Batal</button>
            <button className="primary" disabled={busy || form.processing || Number(form.data.leave_type_id) === currentType}>Simpan jenis cuti</button>
        </div>
    </form>;
}

function RequestsPage({data,offices,filters,update}:any) {
    const [selectedId,setSelectedId]=useState<number|undefined>(()=>data.rows.data[0]?.id);const selected=data.rows.data.find((r:any)=>r.id===selectedId)||data.rows.data[0];const [note,setNote]=useState('');const [busy,setBusy]=useState(false);
    useEffect(()=>{setNote('');if(selected?.id!==selectedId){setSelectedId(selected?.id);}},[selected?.id]);
    const canDecide = (request: {can_decide: boolean}) => request.can_decide;
    const decide = (requestId: number, decision: 'approved' | 'rejected', decisionNote = '') => {
        if (busy) return;
        setBusy(true);
        router.post(`/admin/requests/${requestId}/decision`, {decision, note: decisionNote}, {
            preserveScroll: true,
            onFinish: () => setBusy(false),
        });
    };
    const employee=data.employees.find((e:any)=>e.id===selected?.employee_id);
    const rejection = data.actions.filter((action:any)=>action.employee_request_id===selected?.id && action.decision==='rejected').sort((left:any,right:any)=>Number(right.id)-Number(left.id))[0];
    return <>
        <div className="tabs">{[['','Semua'],['submitted','Menunggu'],['approved','Disetujui'],['rejected','Ditolak'],['cancelled','Dibatalkan']].map(([value,label])=><button key={value} onClick={()=>update('status',value)} className={(filters.status||'')===value?'active':''}>{label}</button>)}</div>
        <div className="requests-grid"><section className="panel requests-list"><DataTable headers={['No','Pegawai','Kantor','Jenis','Tanggal','Durasi / nominal','Persetujuan','Status']} empty={!data.rows.data.length} emptyTitle="Tidak ada pengajuan" emptyDescription="Pengajuan ditampilkan sesuai kantor, jenis, dan status yang dipilih.">{data.rows.data.map((request: any, index: number) => {
        const rowEmployee = data.employees.find((employee: any) => employee.id === request.employee_id);
        const employeeName = rowEmployee?.name || `#${request.employee_id}`;
        const approveLabel = request.type === 'koreksi' ? 'Terapkan' : 'Setujui';

        return <tr key={request.id} className={selected?.id === request.id ? 'selected-row' : ''} onClick={() => setSelectedId(request.id)}>
            <td>{(data.rows.from || 1) + index}</td>
            <td><div className="employee-identity"><RequestEmployeeAvatar employee={rowEmployee}/><strong>{employeeName}</strong></div></td>
            <td>{offices.find((office: any) => office.id === request.office_id)?.name}</td>
            <td>{request.type === 'cuti' ? (request.details?.leave_type_name || labels.cuti) : labels[request.type]}</td>
            <td>{request.start_date}<small className="cell-sub">{request.end_date !== request.start_date ? `s.d. ${request.end_date}` : ''}</small></td>
            <td>{request.type === 'koreksi'
                ? [request.details?.proposed_check_in && 'Clock In', request.details?.proposed_check_out && 'Clock Out'].filter(Boolean).join(' / ')
                : request.type === 'klaim' ? money(request.amount) : `${request.duration} ${request.type === 'lembur' ? 'menit' : 'hari'}`}</td>
            <td>
                {canDecide(request) && <button type="button" className="primary w-full"
                    disabled={busy} aria-label={`${approveLabel} pengajuan ${employeeName} tanggal ${request.start_date}`}
                    onClick={event => {
                        event.stopPropagation();
                        decide(request.id, 'approved');
                    }}>
                    <Check size={14} aria-hidden="true"/>{approveLabel}
                </button>}
            </td>
            <td><Badge value={request.status}/></td>
        </tr>;
    })}</DataTable><Pagination rows={data.rows}/></section><section className="panel request-detail"><div className="panel-heading"><h2>Detail pengajuan</h2></div>{selected?<div className="detail-content"><div className="request-person"><RequestEmployeeAvatar key={employee?.id} employee={employee} large/><div><h3>{employee?.name||'Pegawai'}</h3><p className="muted">NIP {employee?.nip}</p></div></div><dl><dt>Jenis pengajuan</dt><dd>{(selected.type==='cuti'&&selected.details?.leave_type_name)||labels[selected.type]}</dd><dt>Cabang / kantor</dt><dd>{offices.find((o:any)=>o.id===selected.office_id)?.name}</dd>{selected.branch_name&&<><dt>Cabang induk</dt><dd>{selected.branch_name}</dd></>}<dt>Tanggal</dt><dd>{selected.start_date}{selected.end_date!==selected.start_date&&` s.d. ${selected.end_date}`}</dd>{selected.type==='koreksi'? <>{selected.details?.adjust_recorded_clock&&<><dt>{selected.details.adjust_recorded_clock==='in'?'Clock In tercatat (WIB)':'Clock Out tercatat (WIB)'}</dt><dd>{dateTime(selected.details.original_clock)}</dd></>}<dt>Usulan Clock In (WIB)</dt><dd>{dateTime(selected.details?.proposed_check_in)}</dd><dt>Usulan Clock Out (WIB)</dt><dd>{dateTime(selected.details?.proposed_check_out)}</dd></>:<><dt>Durasi</dt><dd>{selected.duration} {selected.type==='lembur'?'menit':'hari'}</dd></>}{selected.leave_balance&&<><dt>Jatah cuti {selected.leave_balance.year}</dt><dd>{selected.leave_balance.unlimited ? 'Tanpa batas' : `${selected.leave_balance.granted_days} hari`}</dd><dt>Sisa saldo cuti</dt><dd>{selected.leave_balance.unlimited ? 'Tanpa batas' : `${selected.leave_balance.remaining_days} hari`}</dd></>}{selected.type==='klaim'&&<><dt>Nominal</dt><dd>{money(selected.amount)}</dd></>}<dt>Alasan</dt><dd>{selected.reason}</dd>{selected.type==='lembur'&&selected.details?.start_time&&<><dt>Jam lembur</dt><dd>{selected.details.start_time} - {selected.details.end_time} WIB</dd></>}{selected.details?.duration_minutes&&<><dt>Jam izin</dt><dd>{selected.details.start_time} - {selected.details.end_time} ({selected.details.duration_minutes} menit)</dd></>}{selected.attachment_name&&<><dt>Lampiran</dt><dd><RequestAttachment key={`${selected.id}-attachment`} url={`/admin/requests/${selected.id}/attachment`} name={selected.attachment_name}/></dd></>}{!!selected.attachment_files?.length&&<><dt>Lampiran</dt><dd>{selected.attachment_files.map((file:{name:string},index:number)=><div key={index}><RequestAttachment key={`${selected.id}-${index}`} url={`/admin/requests/${selected.id}/attachment/${index}`} name={file.name}/></div>)}</dd></>}<dt>Status</dt><dd><Badge value={selected.status}/></dd>{selected.status==='rejected'&&<><dt>Alasan penolakan</dt><dd style={{color:'#a53743',whiteSpace:'pre-wrap'}}>{rejection?.note?.trim()||'Tidak ada alasan penolakan yang dicatat.'}</dd></>}</dl>{selected.can_change_leave_type && data.editableLeaveTypes?.length > 0 && <ChangeRequestLeaveType key={selected.id} requestId={selected.id} currentType={Number(selected.details?.leave_type_id ?? 1)} options={data.editableLeaveTypes} busy={busy}/>}{selected.type==='koreksi'&&<div className="info-line"><Info size={16}/>{selected.status==='approved'?(selected.details?.import_attendance_issue ? 'Pengajuan diimpor. Jam kehadiran belum diterapkan. '+selected.details.import_attendance_issue : 'Pengajuan sudah diterapkan ke laporan kehadiran.'):selected.status==='submitted'?(selected.details?.adjust_recorded_clock?'Tinjau jam tercatat dan jam usulan sebelum menerapkan koreksi pada laporan kehadiran.':'Terapkan untuk menyetujui dan mengganti jam kehadiran sesuai usulan, termasuk jam yang sudah tercatat.'):'Pengajuan ini tidak diterapkan ke laporan kehadiran.'}</div>}<div className="request-history"><h3>Riwayat pengajuan</h3><div className="timeline-item"><CheckCircle2 size={19}/><div><strong>Diajukan</strong><small>{dateTime(selected.created_at)}</small></div></div>{data.actions.filter((a:any)=>a.employee_request_id===selected.id).map((a:any)=><div className="timeline-item" key={a.id}><CheckCircle2 size={19}/><div><strong>{labels[a.decision]}</strong><small>{dateTime(a.created_at)}</small><p>{a.note}</p></div></div>)}{selected.status==='submitted'&&<div className="timeline-item pending"><Clock3 size={19}/><div><strong>Menunggu keputusan</strong><small>Approver ditentukan oleh sistem</small></div></div>}</div>{canDecide(selected)?<><label>Catatan (opsional)<textarea value={note} onChange={e=>setNote(e.target.value)} placeholder="Tulis catatan atau alasan penolakan…"/></label><div className="decision-buttons"><button className="danger-button" disabled={busy} onClick={()=>decide(selected.id,'rejected',note)}>Tolak</button><button className="primary" disabled={busy} onClick={()=>decide(selected.id,'approved',note)}>{selected.type==='koreksi'?<><Check size={17}/>Terapkan</>:'Setujui'}</button></div></>:selected.status==='submitted'&&<div className="info-line"><Info size={16}/>Akun Anda tidak memiliki izin untuk memutuskan pengajuan ini.</div>}</div>:<Empty title="Pilih pengajuan" description="Detail dan riwayat akan ditampilkan di sini."/>}</section></div></>;
}

function SimpegSourceSettings({data}: {data: {
    simpegSource: string;
    simpegLiveInterval: number;
    simpegSources: Record<string, boolean>;
    simpegSync: any;
    canConfigureApplication: boolean;
}}) {
    const sources = [
        {value: 'mysql', label: 'Database SIMPEG (baca-saja)'},
        {value: 'api', label: 'API SIMPEG (daftar pegawai aktif)'},
        {value: 'api-live', label: 'API SIMPEG (langsung, tanpa cron)'},
    ].map(option => ({...option, disabled: !data.simpegSources[option.value]}));
    const current = sources.find(source => source.value === data.simpegSource);
    const form = useForm({driver: current?.value ?? ''});

    return <section className="panel">
        <div className="panel-heading"><div><h2>Integrasi SIMPEG</h2><p>Sumber data induk pegawai</p></div></div>
        <div className="settings-content">
            <p>Sumber aktif <strong>{current?.label ?? 'HTTP lama'}</strong>. {data.simpegSource === 'api-live' ? 'Data dicek saat halaman Pegawai dibuka dan diperbarui otomatis selama halaman aktif.' : 'Cron memeriksa data setiap menit.'}</p>
            {data.canConfigureApplication && <form className="flex flex-col gap-3" onSubmit={event => {
                event.preventDefault();
                if (data.simpegSources[form.data.driver]) {
                    form.put('/admin/settings/simpeg-source', {preserveScroll: true});
                }
            }}>
                <label>Sumber sinkronisasi
                    <SelectControl label="Sumber sinkronisasi" value={form.data.driver} onChange={value => form.setData('driver', value)}
                        options={sources.map(option => ({...option, label: option.disabled ? option.label + ' · Belum dikonfigurasi' : option.label}))}
                        disabled={form.processing}/>
                </label>
                {form.errors.driver && <small className="field-error" role="alert">{form.errors.driver}</small>}
                <div><button type="submit" className="primary" disabled={form.processing || !form.isDirty || !data.simpegSources[form.data.driver]}>
                    {form.processing ? 'Menyimpan…' : 'Simpan sumber SIMPEG'}
                </button></div>
            </form>}
            <SimpegSyncStatus status={data.simpegSync} liveInterval={data.simpegSource === 'api-live' ? data.simpegLiveInterval : undefined}/>
        </div>
    </section>;
}

function SettingsPage({data}: any) {
    return <ApplicationSettingsForm fcmStatus={data.fcmStatus} apnsStatus={data.apnsStatus} settings={data.applicationSettings} canEdit={data.canConfigureApplication} simpeg={<SimpegSourceSettings key={data.simpegSource} data={data}/>} mobileApi={<section className="panel"><div className="panel-heading"><div><h2>API mobile & biometrik</h2><p>Backend aplikasi Android / iOS</p></div><ShieldCheck size={23}/></div><div className="settings-content"><p>REST API <code>/api/v1</code> menggunakan token Sanctum dengan masa berlaku {data.applicationSettings.token_days} hari. Provider wajah: <strong>{data.face_configured?'dikonfigurasi':'belum diatur'}</strong>.</p><a href="/docs/openapi" className="secondary" target="_blank" rel="noreferrer"><FileText size={17}/>Buka OpenAPI</a></div></section>}/>;
}
