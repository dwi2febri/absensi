import BannerCrop from './banner-crop';
import {useEffect, useRef, useState} from 'react';
import {useForm} from '@inertiajs/react';
import {ArrowDown, ArrowUp, Crop, ImagePlus, Save, Trash2} from 'lucide-react';

export type BannerSettings = {enabled: boolean; items: {id: string; title: string; active: boolean; image_url: string}[]};

function BannerToggle({checked, disabled, label, onChange}: {checked: boolean; disabled: boolean; label: string; onChange: () => void}) {
    return <button type="button" role="switch" aria-checked={checked} aria-label={label} disabled={disabled} onClick={onChange} className="shrink-0 rounded-full disabled:opacity-50" style={{display:'inline-flex',alignItems:'center',width:44,height:24,minHeight:24,padding:2,border:'1px solid '+(checked?'#087d81':'#94a3b8'),background:checked?'#087d81':'#cbd5e1'}}><span aria-hidden="true" className="block h-[18px] w-[18px] rounded-full bg-white shadow" style={{transform:checked?'translateX(20px)':'translateX(0)'}}/></button>;
}

export default function HomeBannerSettings({settings, canEdit}: {settings: BannerSettings; canEdit: boolean}) {
    const input = useRef<HTMLInputElement>(null);
    const form = useForm({...settings, images: [] as File[], replacements: {} as Record<string, File>});
    const [queue, setQueue] = useState<{file: File; target?: string}[]>([]);
    const [fetching, setFetching] = useState<string | null>(null);
    const fetchController = useRef<AbortController | null>(null);
    useEffect(() => () => fetchController.current?.abort(), []);
    const [replacementPreviews, setReplacementPreviews] = useState<Record<string, string>>({});
    useEffect(() => {
        const next = Object.fromEntries(Object.entries(form.data.replacements).map(([id, file]) => [id, URL.createObjectURL(file)]));
        setReplacementPreviews(next);
        return () => Object.values(next).forEach(url => URL.revokeObjectURL(url));
    }, [form.data.replacements]);
    const [notice, setNotice] = useState('');
    const [previews, setPreviews] = useState<{url: string; file: File}[]>([]);
    useEffect(() => {
        const next = form.data.images.map(file => ({file, url: URL.createObjectURL(file)}));
        setPreviews(next);
        return () => next.forEach(item => URL.revokeObjectURL(item.url));
    }, [form.data.images]);
    const disabled = !canEdit || form.processing || fetching !== null;
    const cropping = queue.length > 0;
    async function cropExisting(item: BannerSettings['items'][number]) {
        setNotice(''); setFetching(item.id);
        try {
            if (form.data.replacements[item.id]) {
                setQueue([{file: form.data.replacements[item.id], target: item.id}]);
                return;
            }
            const controller = new AbortController(); fetchController.current = controller;
            const response = await fetch(item.image_url, {cache: 'no-store', credentials: 'same-origin', signal: controller.signal});
            if (!response.ok) throw new Error();
            const blob = await response.blob();
            if (!['image/jpeg', 'image/png', 'image/webp'].includes(blob.type) || blob.size > 2 * 1024 * 1024) throw new Error();
            setQueue([{file: new File([blob], `${item.title}.webp`, {type: blob.type}), target: item.id}]);
        } catch (error) {
            if (!(error instanceof DOMException && error.name === 'AbortError')) setNotice('Gambar banner belum dapat dimuat untuk crop. Coba lagi.');
        } finally {setFetching(null);}
    }
    function removeBanner(id: string) {
        const replacements = {...form.data.replacements}; delete replacements[id];
        form.setData({...form.data, items: form.data.items.filter(item => item.id !== id), replacements});
    }
    const reorder = (index: number, direction: number) => {
        const next = [...form.data.items];
        [next[index], next[index + direction]] = [next[index + direction], next[index]];
        form.setData('items', next);
    };
    return <><section className="panel mb-5">
        <div className="panel-heading flex-wrap gap-3"><div><h2><ImagePlus size={20}/>Banner beranda PWA</h2><p>Slider ditampilkan di atas Aktivitas terakhir pada beranda pegawai.</p></div><div className="flex items-center gap-2"><BannerToggle checked={form.data.enabled} disabled={disabled} label="Tampilkan slider banner" onChange={() => form.setData('enabled', !form.data.enabled)}/><span>{form.data.enabled?'Tampil':'Disembunyikan'}</span></div></div>
        <form className="settings-content space-y-4" onSubmit={event => {
            event.preventDefault();
            if (cropping || fetching) return;
            form.transform(value => ({...value, items_json: JSON.stringify(value.items)}));
            form.post('/admin/settings/home-banners', {preserveScroll:true, onSuccess: page => {const fresh = (page.props.data as {applicationSettings: {home_banners: BannerSettings}}).applicationSettings.home_banners; form.setData({...fresh, images: [], replacements: {}}); if(input.current) input.current.value='';}});
        }}>
            <p className="muted">Gunakan tombol Sesuaikan ukuran / crop untuk mengubah gambar yang sudah tersimpan tanpa upload ulang. Urutan dari atas ke bawah menjadi urutan slide. Perubahan berlaku setelah pengaturan banner disimpan.</p>
            <div className="grid gap-4 lg:grid-cols-3">{form.data.items.map((item,index) => <div key={item.id} className="overflow-hidden rounded-lg border border-slate-200">
                <img src={replacementPreviews[item.id] ?? item.image_url} alt={item.title} className="aspect-[349/63] w-full object-cover" loading="lazy"/>
                <div className="space-y-3 p-3"><label className="settings-label">Judul banner {index+1}<input required maxLength={100} value={item.title} disabled={disabled} onChange={event => form.setData('items', form.data.items.map(banner => banner.id===item.id?{...banner,title:event.target.value}:banner))}/></label>
                    <div className="flex flex-wrap items-center justify-between gap-2"><div className="flex items-center gap-2"><BannerToggle checked={item.active} disabled={disabled} label={`Tampilkan banner ${index+1}`} onChange={() => form.setData('items', form.data.items.map(banner => banner.id===item.id?{...banner,active:!banner.active}:banner))}/><small>{item.active?'Aktif':'Nonaktif'}</small></div><div className="flex gap-1"><button type="button" className="icon-button" aria-label={`Naikkan banner ${index+1}`} disabled={disabled||index===0} onClick={() => reorder(index,-1)}><ArrowUp size={16}/></button><button type="button" className="icon-button" aria-label={`Turunkan banner ${index+1}`} disabled={disabled||index===form.data.items.length-1} onClick={() => reorder(index,1)}><ArrowDown size={16}/></button><button type="button" className="icon-button" aria-label={`Hapus banner ${index+1}`} disabled={disabled} onClick={() => removeBanner(item.id)}><Trash2 size={16}/></button></div></div>
                    {canEdit && <button type="button" className="secondary" aria-label={`Sesuaikan ukuran banner ${index + 1}`} disabled={disabled || cropping} onClick={() => void cropExisting(item)}><Crop size={16}/>{fetching === item.id ? 'Memuat gambar...' : 'Sesuaikan ukuran / crop'}</button>}
                    {form.data.replacements[item.id] && <p className="muted text-xs">Hasil crop siap disimpan (349:63). <button type="button" className="text-button" disabled={disabled} onClick={() => {const next = {...form.data.replacements}; delete next[item.id]; form.setData('replacements', next);}}>Batalkan crop</button></p>}
                </div>
            </div>)}</div>
            {form.data.items.length===0&&<p>Belum ada banner. Unggah gambar untuk menambahkan slide.</p>}
            <label className="settings-label">Upload banner<input ref={input} type="file" multiple accept="image/jpeg,image/png,image/webp" disabled={disabled || cropping} onChange={event => {
                const selected = Array.from(event.target.files ?? []);
                event.target.value = '';
                setNotice('');
                if (form.data.items.length + form.data.images.length + selected.length > 10) {setNotice('Maksimal 10 banner. Hapus beberapa banner terlebih dahulu.'); return;}
                if (selected.some(file => !['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 2 * 1024 * 1024)) {setNotice('Pilih JPG, PNG, atau WebP maksimal 2 MB per gambar.'); return;}
                setQueue(selected.map(file => ({file})));
            }}/><small className="muted">Ukuran tampil 349 x 63 piksel (rasio 349:63). JPG, PNG, atau WebP, maksimal 2 MB per gambar dan 10 banner. Sumber minimal 349 x 63, maksimal 4096 x 4096 piksel. Pilih gambar untuk crop terlebih dahulu. Hasil hingga 1047 x 189 piksel otomatis dikompresi menjadi WebP.</small></label>
            {notice && <p className="error" role="alert">{notice}</p>}
            {form.data.images.length > 0 && <div className="banner-upload-previews grid gap-4 lg:grid-cols-3">{previews.map((preview, index) => <div key={preview.url} className="overflow-hidden rounded-lg border border-slate-200"><img src={preview.url} alt={`Hasil crop ${index + 1}`}/><div className="flex items-center justify-between gap-2 p-3"><small className="min-w-0 break-all">{preview.file.name}</small><button type="button" className="icon-button" aria-label={`Hapus upload banner ${index + 1}`} disabled={disabled} onClick={() => form.setData('images', form.data.images.filter((_, position) => position !== index))}><Trash2 size={16}/></button></div></div>)}</div>}
            {form.data.images.length > 0 && <p>{form.data.images.length} gambar hasil crop akan ditambahkan di urutan terakhir setelah disimpan.</p>}
            {Object.entries(form.errors).map(([key,error]) => <p key={key} className="error" role="alert">{error}</p>)}
            {form.progress&&<p role="status">Mengunggah {form.progress.percentage}%</p>}
            {canEdit&&<div className="flex justify-end"><button className="primary" disabled={disabled || cropping}><Save size={17}/>{form.processing?'Menyimpan...':'Simpan banner'}</button></div>}
        </form>
    </section>{queue[0] && <BannerCrop key={`${queue[0].target ?? 'new'}-${queue[0].file.name}-${queue.length}`} file={queue[0].file} onSkip={() => setQueue(current => current.slice(1))} onApply={file => {
        const target = queue[0].target;
        if (target) form.setData('replacements', {...form.data.replacements, [target]: file});
        else form.setData('images', [...form.data.images, file]);
        setQueue(current => current.slice(1));
    }}/>}</>;
}
