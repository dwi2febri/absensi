import React from 'react';
import { router, useForm } from '@inertiajs/react';
import { Plus, Search, ShieldCheck, Pencil, KeyRound } from 'lucide-react';
import { Badge, DataTable, Field, FormSpec, Pagination, dateTime, labels } from './components';
import { DateControl, SelectControl } from './controls';
import AdminConfiguration, { type AdminConfigurationData } from './admin-configuration';

type UserRow = {id: number; name: string; username: string | null; email: string; role: string; admin_role_id: number | null; active: boolean; all_offices: boolean};
type Rows<T> = {data: T[]; total: number};
type Filters = {q?: string; from: string; to: string; audit_action?: string; users_tab?: 'roles' | 'users' | 'menus' | 'approvals'};

export function UserManagement({data, filters, open, auth}: {data: {rows: Rows<UserRow>} & AdminConfigurationData; filters: Filters; open: (form: FormSpec) => void; auth: {user: {id: number; role: string}}}) {
    const search = useForm({q: filters.q || ''});
    const roles = Array.isArray(data.roles) ? data.roles : [];
    const isSuperAdmin = auth.user.role === 'super_admin';
    const roleField: Field = {
        name: 'role', label: 'Peran', type: 'select', required: true,
        options: [...(isSuperAdmin ? ['admin', 'admin_sdm'] : ['admin']).map(role => ({value: role, label: labels[role]})), ...roles.filter(role => isSuperAdmin || role.base_role === 'admin').map(role => ({value: `custom:${role.id}`, label: role.name}))],
    };
    const addUser = () => {
        const fields: Field[] = [
            {name: 'name', label: 'Nama lengkap', required: true},
            {name: 'username', label: 'Username', required: true},
            {name: 'email', label: 'Email', type: 'email', required: true},
            roleField,
            {name: 'password', label: 'Kata sandi (minimal 12 karakter)', type: 'password', min: 12, required: true},
            {name: 'password_confirmation', label: 'Konfirmasi kata sandi', type: 'password', required: true},
        ];
        open({title: 'Tambah admin', description: 'Cakupan kantor akun baru mengikuti akun pembuatnya.', url: '/admin/users', initial: {name: '', username: '', email: '', password: '', password_confirmation: '', role: 'admin'}, fields});
    };
    const editUser = (user: UserRow) => {
        const canEditRole = isSuperAdmin && user.role !== 'super_admin';
        const fields: Field[] = [
            {name: 'name', label: 'Nama lengkap', required: true},
            {name: 'username', label: 'Username', required: true},
            {name: 'email', label: 'Email', type: 'email', required: true},
        ];
        if (canEditRole) fields.push(roleField);
        open({
            title: 'Edit pengguna',
            description: canEditRole ? 'Perbarui identitas dan peran akun admin.' : `Peran akun ${labels[user.role] || user.role}.`,
            method: 'put', url: `/admin/users/${user.id}`,
            initial: {name: user.name, username: user.username || '', email: user.email, ...(canEditRole ? {role: user.admin_role_id ? `custom:${user.admin_role_id}` : user.role} : {})},
            fields, submitLabel: 'Simpan perubahan',
        });
    };
    const changePassword = (user: UserRow) => open({
        title: 'Ubah password', description: `Ganti password ${user.name}. Sesi login lainnya akan diakhiri.`, method: 'put', url: `/admin/users/${user.id}/password`,
        initial: {current_password: '', password: '', password_confirmation: ''},
        fields: [
            ...(user.id === auth.user.id ? [{name: 'current_password', label: 'Password saat ini', type: 'password', required: true}] : []),
            {name: 'password', label: 'Password baru (minimal 12 karakter)', type: 'password', required: true},
            {name: 'password_confirmation', label: 'Konfirmasi password baru', type: 'password', required: true},
        ], submitLabel: 'Simpan password',
    });
    const tabs = <div className="segmented mb-5" role="group" aria-label="Manajemen akun dan role">
        <button type="button" className={filters.users_tab==='roles'?'selected':''} onClick={()=>router.get('/admin/users',{users_tab:'roles'},{preserveScroll:true})}>Role</button>
        <button type="button" className={!filters.users_tab || filters.users_tab==='users'?'selected':''} onClick={()=>router.get('/admin/users',{users_tab:'users'},{preserveScroll:true})}>Manajemen User</button>
        <button type="button" className={filters.users_tab==='menus'?'selected':''} onClick={()=>router.get('/admin/users',{users_tab:'menus'},{preserveScroll:true})}>Settingan Menu</button>
        <button type="button" className={filters.users_tab==='approvals'?'selected':''} onClick={()=>router.get('/admin/users',{users_tab:'approvals'},{preserveScroll:true})}>Alur Approval</button>
    </div>;
    if (filters.users_tab === 'menus' || filters.users_tab === 'approvals') return <>{tabs}<AdminConfiguration key={filters.users_tab} data={data} tab={filters.users_tab} canEdit={isSuperAdmin}/></>;
    if (filters.users_tab === 'roles') return <>{tabs}
        <div className="section-toolbar"><p className="muted">Kelola role untuk akun web admin. Role baru mengikuti profil akses yang dipilih.</p>
            {isSuperAdmin && <button type="button" className="primary" onClick={()=>open({title:'Tambah role',url:'/admin/roles',initial:{name:'',base_role:'admin'},submitLabel:'Simpan role',fields:[
                {name:'name',label:'Nama role',required:true},
                {name:'base_role',label:'Profil akses',type:'select',required:true,options:[{value:'admin',label:'Admin pemantau'},{value:'admin_sdm',label:'Admin SDM'}]},
            ]})}><Plus size={17}/>Tambah role</button>}
        </div>
        <section className="panel"><DataTable headers={['Nama role','Profil akses','Jenis']} empty={false}>
            {['super_admin','admin_sdm','admin'].map(role=><tr key={role}><td><strong>{labels[role]||role}</strong></td><td>{role==='super_admin'?'Seluruh pengelolaan sistem':role==='admin_sdm'?'Pengelolaan data dan pengajuan':'Baca dashboard dan laporan'}</td><td>Bawaan sistem</td></tr>)}
            {roles.map(role=><tr key={role.id}><td><strong>{role.name}</strong></td><td>{labels[role.base_role]||role.base_role}</td><td>Role tambahan</td></tr>)}
        </DataTable></section>
    </>;
    return <>{tabs}
        {isSuperAdmin && <div className="info-line mb-4 flex flex-wrap justify-between gap-3"><span>Akun kantor: kc001–kc028 dan kw001–kw004. Akun yang sudah ada dilewati.</span><button className="secondary" type="button" onClick={()=>open({title:'Buat akun kantor',description:'Buat akun 28 kantor cabang dan 4 kantor wilayah yang aktif, dengan password awal bkkjtg123 dan cakupan kantor masing-masing.',url:'/admin/office-admins',fields:[],submitLabel:'Buat akun kantor'})}><Plus size={16}/>Buat akun kantor</button></div>}
        <div className="section-toolbar">
            <form className="filter-group" onSubmit={event => {event.preventDefault(); search.get('/admin/users', {preserveState: true});}}>
                <input aria-label="Cari pengguna" placeholder="Cari nama, username, atau email" value={search.data.q} onChange={event => search.setData('q', event.target.value)}/>
                <button className="secondary" disabled={search.processing}><Search size={17}/>Cari</button>
            </form>
            <button className="primary" onClick={addUser}><Plus size={17}/>Tambah admin</button>
        </div>
        <div className="info-line"><ShieldCheck size={17}/>Admin pemantau dapat membaca dashboard dan laporan. Pengelolaan data dilakukan Admin SDM dan Super Admin.</div>
        <section className="panel">
            <DataTable headers={['Pengguna', 'Username', 'Email', 'Peran', 'Cakupan', 'Status', 'Tindakan']} empty={!data.rows.data.length}>
                {data.rows.data.map(user => <tr key={user.id}>
                    <td><strong>{user.name}</strong></td><td>{user.username || '—'}</td><td>{user.email}</td>
                    <td>{roles.find(role => role.id === user.admin_role_id)?.name || labels[user.role] || user.role}</td><td>{user.role === 'super_admin' || user.all_offices ? 'Seluruh kantor' : 'Kantor yang ditugaskan'}</td>
                    <td><Badge value={Boolean(user.active)}/></td>
                    <td><div className="flex flex-wrap items-center gap-2">{(auth.user.role === 'super_admin' || user.id === auth.user.id || user.role === 'admin') && <><button type="button" className="secondary" onClick={() => editUser(user)}><Pencil size={15}/>Edit</button><button type="button" className="secondary" onClick={() => changePassword(user)}><KeyRound size={15}/>Ubah password</button></>}{user.role === 'admin' && user.id !== auth.user.id && <button className="text-button" onClick={() => router.patch(`/admin/users/${user.id}/active`, {}, {preserveScroll: true})}>{user.active ? 'Nonaktifkan' : 'Aktifkan'}</button>}</div></td>
                </tr>)}
            </DataTable>
            <Pagination rows={data.rows}/>
        </section>
    </>;
}

type FailedAccessDetails = {
    code: string;
    attendance_action?: 'check-in' | 'check-out';
    device_name?: string | null;
    platform?: string | null;
    browser?: string | null;
    latitude?: number | null;
    longitude?: number | null;
    accuracy_m?: number | null;
};
type AuditRow = {id: number; action: string; subject: string; created_at: string; user_name: string | null; changes?: FailedAccessDetails};
const failureSources: Record<string, string> = {
    'auth.login_failed': 'Login akun',
    'attendance.location_device_failed': 'Kegagalan di perangkat',
    'attendance.location_server_failed': 'Validasi lokasi di server',
    'attendance.failed': 'Absensi ditolak server',
};
const failureReasons: Record<string, string> = {
    INVALID_CREDENTIALS: 'Akun atau kata sandi tidak sesuai, atau akun nonaktif',
    SSO_UNAVAILABLE: 'Layanan SSO tidak tersedia',
    SSO_RATE_LIMITED: 'Batas percobaan login SSO tercapai',
    EMPLOYEE_INACTIVE: 'Akun belum terhubung ke pegawai aktif',
    EMPLOYEE_WEB_LOGIN: 'Akun pegawai harus masuk lewat aplikasi pegawai',
    LOCATION_INPUT_INVALID: 'Data lokasi tidak lengkap atau tidak valid',
    GPS_TIMEOUT: 'GPS belum mendapat posisi terbaru dalam batas waktu',
    GPS_UNAVAILABLE: 'Posisi GPS tidak tersedia',
    GPS_INACCURATE: 'Posisi GPS kurang akurat atau akurasinya tidak valid',
    GPS_MOCKED: 'Lokasi simulasi terdeteksi',
    LOCATION_EXPIRED: 'Posisi GPS kedaluwarsa atau waktu perangkat tidak valid',
    LOCATION_PERMISSION_DENIED: 'Izin lokasi ditolak',
    LOCATION_DISABLED: 'Layanan lokasi perangkat mati',
    LOCATION_INSECURE: 'Browser memerlukan HTTPS untuk membaca lokasi',
    LOCATION_NOT_ALLOWED: 'Lokasi tidak diizinkan untuk absensi ini',
    OUTSIDE_RADIUS: 'Posisi berada di luar radius absensi',
    LOGIN_INPUT_INVALID: 'Data login tidak lengkap atau tidak valid',
    LOGIN_DENIED: 'Akses akun atau perangkat ditolak',
    ATTENDANCE_INPUT_INVALID: 'Data absensi tidak lengkap atau tidak valid',
    ATTENDANCE_DENIED: 'Akses absensi ditolak',
    CHALLENGE_DENIED: 'Persiapan absensi ditolak server',
    CHALLENGE_EXPIRED: 'Konfirmasi absensi kedaluwarsa atau tidak cocok',
    DEVICE_NOT_ALLOWED: 'Perangkat tidak terdaftar atau aksesnya dicabut',
    FACE_ENROLLMENT_REQUIRED: 'Wajah belum terdaftar',
    FACE_CAPTURE_FAILED: 'Pengambilan atau verifikasi wajah di perangkat gagal',
    FACE_MISMATCH: 'Wajah tidak cocok',
    LIVENESS_FAILED: 'Verifikasi keaktifan wajah gagal',
    FACE_PROVIDER_UNAVAILABLE: 'Layanan verifikasi wajah tidak tersedia',
    FACE_QUALITY_FAILED: 'Kualitas foto wajah belum memenuhi syarat',
    FACE_REFERENCE_INVALID: 'Foto referensi wajah perlu diperiksa',
    FACE_PHOTO_INVALID: 'Foto wajah tidak dapat dibaca',
    SCHEDULE_NOT_FOUND: 'Jadwal kerja belum tersedia',
    PREVIOUS_SHIFT_OPEN: 'Shift sebelumnya belum ditutup',
    PREVIOUS_SHIFT_EXPIRED: 'Batas waktu Clock Out shift sebelumnya sudah lewat',
    PREVIOUS_SHIFT_OVERNIGHT_DISABLED: 'Clock Out lintas hari tidak aktif untuk shift sebelumnya',
    IDEMPOTENCY_KEY_REQUIRED: 'Identitas permintaan absensi tidak lengkap',
    IDEMPOTENCY_CONFLICT: 'Permintaan sebelumnya memakai identitas yang sama',
    SESSION_INVALID: 'Sesi berakhir atau tidak valid',
    RATE_LIMITED: 'Batas percobaan tercapai',
    SERVER_ERROR: 'Server gagal memproses permintaan',
};
export function AuditLogs({data, filters}: {data: {tab: 'activity' | 'failed'; rows: Rows<AuditRow>; actions: string[]}; filters: Filters}) {
    const failed = data.tab === 'failed';
    const form = useForm({q: filters.q || '', from: filters.from, to: filters.to, audit_action: filters.audit_action || '', audit_tab: failed ? 'failed' : 'activity'});
    const auditUrl = '/admin/audit-logs';
    const period = new URLSearchParams({from: filters.from, to: filters.to});
    if (filters.q) period.set('q', filters.q);

    return <>
        <nav className="section-toolbar" aria-label="Tampilan audit">
            <div className="flex flex-wrap gap-2">
                <a className={failed ? 'secondary' : 'primary'} href={`${auditUrl}?${period}`} aria-current={!failed ? 'page' : undefined}>Audit Logs</a>
                <a className={failed ? 'primary' : 'secondary'} href={`${auditUrl}?audit_tab=failed&${period}`} aria-current={failed ? 'page' : undefined}>Gagal</a>
            </div>
        </nav>
        <form className="filter-bar" onSubmit={event => {event.preventDefault(); form.get(auditUrl, {preserveState: true});}}>
            <div className="filter-group">
                <label className="filter-field"><span>Pengguna / referensi</span><input placeholder="Cari pengguna atau referensi" value={form.data.q} onChange={event => form.setData('q', event.target.value)}/></label>
                <label className="filter-field"><span>{failed ? 'Jenis kegagalan' : 'Aktivitas'}</span><SelectControl label={failed ? 'Jenis kegagalan' : 'Aktivitas audit'} value={form.data.audit_action} onChange={value => form.setData('audit_action', value)} options={[{value: '', label: failed ? 'Semua kegagalan' : 'Semua aktivitas'}, ...data.actions.map(action => ({value: action, label: failureSources[action] || action}))]}/></label>
                <label className="filter-field"><span>Dari tanggal</span><DateControl label="Audit dari tanggal" value={form.data.from} onChange={value => form.setData('from', value)}/></label>
                <label className="filter-field"><span>Sampai tanggal</span><DateControl label="Audit sampai tanggal" value={form.data.to} min={form.data.from} onChange={value => form.setData('to', value)}/></label>
            </div>
            <button className="primary" disabled={form.processing}><Search size={17}/>Terapkan</button>
        </form>
        <section className="panel">
            {failed ? <DataTable headers={['Waktu (WIB)', 'Pengguna / NIP', 'Tindakan', 'Sumber dan alasan', 'Koordinat', 'Perangkat']} empty={!data.rows.data.length} emptyTitle="Belum ada kegagalan tercatat" emptyDescription="Percobaan login dan absensi yang gagal pada periode terpilih akan muncul di sini.">
                {data.rows.data.map(row => {
                    const details = row.changes;
                    const isLogin = row.action === 'auth.login_failed';
                    const coordinates = details?.latitude != null && details.longitude != null
                        ? `${details.latitude.toFixed(6)}, ${details.longitude.toFixed(6)}`
                        : details?.latitude != null ? `Lintang ${details.latitude.toFixed(6)}`
                        : details?.longitude != null ? `Bujur ${details.longitude.toFixed(6)}`
                        : isLogin ? '—' : 'Tidak tersedia';
                    const device = details?.device_name || details?.platform || 'Tidak diketahui';

                    return <tr key={row.id}>
                        <td className="whitespace-nowrap">{dateTime(row.created_at)}</td>
                        <td><strong>{row.user_name || 'Akun tidak dikenali'}</strong>{row.subject && <small className="cell-sub">{row.subject}</small>}</td>
                        <td>{isLogin ? 'Login' : details?.attendance_action === 'check-out' ? 'Clock Out' : 'Clock In'}</td>
                        <td><strong>{row.action === 'attendance.location_device_failed' ? (details?.code.startsWith('FACE_') ? 'Verifikasi wajah di perangkat' : 'Lokasi di perangkat') : failureSources[row.action]}</strong><small className="cell-sub">{details && (failureReasons[details.code] || details.code)}</small></td>
                        <td className="whitespace-nowrap">{coordinates}{details?.accuracy_m != null && <small className="cell-sub">Akurasi ±{details.accuracy_m.toFixed(1)} m</small>}</td>
                        <td title={details?.browser || undefined}>{device}{details?.device_name && details.platform && <small className="cell-sub">{details.platform}</small>}</td>
                    </tr>;
                })}
            </DataTable> : <DataTable headers={['Waktu (WIB)', 'Pengguna', 'Aktivitas', 'Referensi']} empty={!data.rows.data.length} emptyTitle="Belum ada aktivitas" emptyDescription="Aktivitas admin pada periode terpilih akan muncul di sini.">
                {data.rows.data.map(row => <tr key={row.id}><td>{dateTime(row.created_at)}</td><td>{row.user_name || 'Sistem'}</td><td>{row.action}</td><td>{row.subject}</td></tr>)}
            </DataTable>}
            <Pagination rows={data.rows}/>
        </section>
    </>;
}
