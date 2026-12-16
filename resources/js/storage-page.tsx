import React, { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Link, router } from '@inertiajs/react';
import { FileText, Folder, Image, LayoutGrid, List, RotateCcw, ScanFace, Trash2, X } from 'lucide-react';
import { DataTable, Empty, Pagination, dateTime, labels } from './components';
import { DateControl, SelectControl } from './controls';
import RequestAttachment from './request-attachment';

type Item = { key: string; id: number; kind: string; title: string; subtitle: string; bytes: number; action?: string; captured_at?: string; deleted_at?: string; photo_url: string | null; attachment_url?: string | null; reset_url?: string; office_name?: string; platform?: string };
type Operation = 'trash' | 'restore' | 'purge';
type Confirmation = { operation: Operation; keys: string[] } | { operation: 'reset'; item: Item };
type StorageTab = 'documents' | 'requests' | 'registrations' | 'recycle';
type StorageLayout = 'grid' | 'list';
type StorageFilters = Partial<Record<'q' | 'from' | 'to' | 'branch_id' | 'office_id' | 'storage_action', string | number | null>>;
type Office = { id: number; code: string; name: string; type: string; branch_id: number | null };
type Branch = Pick<Office, 'id' | 'code' | 'name'>;
type AttachmentFile = { key: string; name: string; url: string; bytes: number };
type RequestDocument = { employee_name: string; nip: string; office_name: string; type: string; leave_type_name: string | null; created_at?: string; files: AttachmentFile[] };
const tabs: { id: StorageTab; label: string; href: string }[] = [
    { id: 'documents', label: 'Dokumen absensi', href: '/admin/storage' },
    { id: 'requests', label: 'Dokumen pengajuan', href: '/admin/storage?storage_tab=requests' },
    { id: 'registrations', label: 'Dokumen registrasi', href: '/admin/storage?storage_tab=registrations' },
    { id: 'recycle', label: 'Recycle bin', href: '/admin/storage?storage_tab=recycle' },
];
const size = (bytes: number) => bytes >= 1048576 ? `${(bytes / 1048576).toFixed(1)} MB` : `${(bytes / 1024).toFixed(1)} KB`;
const kinds: Record<string, string> = { photo: 'Foto absensi', office: 'Kantor', shift: 'Pola jadwal', assignment: 'Penugasan lokasi', request_attachment: 'Lampiran pengajuan' };

function StorageDialog({ title, close, children }: { title: string; close: () => void; children: React.ReactNode }) {
    const ref = useRef<HTMLDialogElement>(null);
    useEffect(() => {
        const previous = document.activeElement as HTMLElement | null;
        const dialog = ref.current;
        dialog?.showModal();
        return () => { dialog?.close(); previous?.focus(); };
    }, []);
    return createPortal(<dialog ref={ref} onCancel={event => { event.preventDefault(); close(); }} aria-label={title}
        className="rounded-2xl border border-slate-200 bg-white text-slate-900 shadow-xl backdrop:bg-slate-900/40"
        style={{ width: 'min(640px, calc(100vw - 32px))', margin: 'auto', maxHeight: '90dvh', overflow: 'auto' }}>
        <header className="flex items-center justify-between gap-4 border-b border-slate-200 p-5"><h2 className="text-lg font-semibold">{title}</h2><button type="button" className="secondary" aria-label="Tutup" onClick={close}><X size={18}/></button></header>
        <div className="p-5">{children}</div>
    </dialog>, document.body);
}

function StorageFilterForm({ tab, filters, offices, branches }: { tab: StorageTab; filters: StorageFilters; offices: Office[]; branches: Branch[] }) {
    const [query, setQuery] = useState(String(filters.q ?? ''));
    const [from, setFrom] = useState(String(filters.from ?? ''));
    const [to, setTo] = useState(String(filters.to ?? ''));
    const [branch, setBranch] = useState(String(filters.branch_id ?? ''));
    const [office, setOffice] = useState(String(filters.office_id ?? ''));
    const [action, setAction] = useState(String(filters.storage_action ?? ''));
    const cashOffices = offices.filter(item => item.type === 'KK' && (!branch || String(item.branch_id) === branch));
    const resetUrl = tabs.find(item => item.id === tab)?.href ?? '/admin/storage';

    return <form onSubmit={event => {
        event.preventDefault();
        router.get('/admin/storage', {
            storage_tab: tab,
            ...(tab !== 'requests' ? { q: query, from, to } : {}),
            ...(tab !== 'recycle' ? { branch_id: branch, office_id: office } : {}),
            ...(tab === 'documents' ? { storage_action: action } : {}),
        }, { preserveState: true, preserveScroll: true });
    }} className="panel flex flex-wrap items-end gap-4 p-5">
        {tab !== 'requests' && <label className="min-w-48 flex-1">Cari nama<input className="mt-2 w-full" value={query} onChange={event => setQuery(event.target.value)} placeholder="Nama pegawai atau data" maxLength={100}/></label>}
        {tab !== 'recycle' && <>
            <label className="w-full sm:w-48">Cabang<SelectControl label="Cabang" value={branch} onChange={value => { setBranch(String(value)); setOffice(''); }}
                options={[{ value: '', label: 'Semua cabang' }, ...branches.map(item => ({ value: item.id, label: `${item.code} · ${item.name}` }))]}/></label>
            <label className="w-full sm:w-48">Kantor kas<SelectControl label="Kantor kas" value={office} onChange={value => setOffice(String(value))} disabled={!cashOffices.length}
                options={[{ value: '', label: 'Semua kantor kas' }, ...cashOffices.map(item => ({ value: item.id, label: `${item.code} · ${item.name}` }))]}/></label>
        </>}
        {tab === 'documents' && <label className="w-full sm:w-40">Jenis presensi<SelectControl label="Jenis presensi" value={action} onChange={value => setAction(String(value))}
            options={[{ value: '', label: 'Semua presensi' }, { value: 'check-in', label: 'Clock In' }, { value: 'check-out', label: 'Clock Out' }]}/></label>}
        {tab !== 'requests' && <>
            <label>Dari tanggal<div className="mt-2"><DateControl label="Dari tanggal" value={from} onChange={setFrom}/></div></label>
            <label>Sampai tanggal<div className="mt-2"><DateControl label="Sampai tanggal" value={to} onChange={setTo}/></div></label>
        </>}
        <button className="primary" type="submit">Terapkan</button><Link href={resetUrl} className="secondary">Reset</Link>
    </form>;
}

function RequestDocuments({ rows, files, layout, selected, toggle }: { rows: any; files: {request: RequestDocument; file: AttachmentFile}[]; layout: StorageLayout; selected: string[]; toggle: (key: string) => void }) {
    const isGrid = layout === 'grid' && files.length > 0;
    const entries = files.map(({request, file}) => {
        const type = request.leave_type_name || labels[request.type] || request.type;
        const date = dateTime(request.created_at);
        const attachment = <RequestAttachment url={file.url} name={file.name} inlinePreview={layout}
            selection={<input type="checkbox" className="block" aria-label={`Pilih ${file.name}`} checked={selected.includes(file.key)} onChange={() => toggle(file.key)}/>}/>;

        return isGrid ? <article key={file.key} className="panel min-w-0 overflow-hidden">
            <header className="space-y-1 border-b border-slate-200 bg-slate-50 p-4">
                <h3 className="wrap-anywhere">{request.employee_name}</h3>
                <p className="muted text-sm">{request.nip} · {request.office_name}</p>
                <p className="text-sm">{type} · {date} WIB</p>
            </header>
            <div className="p-4">{attachment}<small className="muted mt-2 block">{size(file.bytes)}</small></div>
        </article> : <tr key={file.key}>
            <td><strong>{request.employee_name}</strong><small className="cell-sub">{request.nip}</small></td>
            <td>{request.office_name}</td>
            <td>{type}</td>
            <td className="whitespace-nowrap">{date}</td>
            <td>{attachment}</td>
            <td className="whitespace-nowrap">{size(file.bytes)}</td>
        </tr>;
    });

    return <section className={isGrid ? undefined : 'panel'}>
        {isGrid ? <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">{entries}</div> :
            <DataTable headers={['Pegawai / NIP', 'Kantor', 'Jenis pengajuan', 'Diajukan (WIB)', 'Lampiran', 'Ukuran']} empty={!files.length}
                emptyTitle="Belum ada dokumen pengajuan" emptyDescription="Lampiran dari pengajuan pegawai akan tampil di sini.">
                {entries}
            </DataTable>}
        <Pagination rows={rows} summary={`${files.length} file di halaman ini`}/>
    </section>;
}

export default function StoragePage({ data, filters, offices, branches }: { data: any; filters: StorageFilters; offices: Office[]; branches: Branch[] }) {
    const isBin = data.tab === 'recycle';
    const isRequests = data.tab === 'requests';
    const isRegistrations = data.tab === 'registrations';
    const averagePhotoBytes = data.summary.photos > 0 ? data.summary.photo_bytes / data.summary.photos : 0;
    const averageRequestFileBytes = data.summary.request_files > 0 ? data.summary.request_file_bytes / data.summary.request_files : 0;
    const averageRegistrationBytes = data.summary.registration_photos > 0 ? data.summary.registration_photo_bytes / data.summary.registration_photos : 0;
    const items: Item[] = isRequests ? [] : data.rows.data;
    const requestFiles = isRequests ? (data.rows.data as RequestDocument[]).flatMap(request => request.files.map(file => ({request, file}))) : [];
    const visibleKeys = isRequests ? requestFiles.map(({file}) => file.key) : items.map(item => item.key);
    const trashLabel = isRequests ? 'Hapus lampiran' : 'Hapus foto';
    const [layout, setLayout] = useState<StorageLayout>(() => {
        try {
            return typeof window !== 'undefined' && window.localStorage.getItem('siabsen.storage.layout') === 'list' ? 'list' : 'grid';
        } catch {
            return 'grid';
        }
    });
    useEffect(() => {
        try {
            window.localStorage.setItem('siabsen.storage.layout', layout);
        } catch {
            // Keep the view usable when browser storage is unavailable.
        }
    }, [layout]);
    const [selected, setSelected] = useState<string[]>([]);
    const [preview, setPreview] = useState<Item | null>(null);
    const [confirmation, setConfirmation] = useState<Confirmation | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const rowKeys = visibleKeys.join(',');
    useEffect(() => { setSelected([]); }, [rowKeys, data.tab]);
    const toggle = (key: string) => setSelected(current => current.includes(key) ? current.filter(value => value !== key) : [...current, key]);
    const ask = (operation: Operation, keys: string[]) => { setError(''); setConfirmation({ operation, keys }); };
    const askReset = (item: Item) => { setError(''); setConfirmation({ operation: 'reset', item }); };
    const submit = () => {
        if (!confirmation || busy || (confirmation.operation === 'reset' && !confirmation.item.reset_url)) { return; }
        setBusy(true);
        const options = {
            preserveScroll: true,
            onSuccess: () => { setConfirmation(null); setSelected([]); setPreview(null); },
            onError: (errors: Record<string, string>) => setError(Object.values(errors).join(' ')),
            onFinish: () => setBusy(false),
        };
        if (confirmation.operation === 'reset' && confirmation.item.reset_url) {
            router.delete(confirmation.item.reset_url, { ...options, data: { confirmed: true } });
        } else if (confirmation.operation !== 'reset') {
            router.post('/admin/storage/actions', { operation: confirmation.operation, items: confirmation.keys, confirmed: true }, options);
        }
    };
    const allChecked = visibleKeys.length > 0 && visibleKeys.every(key => selected.includes(key));
    const photoLabel = isRegistrations ? 'foto registrasi wajah' : 'foto absensi';
    const photoType = (item: Item) => isRegistrations ? ({ android: 'Android', ios: 'iOS', web: 'Web' } as Record<string, string>)[item.platform ?? ''] ?? '—' : item.action === 'check-in' ? 'Clock In' : 'Clock Out';
    const photoAction = (item: Item) => isRegistrations
        ? <button type="button" className="text-button" aria-label={`Reset wajah ${item.title}`} onClick={() => askReset(item)}>Reset wajah</button>
        : <button type="button" className="text-button" onClick={() => ask('trash', [item.key])}>Hapus foto</button>;
    const photoPreview = (item: Item, imageClass: string) => item.photo_url
        ? <button type="button" className="block w-full rounded-lg bg-slate-100" onClick={() => setPreview(item)} aria-label={`Pratinjau ${photoLabel} ${item.title}`}><img loading="lazy" decoding="async" src={isRegistrations ? item.photo_url : `${item.photo_url}?thumbnail=1`} alt={`${photoLabel} ${item.title}`} className={imageClass}/></button>
        : <div className="grid min-h-16 place-items-center bg-slate-100 p-3 text-sm text-slate-500">Foto tidak tersedia</div>;
    return <div className="space-y-5">
        <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-5">
            <section className="panel p-5">
                <div className="flex items-center gap-2 text-slate-500"><Image size={18}/>Foto absensi</div>
                <p className="mt-3 text-2xl font-semibold">{data.summary.photos.toLocaleString('id-ID')}</p>
                <small>{size(data.summary.photo_bytes)} tersimpan</small>
                <p className="mt-2 text-sm text-slate-500">Rata-rata {size(averagePhotoBytes)} / foto tersimpan</p>
                <p className="mt-1 text-sm text-slate-500">Rata-rata {size(data.summary.photo_daily_bytes)} / hari</p>
            </section>
            <section className="panel p-5">
                <div className="flex items-center gap-2 text-slate-500"><FileText size={18}/>Dokumen pengajuan</div>
                <p className="mt-3 text-2xl font-semibold">{data.summary.request_files.toLocaleString('id-ID')}</p>
                <small>{size(data.summary.request_file_bytes)} tersimpan</small>
                <p className="mt-2 text-sm text-slate-500">Rata-rata {size(averageRequestFileBytes)} / file tersimpan</p>
                <p className="mt-1 text-sm text-slate-500">Rata-rata {size(data.summary.request_file_daily_bytes)} / hari</p>
            </section>
            <section className="panel p-5">
                <div className="flex items-center gap-2 text-slate-500"><ScanFace size={18}/>Dokumen registrasi</div>
                <p className="mt-3 text-2xl font-semibold">{data.summary.registration_photos.toLocaleString('id-ID')}</p>
                <small>{size(data.summary.registration_photo_bytes)} tersimpan</small>
                <p className="mt-2 text-sm text-slate-500">Rata-rata {size(averageRegistrationBytes)} / foto tersimpan</p>
                <p className="mt-1 text-sm text-slate-500">Rata-rata {size(data.summary.registration_photo_daily_bytes)} / hari</p>
            </section>
            <section className="panel p-5"><div className="flex items-center gap-2 text-slate-500"><Trash2 size={18}/>Recycle bin</div><p className="mt-3 text-2xl font-semibold">{data.summary.recycled.toLocaleString('id-ID')}</p><small>{size(data.summary.recycled_bytes)} masih tersimpan</small></section>
            <section className="panel p-5"><div className="flex items-center gap-2 font-semibold"><Folder size={18}/>Kelola penyimpanan</div><p className="mt-3 text-sm text-slate-500">Foto absensi dan lampiran pengajuan yang dihapus masuk ke Recycle bin. Hapus permanen untuk mengosongkan penyimpanan.</p></section>
        </div>
        <p className="text-sm text-slate-500">Rata-rata harian memakai data {data.summary.daily_average_days} hari kalender terakhir (WIB) dari file yang masih tersimpan.</p>
        <nav aria-label="Tab penyimpanan" className="flex flex-wrap gap-2 border-b border-slate-200 pb-3">
            {tabs.map(tab => <Link key={tab.id} href={tab.href} className={data.tab === tab.id ? 'primary' : 'secondary'}
                aria-current={data.tab === tab.id ? 'page' : undefined}>{tab.label}</Link>)}
        </nav>
        <StorageFilterForm key={JSON.stringify([data.tab, filters])} tab={data.tab} filters={filters} offices={offices} branches={branches}/>
        <div className="flex flex-wrap items-center justify-between gap-3">
            {isRegistrations ? <span className="muted">{data.rows.total.toLocaleString('id-ID')} foto registrasi</span> : <label className="flex items-center gap-2"><input type="checkbox" checked={allChecked} disabled={!visibleKeys.length} onChange={() => setSelected(allChecked ? [] : visibleKeys)}/>Pilih halaman ini <span className="muted">({selected.length} dipilih)</span></label>}
            <div className="flex flex-wrap items-center gap-3">
                {!isBin && <div role="group" aria-label={isRequests ? 'Tampilan dokumen pengajuan' : 'Tampilan foto'} className="flex gap-1 rounded-lg border border-slate-200 p-1">
                    <button type="button" className={layout === 'grid' ? 'primary' : 'secondary'} aria-pressed={layout === 'grid'} onClick={() => setLayout('grid')}><LayoutGrid size={16}/>Grid</button>
                    <button type="button" className={layout === 'list' ? 'primary' : 'secondary'} aria-pressed={layout === 'list'} onClick={() => setLayout('list')}><List size={16}/>Daftar</button>
                </div>}
                {isBin && <button type="button" className="secondary" disabled={!selected.length} onClick={() => ask('restore', selected)}><RotateCcw size={16}/>Pulihkan</button>}
                {!isRegistrations && <button type="button" className="secondary" disabled={!selected.length} onClick={() => ask(isBin ? 'purge' : 'trash', selected)}><Trash2 size={16}/>{isBin ? 'Hapus permanen' : trashLabel}</button>}
            </div>
        </div>
        {isRequests ? <RequestDocuments rows={data.rows} files={requestFiles} layout={layout} selected={selected} toggle={toggle}/> : isBin ? <section className="panel"><DataTable headers={['Pilih', 'Nama data', 'Jenis', 'Dihapus pada (WIB)', 'Ukuran', 'Tindakan']} empty={!items.length} emptyTitle="Recycle bin kosong" emptyDescription="Data yang dihapus akan ditampilkan di sini.">
            {items.map(item => <tr key={item.key}><td><input type="checkbox" aria-label={`Pilih ${item.title}`} checked={selected.includes(item.key)} onChange={() => toggle(item.key)}/></td><td>{item.attachment_url ? <RequestAttachment url={item.attachment_url} name={item.title}/> : <><strong>{item.title}</strong><small className="cell-sub">{item.subtitle}</small></>}</td><td>{kinds[item.kind] || item.kind}</td><td>{dateTime(item.deleted_at)}</td><td>{size(item.bytes)}</td><td><div className="flex flex-wrap gap-2">{item.photo_url && <button type="button" className="text-button" onClick={() => setPreview(item)}>Preview</button>}<button type="button" className="text-button" onClick={() => ask('restore', [item.key])}>Pulihkan</button><button type="button" className="text-button" onClick={() => ask('purge', [item.key])}>Hapus permanen</button></div></td></tr>)}
        </DataTable><Pagination rows={data.rows}/></section> : <section>
            {!items.length ? <div className="panel"><Empty title={`Belum ada ${photoLabel}`} description="Coba ubah pencarian atau rentang tanggal."/></div> : layout === 'list' ? <div className="panel"><DataTable headers={[...(isRegistrations ? [] : ['Pilih']), 'Foto', 'Pegawai / NIP', isRegistrations ? 'Platform' : 'Presensi', isRegistrations ? 'Registrasi (WIB)' : 'Waktu (WIB)', 'Ukuran', 'Tindakan']}>
                {items.map(item => <tr key={item.key}>
                    {!isRegistrations && <td><input type="checkbox" aria-label={`Pilih ${item.title}`} checked={selected.includes(item.key)} onChange={() => toggle(item.key)}/></td>}
                    <td>{photoPreview(item, 'h-16 w-16 rounded-lg object-contain')}</td>
                    <td><strong>{item.title}</strong><small className="cell-sub">{[item.subtitle, item.office_name].filter(Boolean).join(' · ')}</small></td>
                    <td className="whitespace-nowrap">{photoType(item)}</td>
                    <td className="whitespace-nowrap">{dateTime(item.captured_at)}</td><td className="whitespace-nowrap">{size(item.bytes)}</td>
                    <td><div className="flex gap-3 whitespace-nowrap">{item.photo_url && <button type="button" className="text-button" onClick={() => setPreview(item)}>Preview</button>}{photoAction(item)}</div></td>
                </tr>)}
            </DataTable></div> : <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">{items.map(item => <article key={item.key} className="panel overflow-hidden">
                <div className="relative flex min-h-48 items-center justify-center bg-slate-100">{photoPreview(item, 'h-48 w-full object-contain')}{!isRegistrations && <input type="checkbox" className="absolute top-3 left-3" aria-label={`Pilih ${item.title}`} checked={selected.includes(item.key)} onChange={() => toggle(item.key)}/>}</div>
                <div className="space-y-2 p-4"><strong>{item.title}</strong><p className="muted text-sm">{[item.subtitle, item.office_name, photoType(item)].filter(Boolean).join(' · ')}</p><p className="text-sm">{dateTime(item.captured_at)} WIB</p><div className="flex items-center justify-between"><small className="muted">{size(item.bytes)}</small>{photoAction(item)}</div></div>
            </article>)}</div>}
            <Pagination rows={data.rows}/>
        </section>}
        {isBin && <p className="info-line">Recycle bin memuat foto absensi, lampiran pengajuan, kantor, pola jadwal, dan penugasan lokasi yang dihapus. Data yang masih terkait riwayat dilindungi dari penghapusan permanen. Reset keamanan dan pencabutan sesi tidak dapat dipulihkan.</p>}
        {preview && <StorageDialog title={`Pratinjau ${photoLabel}`} close={() => setPreview(null)}><img src={preview.photo_url!} alt={`${photoLabel} ${preview.title}`} className="max-h-[65dvh] w-full object-contain"/><p className="mt-3 font-semibold">{preview.title}</p></StorageDialog>}
        {confirmation && <StorageDialog title={confirmation.operation === 'reset' ? 'Reset wajah' : confirmation.operation === 'restore' ? 'Pulihkan data' : confirmation.operation === 'purge' ? 'Hapus permanen' : trashLabel} close={() => { if (!busy) { setConfirmation(null); } }}>
            {confirmation.operation === 'reset' ? <><p>Reset registrasi wajah <strong>{confirmation.item.title}</strong>?</p><p className="mt-3 text-sm text-slate-500">Pegawai perlu mendaftarkan ulang wajah sebelum bisa Clock In atau Clock Out. Riwayat absensi tetap tersimpan.</p></> : <>
                <p>{confirmation.keys.length} data akan {confirmation.operation === 'restore' ? 'dipulihkan' : confirmation.operation === 'purge' ? 'dihapus permanen' : 'dipindahkan ke recycle bin'}.</p>
                <p className="mt-3 text-sm text-slate-500">{confirmation.operation === 'purge' ? 'Data yang dihapus permanen tidak dapat dipulihkan. Data yang masih terkait riwayat atau penugasan akan dilewati; data lainnya tetap dihapus. Proses ini langsung dilakukan oleh aplikasi tanpa melalui recycle bin aaPanel.' : confirmation.operation === 'restore' ? 'Kantor yang dipulihkan tetap nonaktif sampai diaktifkan kembali.' : isRequests ? 'Lampiran dapat dipulihkan dari Recycle bin. Catatan pengajuan tetap tersimpan.' : 'Foto dapat dipulihkan dari recycle bin. Transaksi dan jam absensi tetap tersimpan.'}</p>
            </>}
            {error && <p role="alert" className="mt-4 text-red-600">{error}</p>}
            <div className="mt-6 flex justify-end gap-3"><button type="button" className="secondary" disabled={busy} onClick={() => setConfirmation(null)}>Batal</button><button type="button" className="primary" disabled={busy} onClick={submit}>{busy ? 'Memproses…' : confirmation.operation === 'reset' ? 'Reset wajah' : confirmation.operation === 'restore' ? 'Pulihkan' : confirmation.operation === 'purge' ? 'Hapus permanen' : trashLabel}</button></div>
        </StorageDialog>}
    </div>;
}
