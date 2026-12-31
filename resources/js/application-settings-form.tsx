import ApnsStatusPanel, {type ApnsStatus} from './apns-status-panel';
import FcmStatusPanel, {type FcmStatus} from './fcm-status-panel';
import HomeBannerSettings, {type BannerSettings} from './home-banner-settings';
import React, { useState, type ReactNode } from 'react';
import { SelectControl } from './controls';
import { useForm } from '@inertiajs/react';
import { Clock3, Palette, Save, PanelLeft, RotateCcw, LayoutDashboard, Headset, Plus, Trash2 } from 'lucide-react';
import { colorFill, defaultAppearance, foreground, type Appearance } from './application-theme';

type SupportContact = {name: string; phone: string};
type Settings = Appearance & {profile_illustration_enabled: boolean; internal_api_new_days: number; token_days: number; attendance_cutoff_day: number; support_contacts: SupportContact[]; home_banners?: BannerSettings};
function ApkPasswordSettings() {
    const form = useForm({password: ''});
    return <section className="panel">
        <div className="panel-heading"><div><h2>Kata sandi unduhan APK</h2><p>Atur akses untuk halaman katalog SEMAR.</p></div><a className="secondary" href="/apk">Buka katalog</a></div>
        <form className="settings-content flex flex-wrap items-end gap-4" onSubmit={event => {
            event.preventDefault();
            form.put('/admin/settings/apk-password', {preserveScroll: true, onSuccess: () => form.reset()});
        }}>
            <label className="settings-label w-full max-w-sm">
                Kata sandi baru
                <input type="password" required minLength={7} maxLength={72} autoComplete="new-password" value={form.data.password} onChange={event => form.setData('password', event.target.value)}/>
                {form.errors.password && <small className="field-error">{form.errors.password}</small>}
            </label>
            <button className="primary" disabled={form.processing}><Save size={17}/>Simpan kata sandi APK</button>
        </form>
    </section>;
}

type SettingsTab = 'banners' | 'profile-art' | 'session' | 'api-docs' | 'cutoff' | 'appearance' | 'support' | 'apk' | 'simpeg' | 'api' | 'apns' | 'fcm';

export default function ApplicationSettingsForm({settings, canEdit, simpeg, mobileApi, apnsStatus, fcmStatus}: {fcmStatus?: FcmStatus | null; apnsStatus?: ApnsStatus | null; settings: Settings; canEdit: boolean; simpeg: ReactNode; mobileApi: ReactNode}) {
    const [activeTab, setActiveTab] = useState<SettingsTab>(settings.home_banners ? 'banners' : 'session');
    const tabs: {id: SettingsTab; label: string}[] = [
        ...(settings.home_banners ? [{id: 'banners' as const, label: 'Banner beranda PWA'}] : []),
        {id: 'profile-art', label: 'Ilustrasi profil'},
        {id: 'session', label: 'Sesi login aplikasi'},
        {id: 'cutoff', label: 'Cutoff absensi'},
        {id: 'appearance', label: 'Tampilan'},
        {id: 'support', label: 'Call center WhatsApp'},
        ...(canEdit ? [{id: 'apk' as const, label: 'Kata sandi APK'}] : []),
        {id: 'simpeg', label: 'Integrasi SIMPEG'},
        {id: 'api', label: 'API mobile & biometrik'},
        ...(apnsStatus ? [{id: 'apns' as const, label: 'Notifikasi iOS / APNs'}] : []),
        ...(fcmStatus ? [{id: 'fcm' as const, label: 'Notifikasi Android / FCM'}] : []),
        {id: 'api-docs', label: 'Dokumentasi API'},
    ];
    const isApplicationTab = ['session', 'cutoff', 'appearance', 'support', 'api-docs', 'profile-art'].includes(activeTab);
    function panelProps(id: SettingsTab) {
        return {id: `settings-panel-${id}`, role: 'tabpanel', 'aria-labelledby': `settings-tab-${id}`, tabIndex: 0, style: {display: activeTab === id ? 'contents' : 'none'}};
    }
    function selectErrorTab(errors: Record<string, string>) {
        const field = Object.keys(errors)[0] ?? '';
        setActiveTab(field === 'profile_illustration_enabled' ? 'profile-art' : field === 'internal_api_new_days' ? 'api-docs' : field === 'token_days' ? 'session' : field === 'attendance_cutoff_day' ? 'cutoff' : field.startsWith('support_contacts') ? 'support' : 'appearance');
    }
    const form = useForm<Settings>({...defaultAppearance, ...settings, profile_illustration_enabled: settings.profile_illustration_enabled ?? true, internal_api_new_days: settings.internal_api_new_days ?? 14, sidebar_icon_color: settings.sidebar_icon_color ?? null, support_contacts: settings.support_contacts ?? []});
    const [resetNotice, setResetNotice] = useState(false);
    const errors = form.errors as Record<string, string>;
    function updateContact(index: number, field: keyof SupportContact, value: string) {
        form.setData('support_contacts', form.data.support_contacts.map((contact, item) => item === index ? {...contact, [field]: value} : contact));
    }
    function palette(field: 'theme_colors' | 'login_colors' | 'sidebar_colors', title: string, description: string, Icon: typeof Palette) {
        const colors = form.data[field];
        const setColors = (colors: string[]) => {setResetNotice(false); form.setData(field, colors);};
        return <section className="panel appearance-panel"><div className="panel-heading"><div><h2><Icon size={20}/>{title}</h2><p>{description}</p></div><button type="button" className="text-button appearance-reset" aria-label={`Reset ${title} ke default`} disabled={!canEdit || form.processing} onClick={()=>{form.setData(field, [...defaultAppearance[field]]); form.clearErrors(); setResetNotice(true);}}><RotateCcw size={15}/>Default</button></div><div className="settings-content">
            <label className="settings-label">Jumlah warna<SelectControl label={`${title} - jumlah warna`} disabled={!canEdit} value={colors.length} onChange={value => {const count = Number(value); const defaults = field === 'theme_colors' ? ['#087D81', '#2855A6', '#7564AD'] : field === 'sidebar_colors' ? ['#FFFFFF', '#E3EDF8', '#2855A6'] : ['#DFEDF7', '#E4F2ED', '#F3F3DF']; setColors(Array.from({length: count}, (_, index) => colors[index] || defaults[index]));}} options={[1, 2, 3].map(count => ({value: count, label: `${count} warna - ${count > 1 ? 'gradasi' : 'solid'}`}))}/></label>
            <div className="settings-colors">{colors.map((color, index) => <label className="settings-label" key={index}>Warna {index + 1}<div className="settings-color-input"><input type="color" aria-label={`${title} warna ${index + 1}`} disabled={!canEdit} value={/^#[0-9a-f]{6}$/i.test(color) ? color : '#087D81'} onChange={event => setColors(colors.map((value, item) => item === index ? event.target.value.toUpperCase() : value))}/><input aria-label={`Kode ${title} warna ${index + 1}`} disabled={!canEdit} value={color} maxLength={7} onChange={event => setColors(colors.map((value, item) => item === index ? event.target.value : value))}/></div>{errors[`${field}.${index}`] && <small className="error">{errors[`${field}.${index}`]}</small>}</label>)}</div>
            {errors[field] && <p className="error">{errors[field]}</p>}
            <div className={`settings-theme-preview ${field === 'sidebar_colors' ? 'sidebar-preview' : field === 'login_colors' ? 'login-preview' : ''}`} style={{background: colorFill(colors), color: foreground(colors)}}><span>Pratinjau</span><strong>{field === 'login_colors' ? 'Kehadiran tercatat. Layanan tetap dekat.' : field === 'sidebar_colors' ? 'Menu administrasi' : 'SEMAR'}</strong><small>{field === 'login_colors' ? 'Panel kiri halaman login' : field === 'sidebar_colors' ? 'Latar menu sidebar' : 'Warna utama tombol dan aksen dashboard'}</small>{field === 'sidebar_colors' && <div className="sidebar-preview-menu"><span><LayoutDashboard size={16}/>Dashboard</span><span><PanelLeft size={16}/>Pegawai</span></div>}</div>
        </div></section>;
    }
    return <>
        <div className="tabs flex-wrap gap-x-1 gap-y-0" role="tablist" aria-label="Kategori pengaturan" onKeyDown={event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) {return;}
            event.preventDefault();
            const index = tabs.findIndex(tab => `settings-tab-${tab.id}` === (event.target as HTMLElement).closest('[role="tab"]')?.id);
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
            setActiveTab(tabs[next].id);
            document.getElementById(`settings-tab-${tabs[next].id}`)?.focus();
        }}>{tabs.map(tab => <button key={tab.id} id={`settings-tab-${tab.id}`} type="button" role="tab" aria-selected={activeTab === tab.id} aria-controls={`settings-panel-${tab.id}`} tabIndex={activeTab === tab.id ? 0 : -1} className={activeTab === tab.id ? 'active' : ''} onClick={() => setActiveTab(tab.id)}>{tab.label}</button>)}</div>
        <div {...panelProps('apk')}>{canEdit && <ApkPasswordSettings/>}</div>
        <div {...panelProps('banners')}>{settings.home_banners && <HomeBannerSettings settings={settings.home_banners} canEdit={canEdit}/>}</div>
        <form className="application-settings" style={{display: isApplicationTab ? 'grid' : 'none'}} onSubmit={event => {event.preventDefault(); form.put('/admin/settings/application', {preserveScroll: true, onSuccess: () => setResetNotice(false), onError: selectErrorTab});}}>
        <fieldset {...panelProps('session')} disabled={activeTab !== 'session'}>
        <section className="panel"><div className="panel-heading"><div><h2><Clock3 size={20}/>Sesi login aplikasi</h2><p>Masa berlaku login Android dan iOS</p></div></div><div className="settings-content session-setting"><label className="settings-label">Masa berlaku (hari)<input type="number" min={1} max={3650} required disabled={!canEdit} value={form.data.token_days} onChange={event => form.setData('token_days', event.target.valueAsNumber || 0)}/>{errors.token_days && <small className="error">{errors.token_days}</small>}</label><p>Dihitung sejak pegawai login. Perubahan berlaku untuk sesi aktif dan login berikutnya. Setelah masa berlaku berakhir, pegawai masuk kembali dengan akun mereka.</p></div></section>
        </fieldset>
        <fieldset {...panelProps('cutoff')} disabled={activeTab !== 'cutoff'}>
        <section className="panel">
            <div className="panel-heading"><div><h2>Cutoff absensi</h2><p>Menentukan tanggal akhir periode pada Rekap breakdown.</p></div></div>
            <div className="settings-content session-setting"><label className="settings-label">Tanggal cutoff<input type="number" min={1} max={31} required disabled={!canEdit} value={form.data.attendance_cutoff_day} onChange={event => form.setData('attendance_cutoff_day', event.target.valueAsNumber || 0)}/>{errors.attendance_cutoff_day && <small className="error">{errors.attendance_cutoff_day}</small>}</label><p>Contoh cutoff 20. Periode Desember dimulai 21 November dan berakhir 20 Desember.</p></div>
        </section>
        </fieldset>
        <fieldset {...panelProps('profile-art')} disabled={activeTab !== 'profile-art'}><section className="panel"><div className="panel-heading"><div><h2>Ilustrasi profil PWA & APK</h2><p>Atur tampilan karakter dan doodle pada header Profil pegawai.</p></div></div><div className="settings-content"><label className="flex items-center gap-3"><input type="checkbox" role="switch" aria-label="Tampilkan ilustrasi profil PWA dan APK" checked={form.data.profile_illustration_enabled} disabled={!canEdit || form.processing} onChange={event => form.setData('profile_illustration_enabled', event.target.checked)}/><span>{form.data.profile_illustration_enabled ? 'Aktif' : 'Nonaktif'}</span></label><p className="muted">Berlaku untuk PWA dan APK yang mendukung fitur ini. Saat nonaktif, header memakai warna tema tanpa ilustrasi. Perubahan diterima saat pegawai membuka kembali menu Profil atau memuat ulang aplikasi.</p>{errors.profile_illustration_enabled && <p className="error">{errors.profile_illustration_enabled}</p>}</div></section></fieldset>
        <fieldset {...panelProps('api-docs')} disabled={activeTab !== 'api-docs'}>
            <section className="panel"><div className="panel-heading"><div><h2>Penanda endpoint API baru</h2><p>Durasi label Baru pada daftar dan detail API internal.</p></div></div><div className="settings-content"><label className="settings-label max-w-sm">Lama tampil label Baru (hari)<input aria-label="Lama tampil label Baru (hari)" type="number" min={0} max={3650} required disabled={!canEdit} value={form.data.internal_api_new_days} onChange={event => form.setData('internal_api_new_days', event.target.valueAsNumber || 0)}/>{errors.internal_api_new_days && <small className="error">{errors.internal_api_new_days}</small>}</label><p className="muted">Default 14 hari. Isi 0 untuk menyembunyikan label. Durasi dihitung sejak endpoint pertama kali terdeteksi di dokumentasi API internal, dan tidak dimulai ulang saat halaman dimuat kembali. Endpoint lama tidak ditandai baru.</p></div></section>
        </fieldset>
        <fieldset {...panelProps('appearance')} disabled={activeTab !== 'appearance'}>
        <div className="appearance-grid">{palette('theme_colors', 'Tema aplikasi web', 'Pilih warna utama dashboard, satu hingga tiga warna.', Palette)}{palette('sidebar_colors', 'Warna sidebar', 'Atur latar menu dan gradasinya secara terpisah.', PanelLeft)}{palette('login_colors', 'Panel kiri halaman login', 'Atur latar panel ilustrasi secara terpisah.', PanelLeft)}</div>
        <section className="panel">
            <div className="panel-heading"><div><h2><Palette size={20}/>Warna ikon sidebar</h2><p>Pilih warna ikon menu administrasi.</p></div><button type="button" className="text-button appearance-reset" disabled={!canEdit || form.processing} onClick={() => {form.setData('sidebar_icon_color', null); setResetNotice(true);}}><RotateCcw size={15}/>Default</button></div>
            <div className="settings-content">
                <label className="settings-label">Warna ikon<div className="settings-color-input"><input type="color" aria-label="Pilih warna ikon sidebar" disabled={!canEdit} value={/^#[0-9a-f]{6}$/i.test(form.data.sidebar_icon_color ?? '') ? form.data.sidebar_icon_color! : '#526B7D'} onChange={event => {form.setData('sidebar_icon_color', event.target.value.toUpperCase()); setResetNotice(false);}}/><input aria-label="Kode warna ikon sidebar" disabled={!canEdit} maxLength={7} placeholder="Otomatis sesuai latar sidebar" value={form.data.sidebar_icon_color ?? ''} onChange={event => {form.setData('sidebar_icon_color', event.target.value || null); setResetNotice(false);}}/></div>{errors.sidebar_icon_color && <small className="error">{errors.sidebar_icon_color}</small>}</label>
                <div className="settings-theme-preview" style={{background: colorFill(form.data.sidebar_colors), color: foreground(form.data.sidebar_colors)}}><span>Pratinjau</span><div className="sidebar-preview-menu"><span><LayoutDashboard size={20} style={{color: form.data.sidebar_icon_color || 'inherit'}}/>Dashboard</span><span><PanelLeft size={20} style={{color: form.data.sidebar_icon_color || 'inherit'}}/>Pegawai</span></div></div>
            </div>
        </section>
        </fieldset>
        <fieldset {...panelProps('support')} disabled={activeTab !== 'support'}>
        <section className="panel">
            <div className="panel-heading"><div><h2><Headset size={20}/>Call center WhatsApp</h2><p>Kontak ini tampil di menu Bantuan pada halaman masuk dan Profil pegawai.</p></div></div>
            <div className="settings-content">
                {form.data.support_contacts.length === 0 && <p>Belum ada kontak yang ditampilkan.</p>}
                {form.data.support_contacts.map((contact, index) => (
                    <div className="support-contact-row" key={index}>
                        <label className="settings-label">Nama layanan<input required maxLength={80} disabled={!canEdit} placeholder="Contoh Admin SDM" value={contact.name} onChange={event => updateContact(index, 'name', event.target.value)}/>{errors[`support_contacts.${index}.name`] && <small className="error">{errors[`support_contacts.${index}.name`]}</small>}</label>
                        <label className="settings-label">Nomor WhatsApp<input type="tel" required maxLength={30} disabled={!canEdit} placeholder="08… atau +62…" value={contact.phone} onChange={event => updateContact(index, 'phone', event.target.value)}/>{errors[`support_contacts.${index}.phone`] && <small className="error">{errors[`support_contacts.${index}.phone`]}</small>}</label>
                        <button type="button" className="secondary" disabled={!canEdit || form.processing} onClick={() => {form.clearErrors(); form.setData('support_contacts', form.data.support_contacts.filter((_, item) => item !== index));}}><Trash2 size={16}/>Hapus kontak {index + 1}</button>
                    </div>
                ))}
                {errors.support_contacts && <p className="error">{errors.support_contacts}</p>}
                {canEdit && <div><button type="button" className="secondary" disabled={form.processing || form.data.support_contacts.length >= 10} onClick={() => form.setData('support_contacts', [...form.data.support_contacts, {name: '', phone: ''}])}><Plus size={16}/>Tambah kontak</button></div>}
            </div>
        </section>
        </fieldset>
        {activeTab === 'appearance' && resetNotice && <p className="settings-reset-note" role="status">Warna dikembalikan ke default. Klik Simpan pengaturan untuk menerapkannya.</p>}
        <div className="settings-save">{activeTab === 'appearance' && <button type="button" className="secondary" disabled={!canEdit || form.processing} onClick={()=>{form.setData(current=>({...current, sidebar_icon_color:null, theme_colors:[...defaultAppearance.theme_colors], sidebar_colors:[...defaultAppearance.sidebar_colors], login_colors:[...defaultAppearance.login_colors]})); form.clearErrors(); setResetNotice(true);}}><RotateCcw size={16}/>Reset semua warna</button>}{!canEdit && <p>Pengaturan global dikelola administrator dengan akses seluruh kantor.</p>}<button type="submit" className="primary" disabled={!canEdit || form.processing}><Save size={17}/>{form.processing ? 'Menyimpan...' : 'Simpan pengaturan'}</button></div>
    </form>
        <div {...panelProps('simpeg')}>{simpeg}</div>
        <div {...panelProps('api')}>{mobileApi}</div>
        {apnsStatus && <div {...panelProps('apns')}><ApnsStatusPanel status={apnsStatus}/></div>}
        {fcmStatus && <div {...panelProps('fcm')}><FcmStatusPanel status={fcmStatus}/></div>}
    </>;
}
