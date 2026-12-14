import React from 'react';
import { router, useForm } from '@inertiajs/react';
import { Plus, Search, ShieldCheck, Pencil, KeyRound } from 'lucide-react';
import { Badge, DataTable, Field, FormSpec, Pagination, dateTime, labels } from './components';
import { DateControl, SelectControl } from './controls';

type UserRow = {id: number; name: string; username: string | null; email: string; role: string; active: boolean; all_offices: boolean};
type Rows<T> = {data: T[]; total: number};
type Filters = {q?: string; from: string; to: string; audit_action?: string};

export function UserManagement({data, filters, open, auth}: {data: {rows: Rows<UserRow>}; filters: Filters; open: (form: FormSpec) => void; auth: {user: {id: number; role: string}}}) {
    const search = useForm({q: filters.q || ''});
    const isSuperAdmin = auth.user.role === 'super_admin';
    const roleField: Field = {
        name: 'role', label: 'Peran', type: 'select', required: true,
        options: (isSuperAdmin ? ['admin', 'admin_sdm'] : ['admin']).map(role => ({value: role, label: labels[role]})),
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
            initial: {name: user.name, username: user.username || '', email: user.email, ...(canEditRole ? {role: user.role} : {})},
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
    return <>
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
                    <td>{labels[user.role] || user.role}</td><td>{user.role === 'super_admin' || user.all_offices ? 'Seluruh kantor' : 'Kantor yang ditugaskan'}</td>
                    <td><Badge value={Boolean(user.active)}/></td>
                    <td><div className="flex flex-wrap items-center gap-2">{(auth.user.role === 'super_admin' || user.id === auth.user.id || user.role === 'admin') && <><button type="button" className="secondary" onClick={() => editUser(user)}><Pencil size={15}/>Edit</button><button type="button" className="secondary" onClick={() => changePassword(user)}><KeyRound size={15}/>Ubah password</button></>}{user.role === 'admin' && user.id !== auth.user.id && <button className="text-button" onClick={() => router.patch(`/admin/users/${user.id}/active`, {}, {preserveScroll: true})}>{user.active ? 'Nonaktifkan' : 'Aktifkan'}</button>}</div></td>
                </tr>)}
            </DataTable>
            <Pagination rows={data.rows}/>
        </section>
    </>;
}

type AuditRow = {id: number; action: string; subject: string; created_at: string; user_name: string | null};
export function AuditLogs({data, filters}: {data: {rows: Rows<AuditRow>; actions: string[]}; filters: Filters}) {
    const form = useForm({q: filters.q || '', from: filters.from, to: filters.to, audit_action: filters.audit_action || ''});
    return <>
        <form className="filter-bar" onSubmit={event => {event.preventDefault(); form.get('/admin/audit-logs', {preserveState: true});}}>
            <div className="filter-group">
                <label className="filter-field"><span>Pengguna / referensi</span><input placeholder="Cari pengguna atau referensi" value={form.data.q} onChange={event => form.setData('q', event.target.value)}/></label>
                <label className="filter-field"><span>Aktivitas</span><SelectControl label="Aktivitas audit" value={form.data.audit_action} onChange={value => form.setData('audit_action', value)} options={[{value: '', label: 'Semua aktivitas'}, ...data.actions.map(action => ({value: action, label: action}))]}/></label>
                <label className="filter-field"><span>Dari tanggal</span><DateControl label="Audit dari tanggal" value={form.data.from} onChange={value => form.setData('from', value)}/></label>
                <label className="filter-field"><span>Sampai tanggal</span><DateControl label="Audit sampai tanggal" value={form.data.to} min={form.data.from} onChange={value => form.setData('to', value)}/></label>
            </div>
            <button className="primary" disabled={form.processing}><Search size={17}/>Terapkan</button>
        </form>
        <section className="panel">
            <DataTable headers={['Waktu (WIB)', 'Pengguna', 'Aktivitas', 'Referensi']} empty={!data.rows.data.length} emptyTitle="Belum ada aktivitas" emptyDescription="Aktivitas admin pada periode terpilih akan muncul di sini.">
                {data.rows.data.map(row => <tr key={row.id}><td>{dateTime(row.created_at)}</td><td>{row.user_name || 'Sistem'}</td><td>{row.action}</td><td>{row.subject}</td></tr>)}
            </DataTable>
            <Pagination rows={data.rows}/>
        </section>
    </>;
}
