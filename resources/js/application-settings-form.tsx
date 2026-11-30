import React from 'react';
import { SelectControl } from './controls';
import { useForm } from '@inertiajs/react';
import { Clock3, Palette, Save, PanelLeft } from 'lucide-react';
import { colorFill, foreground, type Appearance } from './application-theme';

type Settings = Appearance & {token_days: number};
export default function ApplicationSettingsForm({settings, canEdit}: {settings: Settings; canEdit: boolean}) {
    const form = useForm<Settings>(settings);
    const errors = form.errors as Record<string, string>;
    function palette(field: 'theme_colors' | 'login_colors', title: string, description: string, Icon: typeof Palette) {
        const colors = form.data[field];
        return <section className="panel appearance-panel"><div className="panel-heading"><div><h2><Icon size={20}/>{title}</h2><p>{description}</p></div></div><div className="settings-content">
            <label className="settings-label">Jumlah warna<SelectControl label={`${title} - jumlah warna`} disabled={!canEdit} value={colors.length} onChange={value => {const count = Number(value); const defaults = field === 'theme_colors' ? ['#087D81', '#2855A6', '#7564AD'] : ['#DFEDF7', '#E4F2ED', '#F3F3DF']; form.setData(field, Array.from({length: count}, (_, index) => colors[index] || defaults[index]));}} options={[1, 2, 3].map(count => ({value: count, label: `${count} warna - ${count > 1 ? 'gradasi' : 'solid'}`}))}/></label>
            <div className="settings-colors">{colors.map((color, index) => <label className="settings-label" key={index}>Warna {index + 1}<div className="settings-color-input"><input type="color" aria-label={`${title} warna ${index + 1}`} disabled={!canEdit} value={/^#[0-9a-f]{6}$/i.test(color) ? color : '#087D81'} onChange={event => form.setData(field, colors.map((value, item) => item === index ? event.target.value.toUpperCase() : value))}/><input aria-label={`Kode ${title} warna ${index + 1}`} disabled={!canEdit} value={color} maxLength={7} onChange={event => form.setData(field, colors.map((value, item) => item === index ? event.target.value : value))}/></div>{errors[`${field}.${index}`] && <small className="error">{errors[`${field}.${index}`]}</small>}</label>)}</div>
            {errors[field] && <p className="error">{errors[field]}</p>}
            <div className={`settings-theme-preview ${field === 'login_colors' ? 'login-preview' : ''}`} style={{background: colorFill(colors), color: foreground(colors)}}><span>Pratinjau</span><strong>{field === 'login_colors' ? 'Kehadiran tercatat. Layanan tetap dekat.' : 'Ruang Hadir'}</strong><small>{field === 'login_colors' ? 'Panel kiri halaman login' : 'Warna utama tombol dan aksen dashboard'}</small></div>
        </div></section>;
    }
    return <form className="application-settings" onSubmit={event => {event.preventDefault(); form.put('/admin/settings/application', {preserveScroll: true});}}>
        <section className="panel"><div className="panel-heading"><div><h2><Clock3 size={20}/>Sesi login aplikasi</h2><p>Masa berlaku login Android dan iOS</p></div></div><div className="settings-content session-setting"><label className="settings-label">Masa berlaku (hari)<input type="number" min={1} max={3650} required disabled={!canEdit} value={form.data.token_days} onChange={event => form.setData('token_days', event.target.valueAsNumber || 0)}/>{errors.token_days && <small className="error">{errors.token_days}</small>}</label><p>Dihitung sejak pegawai login. Perubahan berlaku untuk sesi aktif dan login berikutnya. Setelah masa berlaku berakhir, pegawai masuk kembali dengan akun mereka.</p></div></section>
        <div className="two-col">{palette('theme_colors', 'Tema aplikasi web', 'Pilih warna utama dashboard, satu hingga tiga warna.', Palette)}{palette('login_colors', 'Panel kiri halaman login', 'Atur latar panel ilustrasi secara terpisah.', PanelLeft)}</div>
        <div className="settings-save">{!canEdit && <p>Pengaturan global dikelola administrator dengan akses seluruh kantor.</p>}<button type="submit" className="primary" disabled={!canEdit || form.processing}><Save size={17}/>{form.processing ? 'Menyimpan...' : 'Simpan pengaturan'}</button></div>
    </form>;
}
