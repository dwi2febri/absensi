import {useRef} from 'react';
import {useForm} from '@inertiajs/react';
import {ArrowDown, ArrowUp, ImagePlus, Save, Trash2} from 'lucide-react';

export type BannerSettings = {enabled: boolean; items: {id: string; title: string; active: boolean; image_url: string}[]};

function BannerToggle({checked, disabled, label, onChange}: {checked: boolean; disabled: boolean; label: string; onChange: () => void}) {
    return <button type="button" role="switch" aria-checked={checked} aria-label={label} disabled={disabled} onClick={onChange} className="shrink-0 rounded-full disabled:opacity-50" style={{display:'inline-flex',alignItems:'center',width:44,height:24,minHeight:24,padding:2,border:'1px solid '+(checked?'#087d81':'#94a3b8'),background:checked?'#087d81':'#cbd5e1'}}><span aria-hidden="true" className="block h-[18px] w-[18px] rounded-full bg-white shadow" style={{transform:checked?'translateX(20px)':'translateX(0)'}}/></button>;
}

export default function HomeBannerSettings({settings, canEdit}: {settings: BannerSettings; canEdit: boolean}) {
    const input = useRef<HTMLInputElement>(null);
    const form = useForm({...settings, images: [] as File[]});
    const disabled = !canEdit || form.processing;
    const reorder = (index: number, direction: number) => {
        const next = [...form.data.items];
        [next[index], next[index + direction]] = [next[index + direction], next[index]];
        form.setData('items', next);
    };
    return <section className="panel mb-5">
        <div className="panel-heading flex-wrap gap-3"><div><h2><ImagePlus size={20}/>Banner beranda PWA</h2><p>Slider ditampilkan di atas Aktivitas terakhir pada beranda pegawai.</p></div><div className="flex items-center gap-2"><BannerToggle checked={form.data.enabled} disabled={disabled} label="Tampilkan slider banner" onChange={() => form.setData('enabled', !form.data.enabled)}/><span>{form.data.enabled?'Tampil':'Disembunyikan'}</span></div></div>
        <form className="settings-content space-y-4" onSubmit={event => {
            event.preventDefault();
            form.transform(value => ({...value, items_json: JSON.stringify(value.items)}));
            form.post('/admin/settings/home-banners', {preserveScroll:true, onSuccess: page => {const fresh = (page.props.data as {applicationSettings: {home_banners: BannerSettings}}).applicationSettings.home_banners; form.setData({...fresh, images: []}); if(input.current) input.current.value='';}});
        }}>
            <p className="muted">Urutan dari atas ke bawah menjadi urutan slide. Perubahan berlaku setelah pengaturan banner disimpan.</p>
            <div className="grid gap-4 lg:grid-cols-3">{form.data.items.map((item,index) => <div key={item.id} className="overflow-hidden rounded-lg border border-slate-200">
                <img src={item.image_url} alt={item.title} className="aspect-[3/1] w-full object-cover" loading="lazy"/>
                <div className="space-y-3 p-3"><label className="settings-label">Judul banner {index+1}<input required maxLength={100} value={item.title} disabled={disabled} onChange={event => form.setData('items', form.data.items.map(banner => banner.id===item.id?{...banner,title:event.target.value}:banner))}/></label>
                    <div className="flex flex-wrap items-center justify-between gap-2"><div className="flex items-center gap-2"><BannerToggle checked={item.active} disabled={disabled} label={`Tampilkan banner ${index+1}`} onChange={() => form.setData('items', form.data.items.map(banner => banner.id===item.id?{...banner,active:!banner.active}:banner))}/><small>{item.active?'Aktif':'Nonaktif'}</small></div><div className="flex gap-1"><button type="button" className="icon-button" aria-label={`Naikkan banner ${index+1}`} disabled={disabled||index===0} onClick={() => reorder(index,-1)}><ArrowUp size={16}/></button><button type="button" className="icon-button" aria-label={`Turunkan banner ${index+1}`} disabled={disabled||index===form.data.items.length-1} onClick={() => reorder(index,1)}><ArrowDown size={16}/></button><button type="button" className="icon-button" aria-label={`Hapus banner ${index+1}`} disabled={disabled} onClick={() => form.setData('items', form.data.items.filter(banner => banner.id!==item.id))}><Trash2 size={16}/></button></div></div>
                </div>
            </div>)}</div>
            {form.data.items.length===0&&<p>Belum ada banner. Unggah gambar untuk menambahkan slide.</p>}
            <label className="settings-label">Upload banner<input ref={input} type="file" multiple accept="image/jpeg,image/png,image/webp" disabled={disabled} onChange={event => form.setData('images', Array.from(event.target.files||[]))}/><small className="muted">JPG, PNG, atau WebP; maksimal 2 MB per gambar dan 10 banner. Disarankan rasio 3:1, minimal 600 &times; 200 piksel. Gambar otomatis dikompresi menjadi WebP dengan lebar maksimal 1600 piksel; rasio gambar tetap dipertahankan.</small></label>
            {form.data.images.length>0&&<p>{form.data.images.length} gambar akan ditambahkan di urutan terakhir.</p>}
            {Object.entries(form.errors).map(([key,error]) => <p key={key} className="error" role="alert">{error}</p>)}
            {form.progress&&<p role="status">Mengunggah {form.progress.percentage}%</p>}
            {canEdit&&<div className="flex justify-end"><button className="primary" disabled={form.processing}><Save size={17}/>{form.processing?'Menyimpan?':'Simpan banner'}</button></div>}
        </form>
    </section>;
}
