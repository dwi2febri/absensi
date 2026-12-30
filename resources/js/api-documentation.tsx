import {useEffect, useRef, useState} from 'react';
import {router, useHttp} from '@inertiajs/react';
import {BookOpen, Check, Copy, Download, KeyRound, Play, ShieldCheck, Trash2} from 'lucide-react';
import ApiDashboardResponse, {hasDashboardData} from './api-dashboard-response';
import {DateControl, SelectControl} from './controls';
import {DataTable, dateTime} from './components';
import '../css/api-documentation.css';

type Token = {app_code?: string | null; id: number; name: string; created_at: string; last_used_at: string | null; expires_at: string | null; revoke_url: string; copy_url?: string; copy_available?: boolean};
type IssuedToken = {app_code?: string | null; id: number; name: string; token: string; expires_at: string | null};
type DashboardDocs = {endpoint: string; defaultDate: string; parameters: Record<string,[string,string]>; sampleResponse: unknown};
type Docs = {offices?: {id: number; name: string; code: string}[]; rateLimit?: number; canConfigureRateLimit?: boolean; rateLimitUrl?: string; dashboardEndpoints?: (DashboardDocs & {id: string; name: string})[]; dashboard?: DashboardDocs; endpoint: string; tokenUrl: string; defaultMonth: string; cutoffDay: number; ability: string; maxRangeDays: number; legend: Record<string,string>; canManageTokens: boolean; tokens: Token[]; parameters: Record<string,[string,string]>; sampleResponse: unknown};

function usageMarkdown(catalog: Docs, selected: Pick<Docs, 'endpoint' | 'parameters' | 'sampleResponse'>, name: string, isBreakdown: boolean): string {
    const endpoints = [{...selected, name}];
    const sections = endpoints.map(item => {
        const url = new URL(item.endpoint);
        if (isBreakdown) {
            url.searchParams.set('period_mode', 'month');
            url.searchParams.set('period_month', catalog.defaultMonth);
        } else {
            url.searchParams.set('date', catalog.dashboard?.defaultDate ?? '2026-12-30');
            if (item.parameters.chart_period) url.searchParams.set('chart_period', 'daily');
        }
        const parameters = Object.entries(item.parameters).map(([key, [type, description]]) =>
            `| ${key} | ${type.replaceAll('|', '\\|')} | ${description.replaceAll('|', '\\|')} |`).join('\n');
        return [
            `## ${item.name}`, '', `GET ${item.endpoint}`, '',
            '| Parameter | Tipe / nilai | Keterangan |', '| --- | --- | --- |', parameters, '',
            '### Contoh request', '', '```bash',
            `curl --get '${url.toString()}' \\`,
            "  --header 'Accept: application/json' \\",
            "  --header 'App: KODE_APLIKASI' \\",
            '  --header "Authorization: Bearer $SEMAR_API_TOKEN"', '```', '',
            '### Contoh respons ilustrasi', '', '```json', JSON.stringify(item.sampleResponse, null, 2), '```', '',
        ].join('\n');
    });
    return [
        `# Panduan API SEMAR - ${name}`, '',
        `Dokumen ini menjelaskan API ${name} untuk dipakai sebagai konteks prompt integrasi SEMAR.`, '',
        '## Autentikasi', '',
        '1. Masuk ke SEMAR sebagai Super Admin atau Admin SDM, buka Dokumentasi API, lalu buat token integrasi.',
        '2. Simpan token pada environment server dengan nama SEMAR_API_TOKEN.',
        '3. Kirim header Accept: application/json, App: KODE_APLIKASI, dan Authorization: Bearer TOKEN_ANDA pada setiap request. Kode App harus cocok dengan kode aplikasi saat token dibuat.',
        `4. Gunakan token dengan izin ${isBreakdown ? 'reports:attendance-breakdown:read' : 'reports:dashboard:read'}.`,
        '5. Gunakan HTTPS untuk domain produksi. Token dapat dicabut melalui menu Autentikasi & token.', '',
        '## Aturan data dan periode', '',
        '- Akses dibatasi role admin, akun aktif, izin token, dan cakupan kantor akun pemilik token.',
        `- Batas endpoint laporan adalah ${catalog.rateLimit ?? 30} request per menit per akun, dibagi untuk seluruh endpoint data SEMAR. Semua endpoint pada panduan memakai GET.`,
        '- Zona waktu bisnis Asia/Jakarta (WIB). Gunakan format tanggal YYYY-MM-DD.',
        ...(isBreakdown ? [
            '- Rekap breakdown memakai cutoff tanggal ' + catalog.cutoffDay + '. Rentang khusus maksimal ' + catalog.maxRangeDays + ' hari dan pagination maksimal 100 pegawai per halaman. Ikuti links.next hingga null.',
            '- daily_codes berisi kode setiap tanggal dan totals berisi total rekap pegawai. Tanggal tanpa kode memakai tanda -.',
        ] : [
            '- date adalah tanggal acuan. Hasil mengikuti cakupan kantor akun pemilik token.',
            ...(selected.parameters.chart_period ? [
                '- chart_period=daily mencakup 7 hari terakhir. monthly mencakup awal bulan hingga date. yearly mencakup awal tahun hingga date.',
                '- Tren tahunan dijumlah per bulan dalam satuan pegawai-hari. Komposisi cuti menghitung pengajuan disetujui yang mencakup periode.',
            ] : ['- Data dihitung pada satu tanggal acuan yang ditentukan melalui date.']),
            '- Lihat struktur data dan satuan pada contoh respons. Persentase memakai field percentage atau present_percentage jika tersedia.',
        ]), '',
        '## Penggunaan dalam prompt', '',
        '```text',
        `Gunakan API ${name} yang didokumentasikan di bawah untuk membuat integrasi sesuai kebutuhan berikut: [ISI KEBUTUHAN].`,
        'Gunakan endpoint, parameter, dan bentuk respons pada dokumen ini. Terapkan pembatasan cakupan akses.',
        'Baca token dari environment SEMAR_API_TOKEN pada backend. Sediakan endpoint backend/proxy untuk frontend.',
        `Tangani kondisi kosong, ${isBreakdown ? 'pagination, ' : ''}status loading, error HTTP, dan 429 sesuai Retry-After. Gunakan zona waktu Asia/Jakarta.`,
        'Gunakan token placeholder selama penulisan kode. Jangan meminta token asli dimasukkan ke dalam prompt, kode frontend, URL, atau log.',
        '```', '',
        '## Penyimpanan token', '',
        'Masukkan token asli melalui konfigurasi environment server. Berkas Markdown ini menggunakan placeholder dan contoh respons ilustrasi. Jangan menempelkan token asli atau data pribadi pegawai ke prompt.', '',
        ...sections,
        '## Status HTTP', '',
        '- 200: berhasil, termasuk hasil kosong.',
        '- 401: token tidak ada, tidak valid, kedaluwarsa, atau dicabut.',
        '- 403: akun nonaktif, role tidak diizinkan, atau izin token tidak sesuai.',
        '- 422: parameter tidak valid, baca field errors.',
        '- 429: batas request tercapai, ulangi sesuai header Retry-After.', '',
        ...(isBreakdown ? ['## Legenda kode rekap', '', ...Object.entries(catalog.legend).map(([key, label]) => `- ${key}: ${label}`), ''] : []),
    ].join('\n');
}

function downloadMarkdown(markdown: string, filename: string) {
    const url = URL.createObjectURL(new Blob([markdown], {type: 'text/markdown;charset=utf-8'}));
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function ApiRateLimitSettings({limit, url}: {limit: number; url: string}) {
    const form = useHttp<{requests_per_minute: number}, {data: {requests_per_minute: number}}>({requests_per_minute: limit});
    const [notice, setNotice] = useState('');
    return <form className="flex flex-wrap items-end gap-3" onSubmit={event => {
        event.preventDefault();
        setNotice('');
        void form.put(url, {
            onSuccess: () => {setNotice('Batas permintaan berhasil disimpan.'); router.reload({only: ['data']});},
            onError: errors => setNotice(Object.values(errors).flat().join(' ')),
            onHttpException: () => {setNotice('Pengaturan belum dapat disimpan. Periksa sesi dan izin akun.'); return false;},
            onNetworkError: () => {setNotice('Koneksi terputus. Coba simpan kembali.'); return false;},
        });
    }}>
        <label className="min-w-0 max-w-xs">Batas permintaan per menit<input aria-label="Batas permintaan per menit" type="number" min={1} max={10000} required value={form.data.requests_per_minute} onChange={event => form.setData('requests_per_minute', event.target.valueAsNumber || 0)}/></label>
        <button type="submit" className="primary" disabled={form.processing}>{form.processing ? 'Menyimpan...' : 'Simpan batas'}</button>
        <p className="basis-full muted">Berlaku per akun untuk seluruh endpoint data SEMAR. Rentang 1 sampai 10.000 permintaan per menit.</p>
        {notice && <p className="basis-full" role="status">{notice}</p>}
    </form>;
}

function CopyTokenButton({item}: {item: Token}) {
    const request = useHttp<Record<string, never>, {data: {token: string}}>({});
    const [status, setStatus] = useState('');
    const [manualToken, setManualToken] = useState('');
    return <div className="grid gap-2"><button type="button" className="secondary" disabled={!item.copy_available || request.processing} title={item.copy_available ? 'Salin token API' : 'Token lama atau kedaluwarsa. Buat token baru agar dapat disalin.'} onClick={() => {
        if (!item.copy_url) return;
        setStatus('');
        void request.post(item.copy_url, {
            onSuccess: response => {if (!navigator.clipboard) {setManualToken(response.data.token); setStatus('Salin manual'); return;} void navigator.clipboard.writeText(response.data.token).then(() => setStatus('Tersalin')).catch(() => {setManualToken(response.data.token); setStatus('Salin manual');});},
            onHttpException: () => {setStatus('Token belum dapat disalin. Periksa masa berlaku dan izin akun.'); return false;},
            onNetworkError: () => {setStatus('Koneksi terputus. Coba lagi.'); return false;},
        });
    }}><Copy size={14}/>{request.processing ? 'Memuat...' : 'Salin token'}</button>{status && <small role="status">{status}</small>}{manualToken && <input aria-label="Token untuk disalin manual" type="text" readOnly value={manualToken} onFocus={event => event.target.select()}/>}</div>;
}

function CopyButton({value, label = 'Salin'}: {value: string; label?: string}) {
    const [state,setState] = useState('');
    useEffect(()=>{if (!state) return; const timer=setTimeout(()=>setState(''),2500); return ()=>clearTimeout(timer);},[state]);
    return <button type="button" className="secondary" onClick={()=>void navigator.clipboard.writeText(value).then(()=>setState('Tersalin')).catch(()=>setState('Salin manual'))}>{state==='Tersalin'?<Check size={14}/>:<Copy size={14}/>} {state||label}</button>;
}

const isRecord = (value: unknown): value is Record<string, unknown> => value !== null && typeof value === 'object' && !Array.isArray(value);
const responseLabels: Record<string, string> = {total:'Pegawai',present:'Hadir',late:'Terlambat',leave:'Cuti / sakit / izin',missing:'Belum absen',present_percentage:'Persentase kehadiran',employee_id:'ID pegawai',nip:'NIP',name:'Pegawai',work_unit:'Unit kerja',office_name:'Kantor',position:'Jabatan',job_level:'Level',employee_status:'Status pegawai',phone:'Nomor telepon',email:'Email',work_days:'Hari kerja',attendance_days:'Kehadiran',absent:'Absent',sakit:'Sakit',cuti:'Cuti',izin:'Izin',unrecorded:'Tanpa kode',late_clock_in:'Late Clock In',early_clock_out:'Early Clock Out',no_clock_in:'No Clock In',no_clock_out:'No Clock Out',holidays:'Hari libur',days_off:'Hari tidak kerja'};
const responseCell = (value: unknown): string => value === null || value === undefined ? '—' : typeof value === 'object' ? JSON.stringify(value) : String(value);

function ResponseTable({body, title = 'Tabel respons rekap breakdown'}: {body: unknown; title?: string}) {
    if (isRecord(body) && isRecord(body.data) && Array.isArray(body.data.branches)) {
        return <ResponseTable body={{data: body.data.branches}} title="Tabel respons kehadiran per cabang"/>;
    }
    if (!isRecord(body) || !Array.isArray(body.data) || !body.data.every(isRecord)) {
        return <p className="info-line">Respons ini tidak berisi daftar data rekap. Pilih JSON untuk melihat detail respons.</p>;
    }
    const rows = body.data;
    const identity = [...new Set(rows.flatMap(row => Object.keys(row).filter(key => !['daily_codes','totals'].includes(key))))];
    const dates = [...new Set(rows.flatMap(row => isRecord(row.daily_codes) ? Object.keys(row.daily_codes) : []))].sort();
    const totals = [...new Set(rows.flatMap(row => isRecord(row.totals) ? Object.keys(row.totals) : []))];
    const pagination = isRecord(body.meta) && isRecord(body.meta.pagination) ? body.meta.pagination : null;
    const offset = pagination && typeof pagination.current_page === 'number' && typeof pagination.per_page === 'number' ? (pagination.current_page - 1) * pagination.per_page : 0;
    return <div className="min-w-0 space-y-3">
        <p className="muted text-sm">{rows.length} pegawai pada halaman ini{pagination ? ` · Halaman ${responseCell(pagination.current_page)} dari ${responseCell(pagination.last_page)} · Total ${responseCell(pagination.total)} pegawai` : ''}.</p>
        <div className="api-response-table" tabIndex={0} role="region" aria-label={title}>
            <DataTable headers={['No',...identity.map(key => responseLabels[key] || key),...dates,...totals.map(key => responseLabels[key] || key)]} empty={!rows.length} emptyTitle="Tidak ada data rekap" emptyDescription="Tidak ada pegawai yang cocok dengan filter pada halaman ini.">
                {rows.map((row,index) => <tr key={index}><td>{offset + index + 1}</td>{identity.map(key => <td key={key}>{responseCell(row[key])}</td>)}{dates.map(date => <td key={date}>{responseCell(isRecord(row.daily_codes) ? row.daily_codes[date] ?? '-' : '-')}</td>)}{totals.map(key => <td key={key}>{responseCell(isRecord(row.totals) ? row.totals[key] : null)}</td>)}</tr>)}
            </DataTable>
        </div>
    </div>;
}

type DocumentationTab = 'overview' | 'breakdown' | 'parameters' | 'response' | 'codes';
const documentationTabs: {id: DocumentationTab; label: string}[] = [
    {id: 'overview', label: 'Panduan penggunaan'},
    {id: 'breakdown', label: 'Coba API'},
    {id: 'parameters', label: 'Parameter'},
    {id: 'response', label: 'Format respons'},
    {id: 'codes', label: 'Kode kehadiran'},
];

export default function ApiDocumentation({data: catalog}: {data: Docs}) {
    const [showAuth, setShowAuth] = useState(false);
    function selectEndpoint(id: string) {setShowAuth(false); setSelectedEndpoint(id);}
    function showMarkdownGuide() {
        setShowAuth(false);
        requestAnimationFrame(() => {
            const guide = document.getElementById('api-markdown-guide');
            guide?.scrollIntoView({block: 'start'});
            guide?.focus({preventScroll: true});
        });
    }
    const [selectedEndpoint, setSelectedEndpoint] = useState('breakdown');
    const isDashboard = selectedEndpoint !== 'breakdown';
    const selectedDashboard = catalog.dashboardEndpoints?.find(item => item.id === selectedEndpoint) ?? catalog.dashboard;
    const data = isDashboard && selectedDashboard ? {...catalog, ...selectedDashboard} : catalog;
    const endpointName = isDashboard ? catalog.dashboardEndpoints?.find(item => item.id === selectedEndpoint)?.name ?? 'Dashboard kehadiran' : 'Rekap breakdown';
    const markdown = usageMarkdown(catalog, data, endpointName, !isDashboard);
    const markdownFilename = `panduan-api-semar-${selectedEndpoint}.md`;
    const tabs = isDashboard ? documentationTabs.filter(tab => tab.id !== 'codes') : documentationTabs;
    const [dashboardDate, setDashboardDate] = useState(catalog.dashboard?.defaultDate ?? '');
    const [chartPeriod, setChartPeriod] = useState('daily');
    const [activeTab,setActiveTab]=useState<DocumentationTab>('overview');
    function panelProps(id: DocumentationTab) {
        return {id: `api-${id}`, role: 'tabpanel', 'aria-labelledby': `api-tab-${id}`, tabIndex: 0, style: {display: !showAuth && activeTab === id ? undefined : 'none'}};
    }
    const [token,setToken]=useState('');
    const [appCode,setAppCode]=useState('');
    const [issued,setIssued]=useState<IssuedToken|null>(null);
    const [notice,setNotice]=useState('');
    const [mode,setMode]=useState('month');
    const [month,setMonth]=useState(data.defaultMonth);
    const [from,setFrom]=useState('');
    const [to,setTo]=useState('');
    const [code,setCode]=useState('');
    const [office,setOffice]=useState('');
    const [search,setSearch]=useState('');
    const [page,setPage]=useState('1');
    const [result,setResult]=useState<{status: number; body: unknown}|null>(null);
    const [responseView,setResponseView]=useState<'json'|'table'|'chart'>('json');
    const [loading,setLoading]=useState(false);
    const controller=useRef<AbortController|null>(null);
    useEffect(()=>()=>controller.current?.abort(),[]);
    useEffect(() => {
        controller.current?.abort();
        setResult(null);
        setNotice('');
        setActiveTab('overview');
    }, [selectedEndpoint]);
    const create=useHttp<{name: string; app_code: string; expires_days: number; unlimited: boolean},{data: IssuedToken}>({name:'',app_code:'',expires_days:30,unlimited:false});
    const revoke=useHttp({});
    const url=new URL(data.endpoint);
    if (isDashboard) {
        url.searchParams.set('date', dashboardDate);
        if (data.parameters.chart_period) url.searchParams.set('chart_period', chartPeriod);
        if (office) url.searchParams.set('office_id', office);
    } else {
    url.searchParams.set('period_mode',mode);
    if(mode==='month') url.searchParams.set('period_month',month);
    else {if(from) url.searchParams.set('from',from); if(to) url.searchParams.set('to',to);}
    if(code) url.searchParams.set('breakdown_code',code);
    if(office) url.searchParams.set('office_id',office);
    if(search) url.searchParams.set('q',search);
    url.searchParams.set('page',page||'1');
    }
    const curl = [
        `curl --get '${url.toString()}'`,
        "  --header 'Accept: application/json'",
        `  --header 'App: ${appCode || 'KODE_APLIKASI'}'`,
        '  --header "Authorization: Bearer $SEMAR_API_TOKEN"',
    ].join(' ' + String.fromCharCode(92) + '\n');
    const javascript=`const response = await fetch(${JSON.stringify(url.toString())}, {\n  headers: {\n    Accept: 'application/json',\n    App: ${JSON.stringify(appCode || 'KODE_APLIKASI')},\n    Authorization: \x60Bearer \x24{process.env.SEMAR_API_TOKEN}\x60,\n  },\n});\nconst result = await response.json();\nif (!response.ok) throw new Error(result.message ?? 'Permintaan gagal');\nconsole.log(result);`;

    async function run() {
        setLoading(true); setNotice(''); setResult(null);
        controller.current?.abort(); controller.current=new AbortController();
        try {
            const response=await fetch(url.toString(),{headers:{Accept:'application/json',...(appCode.trim()?{App:appCode.trim()}:{}),Authorization:`Bearer ${token.trim().replace(/^Bearer\s+/i,'')}`},credentials:'omit',cache:'no-store',signal:controller.current.signal});
            const body=await response.json(); setResult({status:response.status,body});
        } catch(error) {
            if (!(error instanceof DOMException && error.name==='AbortError')) setNotice('Permintaan belum berhasil. Periksa koneksi dan alamat API, lalu coba lagi.');
        } finally {setLoading(false);}
    }

    function createToken(event: React.FormEvent) {
        event.preventDefault(); setNotice('');
        void create.post(data.tokenUrl,{
            onSuccess: response=>{setIssued(response.data);setToken(response.data.token);setAppCode(response.data.app_code ?? '');create.setData('name','');router.reload({only:['data']});},
            onError: errors=>setNotice(Object.values(errors).flat().join(' ')),
            onHttpException: response=>{setNotice(response.status===419?'Sesi berakhir. Muat ulang halaman.':'Token belum dapat dibuat. Periksa izin akun Anda.');return false;},
            onNetworkError: ()=>{setNotice('Koneksi terputus. Token belum dapat ditampilkan.');return false;},
        });
    }

    function revokeToken(item: Token) {
        setNotice('');
        void revoke.delete(item.revoke_url,{
            onSuccess: ()=>{if(issued?.id===item.id){setIssued(null);setToken('');}router.reload({only:['data']});},
            onHttpException: ()=>{setNotice('Token belum dapat dicabut. Muat ulang halaman dan coba lagi.');return false;},
            onNetworkError: ()=>{setNotice('Koneksi terputus. Periksa daftar token sebelum mencoba lagi.');return false;},
        });
    }

    return <div className="api-docs-layout">
        <aside className="panel api-docs-nav"><div className="panel-heading"><div><h2><BookOpen size={18}/> SEMAR Data API</h2><p>Daftar API tersedia</p></div></div><nav aria-label="Daftar API"><button type="button" className={`api-docs-endpoint ${showAuth ? 'selected' : ''}`} aria-current={showAuth ? 'true' : undefined} onClick={() => setShowAuth(true)}><KeyRound size={16}/><span>Autentikasi &amp; token</span></button><button type="button" aria-current={!showAuth && !isDashboard ? 'true' : undefined} className={`api-docs-endpoint ${!showAuth && !isDashboard ? 'selected' : ''}`} onClick={()=>selectEndpoint('breakdown')}><span className="api-method">GET</span><span>Rekap breakdown</span></button>{catalog.dashboard && <button type="button" aria-current={!showAuth && selectedEndpoint === 'dashboard' ? 'true' : undefined} className={`api-docs-endpoint ${!showAuth && selectedEndpoint === 'dashboard' ? 'selected' : ''}`} onClick={()=>selectEndpoint('dashboard')}><span className="api-method">GET</span><span>Dashboard kehadiran</span></button>}{catalog.dashboardEndpoints?.map(item => <button type="button" key={item.id} aria-current={!showAuth && selectedEndpoint === item.id ? 'true' : undefined} className={`api-docs-endpoint ${!showAuth && selectedEndpoint === item.id ? 'selected' : ''}`} onClick={() => selectEndpoint(item.id)}><span className="api-method">GET</span><span>{item.name}</span></button>)}</nav><div className="api-docs-nav-note"><button type="button" className="text-button" onClick={showMarkdownGuide}><BookOpen size={15}/>Panduan Markdown</button><span className="badge teal">v1</span><p>{1 + (catalog.dashboard ? 1 : 0) + (catalog.dashboardEndpoints?.length ?? 0)} endpoint data tersedia</p></div></aside>
        <div className="api-docs-content">
            {!showAuth && <div className="min-w-0"><h2 className="mb-3 text-base font-semibold">{endpointName}</h2><div className="tabs mb-0 flex-wrap gap-x-1 gap-y-0" role="tablist" aria-label={`Dokumentasi API ${endpointName}`} onKeyDown={event=>{
                if (!['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) {return;}
                event.preventDefault();
                const index=tabs.findIndex(tab=>`api-tab-${tab.id}`===(event.target as HTMLElement).closest('[role="tab"]')?.id);
                const next=event.key==='Home'?0:event.key==='End'?tabs.length-1:(index+(event.key==='ArrowRight'?1:-1)+tabs.length)%tabs.length;
                setActiveTab(tabs[next].id);
                document.getElementById(`api-tab-${tabs[next].id}`)?.focus();
            }}>{tabs.map(tab=><button type="button" key={tab.id} id={`api-tab-${tab.id}`} role="tab" aria-selected={activeTab===tab.id} aria-controls={`api-${tab.id}`} tabIndex={activeTab===tab.id?0:-1} className={activeTab===tab.id?'active':''} onClick={()=>setActiveTab(tab.id)}>{tab.label}</button>)}</div></div>}
            {notice&&<div className="error notice" role="alert">{notice}</div>}
            <section className="panel" {...panelProps('overview')}><div className="panel-heading"><div><h2>Dokumentasi API SEMAR</h2><p className="muted">{isDashboard ? 'Komposisi kehadiran, komposisi jenis cuti, tren, dan tabel kehadiran per cabang.' : 'Ambil data rekap kehadiran SEMAR untuk integrasi aplikasi Anda.'}</p></div><ShieldCheck size={23}/></div><div className="api-docs-body"><div className="api-docs-facts"><div><small>Format data</small><strong>JSON</strong></div><div><small>Zona waktu</small><strong>Asia/Jakarta (WIB)</strong></div><div><small>Batas permintaan</small><strong>{catalog.rateLimit ?? 30} kali / menit</strong></div></div>{catalog.canConfigureRateLimit && catalog.rateLimitUrl && <ApiRateLimitSettings limit={catalog.rateLimit ?? 30} url={catalog.rateLimitUrl}/>}<ol className="api-docs-steps"><li>Buat token baca-saja pada menu Autentikasi &amp; token, lalu simpan token untuk aplikasi integrasi.</li><li>Kirim <code>App: KODE_APLIKASI</code> sesuai token dan <code>Authorization: Bearer TOKEN_ANDA</code>.</li><li>{isDashboard ? 'Pilih tanggal acuan, periode grafik, dan filter kantor.' : <>Pilih periode dan filter, lalu ambil halaman berikutnya melalui <code>links.next</code>.</>}</li></ol><p className="muted">{isDashboard ? 'Komposisi kehadiran dan cabang mengikuti tanggal acuan. Komposisi cuti dan tren mengikuti periode. Harian mencakup 7 hari terakhir, bulanan sejak awal bulan, tahunan sejak awal tahun. Tren tahunan berisi jumlah pegawai-hari per bulan.' : <>Data mengikuti perhitungan rekap breakdown pada Laporan Kehadiran dan cakupan kantor akun pemilik token. Periode bulanan memakai cutoff tanggal {data.cutoffDay}.</>}</p></div></section>
            <section className="panel" id="api-auth" style={{display: showAuth ? undefined : 'none'}} aria-labelledby="api-auth-title"><div className="panel-heading"><div><h2 id="api-auth-title">Autentikasi & token</h2><p className="muted">Token baru dipasangkan dengan kode aplikasi App. Token lama tanpa kode aplikasi tetap bisa dipakai dengan Bearer token. Buat token baru jika token lama belum memiliki izin dashboard.</p></div><KeyRound size={21}/></div><div className="api-docs-body"><pre className="api-code"><code>Accept: application/json{'\n'}App: KODE_APLIKASI{'\n'}Authorization: Bearer TOKEN_ANDA</code></pre>
                {data.canManageTokens?<><form className="api-token-form" onSubmit={createToken}><label>Nama integrasi<input required maxLength={80} placeholder="Contoh: Dashboard internal" value={create.data.name} onChange={event=>create.setData('name',event.target.value)}/></label><label>Kode aplikasi (App)<input required pattern="[a-zA-Z0-9][a-zA-Z0-9_-]*" maxLength={80} placeholder="Contoh: dashboard_sdm" value={create.data.app_code} onChange={event=>create.setData('app_code',event.target.value)}/></label><label>Masa berlaku (hari)<input required={!create.data.unlimited} disabled={create.data.unlimited} type="number" min={1} max={90} placeholder={create.data.unlimited?'Unlimited':undefined} value={create.data.unlimited?'':create.data.expires_days} onChange={event=>create.setData('expires_days',Number(event.target.value))}/></label><button type="submit" className="primary" disabled={create.processing}>{create.processing?'Membuat...':'Buat token'}</button><label className="api-token-unlimited"><input type="checkbox" checked={create.data.unlimited} onChange={event=>create.setData('unlimited',event.target.checked)}/><span>Tanpa kedaluwarsa (unlimited)</span></label></form>
                {issued&&<div className="api-issued-token" role="status"><strong>Token berhasil dibuat</strong><p>Token tersimpan terenkripsi dan dapat disalin dari tabel token. {issued.expires_at?`Berlaku hingga ${dateTime(issued.expires_at)} WIB.`:'Tanpa kedaluwarsa, berlaku sampai dicabut manual.'}</p><div className="api-token-copy"><input aria-label="Token baru" type="password" readOnly autoComplete="off" value={issued.token}/><CopyButton value={issued.token} label="Salin token"/></div></div>}
                <p className="muted">Token di bawah hanya milik akun Anda. Pencabutan token menghentikan akses integrasi yang menggunakannya. Token lama yang hanya tersimpan sebagai hash perlu dibuat ulang agar dapat disalin.</p></>:<p className="info-line">Pembuatan dan pencabutan token tersedia untuk Super Admin dan Admin SDM.</p>}
            </div>{data.canManageTokens&&<DataTable headers={['Integrasi','App','Terakhir dipakai','Berlaku sampai','Salin token','Tindakan']} empty={!data.tokens.length} emptyTitle="Belum ada token integrasi" emptyDescription="Buat token untuk mulai menggunakan API.">{data.tokens.map(item=><tr key={item.id}><td>{item.name}</td><td>{item.app_code || 'Legacy'}</td><td>{dateTime(item.last_used_at ?? undefined)}</td><td>{item.expires_at?dateTime(item.expires_at):'Tanpa kedaluwarsa'}</td><td><CopyTokenButton item={item}/></td><td><button type="button" className="secondary" disabled={revoke.processing} onClick={()=>revokeToken(item)}><Trash2 size={14}/>Cabut</button></td></tr>)}</DataTable>}</section>
            <section className="panel" {...panelProps('breakdown')}><div className="panel-heading"><div><h2><span className="api-method">GET</span> {endpointName}</h2><p className="muted">{isDashboard ? 'Data grafik dan ringkasan cabang untuk dashboard integrasi.' : 'Identitas pegawai, kode kehadiran per tanggal, dan total rekap.'}</p></div></div><div className="api-docs-body"><div className="api-endpoint"><code>{data.endpoint}</code><CopyButton value={data.endpoint}/></div><h3>Coba permintaan</h3><label>Kode aplikasi (App)<input value={appCode} maxLength={80} placeholder="Kode aplikasi token, kosongkan untuk token lama" onChange={event=>setAppCode(event.target.value)}/></label><label>Bearer token<input type="password" autoComplete="off" spellCheck={false} placeholder="Tempel token integrasi Anda" value={token} onChange={event=>setToken(event.target.value)}/></label><p className="muted">Token hanya digunakan dari halaman ini dan tidak disimpan di browser.</p>
                {isDashboard ? <div className="api-try-grid"><label>Tanggal acuan<DateControl required label="Tanggal acuan API dashboard" value={dashboardDate} onChange={setDashboardDate}/></label>{data.parameters.chart_period && <label>Periode grafik<select aria-label="Periode grafik" value={chartPeriod} onChange={event=>setChartPeriod(event.target.value)}><option value="daily">Harian</option><option value="monthly">Bulanan</option><option value="yearly">Tahunan</option></select></label>}<label>Kantor (opsional)<SelectControl label="Kantor API" value={office} onChange={value=>setOffice(String(value))} options={[{value:'',label:'Semua kantor'},...(catalog.offices ?? []).map(item=>({value:String(item.id),label:`${item.code} - ${item.name}`}))]}/></label></div> : <>
                <div className="api-try-grid"><label>Periode<select value={mode} onChange={event=>setMode(event.target.value)}><option value="month">Bulan rekap (cutoff)</option><option value="range">Rentang tanggal</option></select></label>{mode==='month'?<label>Bulan rekap<input type="month" value={month} onChange={event=>setMonth(event.target.value)}/></label>:<><label>Dari tanggal<input type="date" value={from} onChange={event=>setFrom(event.target.value)}/></label><label>Sampai tanggal<input type="date" value={to} onChange={event=>setTo(event.target.value)}/></label></>}<label>Kantor (opsional)<SelectControl label="Kantor API" value={office} onChange={value=>setOffice(String(value))} options={[{value:'',label:'Semua kantor'},...(catalog.offices ?? []).map(item=>({value:String(item.id),label:`${item.code} - ${item.name}`}))]}/></label><label>Kode kehadiran<select value={code} onChange={event=>setCode(event.target.value)}><option value="">Semua kode</option>{Object.entries(data.legend).map(([key,label])=><option key={key} value={key}>{key} - {label}</option>)}</select></label><label>Nama pegawai<input value={search} onChange={event=>setSearch(event.target.value)}/></label><label>Halaman<input type="number" min={1} value={page} onChange={event=>setPage(event.target.value)}/></label></div>
                </>}
                <div className="api-request-actions"><button type="button" className="primary" disabled={loading||!token.trim()||(isDashboard ? !dashboardDate : mode==='month'?!month:!from||!to)} onClick={()=>void run()}><Play size={15}/>{loading?'Memuat...':'Jalankan request'}</button><CopyButton value={url.toString()} label="Salin URL"/></div>
                <details open><summary>Contoh cURL</summary><CopyButton value={curl}/><pre className="api-code"><code>{curl}</code></pre></details><details><summary>Contoh JavaScript (server)</summary><CopyButton value={javascript}/><pre className="api-code"><code>{javascript}</code></pre></details>
                {result&&<div aria-live="polite" className="min-w-0 space-y-3"><div className="api-request-actions"><strong>Respons</strong><span className={`badge ${result.status<400?'green':'red'}`}>{result.status}</span><div className="segmented" role="group" aria-label="Tampilan respons API"><button type="button" className={responseView==='json'?'selected':''} aria-pressed={responseView==='json'} onClick={()=>setResponseView('json')}>JSON</button><button type="button" className={responseView==='table'?'selected':''} aria-pressed={responseView==='table'} onClick={()=>setResponseView('table')}>Tabel</button>{hasDashboardData(result.body) && <button type="button" className={responseView==='chart'?'selected':''} aria-pressed={responseView==='chart'} onClick={()=>setResponseView('chart')}>Grafik</button>}</div><CopyButton value={JSON.stringify(result.body,null,2)} label="Salin respons"/></div>{responseView!=='json' && hasDashboardData(result.body)?<ApiDashboardResponse body={result.body} view={responseView==='chart'?'chart':'table'}/>:responseView==='table'?<ResponseTable body={result.body}/>:<pre className="api-code api-response"><code>{JSON.stringify(result.body,null,2)}</code></pre>}</div>}
            </div></section>
            <section className="panel" {...panelProps('parameters')}><div className="panel-heading"><div><h2>Parameter query</h2><p className="muted">{isDashboard ? 'Seluruh hasil mengikuti cakupan kantor akun. API dashboard mengembalikan semua cabang yang diizinkan dalam satu respons.' : <>Rentang khusus maksimal {data.maxRangeDays} hari, dengan batas 100 pegawai per halaman.</>}</p></div></div><DataTable headers={['Parameter','Tipe / nilai','Keterangan']}>{Object.entries(data.parameters).map(([name,[type,description]])=><tr key={name}><td><code>{name}</code></td><td>{type}</td><td>{description}</td></tr>)}</DataTable></section>
            <section className="panel" {...panelProps('response')}><div className="panel-heading"><h2>Format respons</h2></div><div className="api-docs-body">{isDashboard ? <><p><code>data.attendance_composition</code> berisi total pegawai, persentase hadir, dan kategori status pada tanggal acuan.</p><p><code>data.leave_composition</code> berisi jumlah pengajuan yang disetujui per jenis cuti dalam periode. <code>data.attendance_trend</code> berisi late, cuti, sakit, izin, alpha per tanggal atau bulan. <code>alpha</code> adalah Absent pada dashboard.</p><p><code>data.branches</code> berisi id, name, total, present, late, leave, missing, dan present_percentage per cabang. <code>meta</code> menjelaskan tanggal, periode, zona waktu, dan satuan data.</p></> : <><p><code>data</code> berisi pegawai pada halaman ini, <code>daily_codes</code> berisi kode setiap tanggal, dan <code>totals</code> berisi jumlah hari/kejadian rekap. Tanggal tanpa kode ditulis <code>-</code>.</p><p><code>meta</code> berisi periode efektif, daftar tanggal, legenda kode, dan pagination. <code>links.next</code> bernilai null pada halaman terakhir.</p></>}<p className="muted">Contoh respons memakai data ilustrasi.</p><pre className="api-code api-response"><code>{JSON.stringify(data.sampleResponse,null,2)}</code></pre><h3>Status HTTP</h3><dl className="api-status-list"><dt>200</dt><dd>Berhasil, termasuk jika hasil filter kosong.</dd><dt>401</dt><dd>Token tidak ada, tidak valid, kedaluwarsa, atau sudah dicabut.</dd><dt>403</dt><dd>Akun tidak aktif, bukan admin, atau token tidak memiliki izin endpoint ini.</dd><dt>422</dt><dd>Parameter tidak valid. Detail tersedia pada field errors.</dd><dt>429</dt><dd>Batas permintaan tercapai. Ulangi sesuai header Retry-After.</dd></dl></div></section>
            <section className="panel" {...panelProps('codes')}><div className="panel-heading"><h2>Legenda kode kehadiran</h2></div><DataTable headers={['Kode','Keterangan']}>{Object.entries(data.legend).map(([code,label])=><tr key={code}><td><code>{code}</code></td><td>{label}</td></tr>)}</DataTable></section>
            <section className="panel" id="api-markdown-guide" style={{display: showAuth ? 'none' : undefined}} tabIndex={-1} aria-labelledby="api-markdown-title">
                <div className="panel-heading flex-wrap gap-3"><div><h2 id="api-markdown-title">Panduan penggunaan Markdown</h2><p>{endpointName} &mdash; panduan dan contoh prompt integrasi.</p></div><button type="button" className="primary" onClick={() => downloadMarkdown(markdown, markdownFilename)}><Download size={16}/>Unduh .md</button></div>
                <div className="api-docs-body"><p>Lampirkan berkas ini ke prompt untuk membantu membuat integrasi. Isi token asli melalui environment server.</p><div><CopyButton value={markdown} label="Salin Markdown"/></div><details><summary>Lihat isi Markdown</summary><pre className="api-code api-response"><code>{markdown}</code></pre></details></div>
            </section>
        </div>
    </div>;
}
