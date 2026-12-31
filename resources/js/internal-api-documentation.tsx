import {useEffect, useRef, useState} from 'react';
import {BookOpen, Copy, Search, ShieldCheck} from 'lucide-react';
import {DataTable} from './components';
import '../css/api-documentation.css';

type Schema = {type?: string; format?: string; description?: string; required?: string[]; properties?: Record<string, Schema>; items?: Schema; enum?: unknown[]; $ref?: string; [key: string]: unknown};
type Parameter = {name: string; in: string; required?: boolean; description?: string; schema?: Schema};
type Content = Record<string, {schema?: Schema}>;
type Endpoint = {is_new?: boolean; introduced_at?: string | null; new_until?: string | null; id: string; method: string; path: string; group: string; summary: string; description: string; authenticated: boolean; headers: Record<string, string>; limits: string[]; parameters: Parameter[]; requestBody?: {required?: boolean; content: Content} | null; responses: Record<string, {description: string; content?: Content}>};
export type InternalApiCatalog = {endpoints: Endpoint[]; schemas: Record<string, Schema>};

const groups: Record<string, string> = {auth: 'Login & SSO', me: 'Profil pegawai', face: 'Registrasi wajah', devices: 'Perangkat', attendance: 'Absensi & riwayat', requests: 'Pengajuan', reimbursements: 'Klaim', calendar: 'Kalender & agenda', directory: 'Direktori pegawai', home: 'Banner beranda', documents: 'Dokumen', announcements: 'Pengumuman', notifications: 'Notifikasi', payslips: 'Slip gaji', android: 'Pembaruan APK', support: 'Bantuan'};

function resolve(schema: Schema, schemas: Record<string, Schema>): Schema {
    const name = schema.$ref?.replace('#/components/schemas/', '');
    return name && schemas[name] ? schemas[name] : schema;
}

function SchemaView({schema, schemas}: {schema: Schema; schemas: Record<string, Schema>}) {
    const definition = resolve(schema, schemas);
    const fields = Object.entries(definition.properties ?? {});
    return <div className="grid min-w-0 gap-3">{fields.length > 0 && <DataTable headers={['Field', 'Tipe', 'Wajib', 'Keterangan']} empty={false}>{fields.map(([name, field]) => {
        const value = resolve(field, schemas);
        return <tr key={name}><td><code>{name}</code></td><td>{value.type ?? (value.oneOf ? 'oneOf' : 'object')}{value.format ? ` (${value.format})` : ''}</td><td>{definition.required?.includes(name) ? 'Ya' : 'Tidak'}</td><td>{value.description ?? (value.enum ? value.enum.join(' / ') : '-')}</td></tr>;
    })}</DataTable>}<details><summary>Skema lengkap{schema.$ref ? ` - ${schema.$ref.split('/').pop()}` : ''}</summary><pre className="api-code api-response">{JSON.stringify(definition, null, 2)}</pre></details></div>;
}

const internalTabs = [{id: 'overview', label: 'Panduan penggunaan'}, {id: 'try', label: 'Coba API'}, {id: 'parameters', label: 'Parameter'}, {id: 'responses', label: 'Format respons'}] as const;
type InternalTab = typeof internalTabs[number]['id'];

function InternalEndpointDocumentation({selected, schemas}: {selected: Endpoint; schemas: Record<string, Schema>}) {
    const [activeTab, setActiveTab] = useState<InternalTab>('overview');
    const [copied, setCopied] = useState(false);
    function panelProps(id: InternalTab) {
        return {id: `internal-panel-${id}`, role: 'tabpanel', 'aria-labelledby': `internal-tab-${id}`, tabIndex: 0, hidden: activeTab !== id};
    }
    return <>
        <div className="min-w-0"><h2 className="mb-3 text-base font-semibold">{selected.summary} {selected.is_new && <span className="api-new-badge">Baru</span>}</h2><div className="tabs mb-0 flex-wrap gap-x-1 gap-y-0" role="tablist" aria-label="Bagian dokumentasi API internal">{internalTabs.map((tab, index) => <button key={tab.id} id={`internal-tab-${tab.id}`} type="button" role="tab" aria-selected={activeTab === tab.id} aria-controls={`internal-panel-${tab.id}`} tabIndex={activeTab === tab.id ? 0 : -1} className={activeTab === tab.id ? 'active' : ''} onClick={() => setActiveTab(tab.id)} onKeyDown={event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            const next = event.key === 'Home' ? 0 : event.key === 'End' ? internalTabs.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + internalTabs.length) % internalTabs.length;
            setActiveTab(internalTabs[next].id);
            document.getElementById(`internal-tab-${internalTabs[next].id}`)?.focus();
        }}>{tab.label}</button>)}</div></div>
        <section className="panel" aria-label="Detail API internal"><div className="panel-heading"><div><h2>{selected.summary} {selected.is_new && <span className="api-new-badge">Baru</span>}</h2><p className="muted">{groups[selected.group] ?? selected.group}</p></div><ShieldCheck size={23}/></div><div className="api-docs-body">
<div className="api-endpoint"><div className="flex min-w-0 flex-wrap items-center gap-3"><span className={`api-method api-method-${selected.method.toLowerCase()}`}>{selected.method}</span><code>{selected.path}</code></div><button type="button" className="secondary" onClick={async () => {try {await navigator.clipboard.writeText(`${selected.method} ${window.location.origin}${selected.path}`); setCopied(true);} catch {setCopied(false);}}}><Copy size={15}/>{copied ? 'Tersalin' : 'Salin endpoint'}</button></div>
            <div className="api-internal-tab-panel" {...panelProps('overview')}><p>{selected.description}</p><div className="info-line">{selected.authenticated ? 'Memerlukan token login pegawai aktif. Token integrasi API eksternal tidak dapat digunakan untuk API mobile.' : 'Endpoint tanpa Bearer token. Validasi dan pembatasan permintaan tetap berlaku.'}</div><h3 className="font-semibold">Header request</h3><pre className="api-code">{Object.entries(selected.headers).map(([name, value]) => `${name}: ${value}`).join('\n')}</pre>{selected.limits.length > 0 && <p className="muted">Pembatasan route: {selected.limits.map(value => value.replace('throttle:', '')).join(' / ')}. Format angka: permintaan, menit; batas khusus berlaku bersama batas umum.</p>}</div>
            <div className="api-internal-tab-panel" {...panelProps('try')}><InternalApiTry endpoint={selected}/></div>
            <div className="api-internal-tab-panel" {...panelProps('parameters')}><h3 className="font-semibold">Parameter URL & query</h3>{selected.parameters.length ? <DataTable headers={['Parameter', 'Lokasi', 'Wajib', 'Tipe', 'Keterangan']} empty={false}>{selected.parameters.map(item => <tr key={`${item.in}-${item.name}`}><td><code>{item.name}</code></td><td>{item.in}</td><td>{item.required ? 'Ya' : 'Tidak'}</td><td>{item.schema?.type ?? 'string'}</td><td>{item.description ?? item.schema?.description ?? '-'}</td></tr>)}</DataTable> : <p className="muted">Tidak ada parameter URL atau query yang didokumentasikan.</p>}<h3 className="font-semibold">Body request</h3>{selected.requestBody ? Object.entries(selected.requestBody.content).map(([media, content]) => <div className="grid min-w-0 gap-3" key={media}><strong className="text-sm">{media}</strong>{content.schema && <SchemaView schema={content.schema} schemas={schemas}/>}</div>) : <p className="muted">Tidak memerlukan body request.</p>}</div>
            <div className="api-internal-tab-panel" {...panelProps('responses')}><h3 className="font-semibold">Respons</h3>{Object.entries(selected.responses).map(([status, response]) => <details key={status} className="api-internal-response" open={Number(status) < 300}><summary><span className={`badge ${Number(status) < 300 ? 'green' : 'amber'}`}>{status}</span> {response.description}</summary>{Object.entries(response.content ?? {}).map(([media, content]) => <div className="grid min-w-0 gap-3" key={media}><strong className="text-sm">{media}</strong>{content.schema && <SchemaView schema={content.schema} schemas={schemas}/>}</div>)}</details>)}<details><summary>Referensi skema data</summary><p className="muted">Nama $ref pada skema mengacu ke definisi berikut.</p><pre className="api-code api-response">{JSON.stringify(schemas, null, 2)}</pre></details></div>
        </div></section>
    </>;
}

function InternalApiTry({endpoint}: {endpoint: Endpoint}) {
    const [token, setToken] = useState('');
    const [values, setValues] = useState<Record<string, string>>({});
    const [body, setBody] = useState('{}');
    const [media, setMedia] = useState(Object.keys(endpoint.requestBody?.content ?? {})[0] ?? 'application/json');
    const [files, setFiles] = useState<File[]>([]);
    const [fileField, setFileField] = useState('attachment');
    const [idempotencyKey, setIdempotencyKey] = useState(endpoint.headers['Idempotency-Key'] ? crypto.randomUUID() : '');
    const [confirmed, setConfirmed] = useState(false);
    const [loading, setLoading] = useState(false);
    const [notice, setNotice] = useState('');
    const [result, setResult] = useState<{status: number; text: string; fileUrl?: string} | null>(null);
    const controller = useRef<AbortController | null>(null);
    const download = useRef<string | null>(null);
    useEffect(() => () => {controller.current?.abort(); if (download.current) URL.revokeObjectURL(download.current);}, []);
    const parameters = endpoint.parameters.filter(item => item.in === 'path' || item.in === 'query');
    let path = endpoint.path;
    for (const parameter of parameters.filter(item => item.in === 'path')) {
        const value = values[`path:${parameter.name}`]?.trim() ?? '';
        path = path.replace(`/{${parameter.name}?}`, value ? `/${encodeURIComponent(value)}` : '').replace(`{${parameter.name}}`, value ? encodeURIComponent(value) : `{${parameter.name}}`);
    }
    const url = new URL(path, window.location.origin);
    parameters.filter(item => item.in === 'query').forEach(item => {const value = values[`query:${item.name}`]?.trim(); if (value) url.searchParams.set(item.name, value);});
    const writes = !['GET', 'HEAD'].includes(endpoint.method);
    async function run() {
        setNotice(''); setResult(null);
        if (download.current) {URL.revokeObjectURL(download.current); download.current = null;}
        if (parameters.some(item => item.required && !values[`${item.in}:${item.name}`]?.trim())) {setNotice('Isi seluruh parameter wajib.'); return;}
        if (writes && !confirmed) {setNotice('Konfirmasi penggunaan data akun sebelum menjalankan request.'); return;}
        let payload: BodyInit | undefined;
        try {
            if (endpoint.requestBody) {
                const input: unknown = JSON.parse(body);
                if (!input || typeof input !== 'object' || Array.isArray(input)) throw new Error();
                if (media === 'multipart/form-data') {
                    const form = new FormData();
                    const append = (key: string, value: unknown) => {
                        if (Array.isArray(value)) value.forEach((item, index) => append(`${key}[${index}]`, item));
                        else if (value && typeof value === 'object') Object.entries(value).forEach(([name, item]) => append(`${key}[${name}]`, item));
                        else if (value !== null && value !== undefined) form.append(key, typeof value === 'boolean' ? (value ? '1' : '0') : String(value));
                    };
                    Object.entries(input).forEach(([key, value]) => append(key, value));
                    files.forEach(file => form.append(fileField.trim() || 'attachment', file));
                    payload = form;
                } else payload = JSON.stringify(input);
            }
        } catch {setNotice('Body harus berupa objek JSON yang valid.'); return;}
        controller.current?.abort();
        const request = new AbortController(); controller.current = request; setLoading(true);
        try {
            const headers: Record<string, string> = {Accept: 'application/json'};
            if (endpoint.authenticated) headers.Authorization = `Bearer ${token.trim().replace(/^Bearer\s+/i, '')}`;
            if (idempotencyKey.trim()) headers['Idempotency-Key'] = idempotencyKey.trim();
            if (payload && media !== 'multipart/form-data') headers['Content-Type'] = media;
            const response = await fetch(url.toString(), {method: endpoint.method, headers, body: payload, credentials: 'omit', cache: 'no-store', redirect: 'error', signal: request.signal});
            const contentType = response.headers.get('content-type') ?? '';
            if (response.status === 204) setResult({status: response.status, text: 'Berhasil, tanpa body respons.'});
            else if (contentType.includes('json') || contentType.startsWith('text/')) {
                const text = await response.text();
                let formatted = text;
                try {formatted = JSON.stringify(JSON.parse(text), null, 2);} catch { /* Respons teks ditampilkan apa adanya. */ }
                setResult({status: response.status, text: formatted});
            } else {
                const blob = await response.blob();
                download.current = URL.createObjectURL(blob);
                setResult({status: response.status, text: `Respons berkas: ${contentType || blob.type || 'binary'}, ${blob.size} byte.`, fileUrl: download.current});
            }
        } catch (error) {if (!(error instanceof DOMException && error.name === 'AbortError')) setNotice('Request gagal. Periksa koneksi, parameter, dan token lalu coba kembali.');}
        finally {setLoading(false);}
    }
    return <form className="grid min-w-0 gap-4" onSubmit={event => {event.preventDefault(); void run();}}>
        <p className="muted">Gunakan token login pegawai. Token dan isian hanya digunakan di halaman ini, tanpa disimpan ke browser.</p>
        {endpoint.authenticated && <label>Bearer token pegawai<input type="password" autoComplete="off" required aria-label="Bearer token pegawai" value={token} onChange={event => setToken(event.target.value)}/></label>}
        <div className="api-try-grid">{parameters.map(item => <label key={`${item.in}:${item.name}`}>{item.name} ({item.in}){item.required ? ' *' : ''}<input aria-label={`${item.name} (${item.in})`} required={item.required} value={values[`${item.in}:${item.name}`] ?? ''} onChange={event => setValues({...values, [`${item.in}:${item.name}`]: event.target.value})}/></label>)}</div>
        {endpoint.headers['Idempotency-Key'] && <label>Idempotency-Key<input required value={idempotencyKey} onChange={event => setIdempotencyKey(event.target.value)}/><small className="muted">Gunakan kunci yang sama saat retry transaksi yang sama.</small></label>}
        {endpoint.requestBody && <><label>Content-Type<select aria-label="Content-Type request internal" value={media} onChange={event => setMedia(event.target.value)}>{Object.keys(endpoint.requestBody.content).map(item => <option key={item}>{item}</option>)}</select></label><label>Body JSON<textarea aria-label="Body JSON internal" spellCheck={false} className="api-internal-json" value={body} onChange={event => setBody(event.target.value)}/><small className="muted">Isi field sesuai tab Parameter. Untuk multipart, masukkan field teks di sini dan pilih berkas di bawah.</small></label>{media === 'multipart/form-data' && <><label>Nama field berkas<input value={fileField} onChange={event => setFileField(event.target.value)}/><small className="muted">Contoh attachment atau attachments[] untuk beberapa lampiran.</small></label><label>Berkas<input aria-label="Berkas request internal" type="file" multiple onChange={event => setFiles(Array.from(event.target.files ?? []))}/></label></>}</>}
        <pre className="api-code">{endpoint.method} {url.toString()}</pre>
        {writes && <label className="flex items-start gap-2"><input className="shrink-0" type="checkbox" checked={confirmed} onChange={event => setConfirmed(event.target.checked)}/><span>Saya memahami request ini menjalankan operasi {endpoint.method} pada data akun yang digunakan.</span></label>}
        <div className="flex flex-wrap gap-3"><button type="submit" className="primary" disabled={loading}>{loading ? 'Mengirim...' : 'Jalankan request'}</button>{loading && <button type="button" className="secondary" onClick={() => controller.current?.abort()}>Hentikan menunggu</button>}</div>
        {notice && <p role="alert">{notice}</p>}
        {result && <div className="grid min-w-0 gap-3" aria-live="polite"><h3>Respons <span className={`badge ${result.status < 300 ? 'green' : 'amber'}`}>{result.status}</span></h3><pre className="api-code api-response">{result.text}</pre>{result.fileUrl && <a href={result.fileUrl} download="respons-api" className="secondary justify-self-start">Unduh respons berkas</a>}</div>}
    </form>;
}

export default function InternalApiDocumentation({catalog}: {catalog: InternalApiCatalog}) {
    const [selectedId, setSelectedId] = useState('POST /auth/login');
    const [query, setQuery] = useState('');
    const [method, setMethod] = useState('all');
    const endpoints = catalog.endpoints.filter(item => (method === 'all' || item.method === method) && `${item.summary} ${item.path} ${groups[item.group] ?? item.group}`.toLowerCase().includes(query.toLowerCase()));
    const selected = endpoints.find(item => item.id === selectedId) ?? endpoints[0];
    const grouped = [...new Set(catalog.endpoints.map(item => item.group))].map(key => ({key, label: groups[key] ?? key, items: endpoints.filter(item => item.group === key)})).filter(group => group.items.length);
    const methods = [...new Set(catalog.endpoints.map(item => item.method))].sort();
    return <div className="api-docs-layout api-internal-layout">
        <aside className="panel api-docs-nav"><div className="panel-heading"><div><h2><BookOpen size={19}/>API internal</h2><p className="muted">PWA & APK - {catalog.endpoints.length} operasi</p></div></div><div className="api-internal-filters"><label className="api-internal-search"><Search size={16}/><input aria-label="Cari API internal" placeholder="Cari endpoint..." value={query} onChange={event => setQuery(event.target.value)}/></label><label>Metode<select aria-label="Metode API internal" value={method} onChange={event => setMethod(event.target.value)}><option value="all">Semua metode</option>{methods.map(item => <option key={item}>{item}</option>)}</select></label></div><nav aria-label="Endpoint API internal">{grouped.map(group => <div key={group.key}><h3 className="api-internal-group">{group.label}</h3>{group.items.map(item => <button type="button" key={item.id} aria-current={selected?.id === item.id ? 'true' : undefined} className={`api-docs-endpoint ${selected?.id === item.id ? 'selected' : ''}`} onClick={() => {setSelectedId(item.id);}}><span className={`api-method api-method-${item.method.toLowerCase()}`}>{item.method}</span><span className="min-w-0">{item.summary} {item.is_new && <span className="api-new-badge">Baru</span>}</span></button>)}</div>)}</nav>{!endpoints.length && <p className="p-4 muted" role="status">Tidak ada endpoint yang cocok.</p>}</aside>
        <div className="api-docs-content">{selected ? <InternalEndpointDocumentation key={selected.id} selected={selected} schemas={catalog.schemas}/> : <section className="panel p-6"><p className="muted">Ubah pencarian atau pilihan metode untuk melihat endpoint.</p></section>}</div>
    </div>;
}
