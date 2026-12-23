import React from 'react';
import { useForm } from '@inertiajs/react';
import { Badge, DataTable } from './components';
import { ChevronsRight } from 'lucide-react';

export type AdminConfigurationData = {
    roles?: {id: number; name: string; base_role: string}[];
    adminSettings?: {menus: Record<string, string[]>; approvals: Record<string, string>} | null;
    menuOptions?: Record<string, string>;
    requestTypes?: Record<string, string>;
};

export default function AdminConfiguration({data, tab, canEdit}: {data: AdminConfigurationData; tab: 'menus' | 'approvals'; canEdit: boolean}) {
    const menuOptions = data.menuOptions ?? {};
    const roles = [{value: 'super_admin', label: 'Super Admin'}, {value: 'admin_sdm', label: 'Admin SDM'}, {value: 'admin', label: 'Admin pemantau'}, ...(data.roles ?? []).map(role => ({value: `custom:${role.id}`, label: role.name}))];
    const form = useForm({section: 'menus', menu_matrix: Object.fromEntries(roles.filter(role => role.value !== 'super_admin').map(role => [role.value, data.adminSettings?.menus[role.value] ?? Object.keys(menuOptions)])) as Record<string, string[]>});
    if (!canEdit) return <div className="info-line">Pengaturan ini hanya dapat diubah oleh Super Admin.</div>;
    if (tab === 'approvals') return <section className="panel">
        <div className="panel-heading"><div><h2>Alur Approval</h2><p className="muted">Berlaku untuk semua jenis pengajuan. Saat ini semua pengajuan langsung ke Admin SDM aktif.</p></div></div>
        <DataTable headers={['No', 'Pengaju', 'Flow Approval', 'Status']}>
            {[
                {name: 'Semua pegawai (default)', steps: ['Admin SDM'], active: true},
                {name: 'Kepala Cabang', steps: ['Admin Kantor Wilayah', 'Admin SDM'], active: false},
                {name: 'Staf KC / kantor kas', steps: ['Admin Kantor Cabang', 'Admin SDM'], active: false},
            ].map((flow, index) => <tr key={flow.name}>
                <td>{index + 1}</td><td>{flow.name}</td>
                <td><ol className="flex min-w-max items-center justify-center gap-2" aria-label={`Alur persetujuan ${flow.name}`}>
                    {flow.steps.map((step, stepIndex) => <li key={step} className="flex items-center gap-2">
                        {stepIndex > 0 && <ChevronsRight size={20} className="shrink-0 text-slate-400" aria-hidden="true"/>}
                        <span className="rounded-md bg-blue-50 px-3 py-1 text-xs font-medium text-blue-600">{step}</span>
                    </li>)}
                </ol></td>
                <td><Badge value={flow.active}/></td>
            </tr>)}
        </DataTable>
        <p className="muted p-5">Alur bertingkat belum diaktifkan. Pengajuan yang sudah masuk tetap mengikuti approver yang ditugaskan sebelumnya.</p>
    </section>;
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
