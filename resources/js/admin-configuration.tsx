import React from 'react';
import { useForm } from '@inertiajs/react';
import { SelectControl } from './controls';

export type AdminConfigurationData = {
    roles?: {id: number; name: string; base_role: string}[];
    adminSettings?: {menus: Record<string, string[]>; approvals: Record<string, string>} | null;
    menuOptions?: Record<string, string>;
    requestTypes?: Record<string, string>;
};

export default function AdminConfiguration({data, tab, canEdit}: {data: AdminConfigurationData; tab: 'menus' | 'approvals'; canEdit: boolean}) {
    const menuOptions = data.menuOptions ?? {};
    const roles = [{value: 'admin_sdm', label: 'Admin SDM'}, {value: 'admin', label: 'Admin pemantau'}, ...(data.roles ?? []).map(role => ({value: `custom:${role.id}`, label: role.name}))];
    const form = useForm({section: tab, role: 'admin_sdm', menus: data.adminSettings?.menus.admin_sdm ?? Object.keys(menuOptions), approvals: data.adminSettings?.approvals ?? {}});
    if (!canEdit) return <div className="info-line">Pengaturan ini hanya dapat diubah oleh Super Admin.</div>;
    return <section className="panel"><form className="p-5" onSubmit={event => {event.preventDefault(); form.put('/admin/user-settings', {preserveScroll: true});}}>
        <h2>{tab === 'menus' ? 'Settingan Menu' : 'Alur Approval'}</h2>
        <p className="muted mb-5">{tab === 'menus' ? 'Pilih menu yang tampil untuk setiap role. Hak akses tetap mengikuti profil role dan cakupan kantor. Dashboard selalu tampil.' : 'Semua pengajuan memerlukan persetujuan. Default: Admin SDM aktif. Perubahan berlaku untuk pengajuan baru; pengajuan sebelumnya tetap pada approver yang sudah ditugaskan.'}</p>
        {tab === 'menus' ? <>
            <label className="block mb-5 max-w-sm">Role<SelectControl label="Role" value={form.data.role} options={roles} onChange={value => {form.setData({...form.data, role: String(value), menus: data.adminSettings?.menus[String(value)] ?? Object.keys(menuOptions)});}}/></label>
            <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 mb-5">{Object.entries(menuOptions).map(([key, label]) => <label key={key} className="checkbox-field"><input type="checkbox" disabled={key === 'dashboard'} checked={key === 'dashboard' || form.data.menus.includes(key)} onChange={event => form.setData('menus', event.target.checked ? [...form.data.menus, key] : form.data.menus.filter(menu => menu !== key))}/>{label}</label>)}</div>
        </> : <>
            <div className="info-line mb-5">Jika approver role tujuan tidak tersedia dalam cakupan kantor, pengajuan diteruskan ke Admin SDM aktif, lalu Super Admin aktif.</div>
            <div className="grid gap-5 sm:grid-cols-2 mb-5">{Object.entries(data.requestTypes ?? {}).map(([type, label]) => <label className="block" key={type}>{label}<SelectControl label={label} value={form.data.approvals[type] ?? 'admin_sdm'} options={roles.filter(role => role.value !== 'admin')} onChange={value => form.setData('approvals', {...form.data.approvals, [type]: String(value)})}/></label>)}</div>
        </>}
        {Object.entries(form.errors).map(([key, error]) => <p key={key} className="text-red-600" role="alert">{error}</p>)}
        <button type="submit" className="primary" disabled={form.processing}>{form.processing ? 'Menyimpan...' : 'Simpan pengaturan'}</button>
    </form></section>;
}
