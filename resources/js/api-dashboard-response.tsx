import {DataTable} from './components';
import '../css/dashboard.css';

type Row = Record<string, unknown>;
const record = (value: unknown): value is Row => value !== null && typeof value === 'object' && !Array.isArray(value);
const rows = (value: unknown): Row[] => Array.isArray(value) ? value.filter(record) : [];
const count = (value: unknown) => typeof value === 'number' && Number.isFinite(value) ? value : 0;
const number = new Intl.NumberFormat('id-ID', {maximumFractionDigits: 1});
const display = (value: unknown) => value === null || value === undefined ? '-' : typeof value === 'object' ? JSON.stringify(value) : String(value);
const palette = ['#087d81', '#b36d15', '#617ab0', '#a9b7c6', '#8856b6', '#c13d4e'];
const series = [
    {key: 'late', label: 'Terlambat', color: '#b36d15'},
    {key: 'cuti', label: 'Cuti', color: '#087d81'},
    {key: 'sakit', label: 'Sakit', color: '#8856b6'},
    {key: 'izin', label: 'Izin', color: '#386bb3'},
    {key: 'alpha', label: 'Absent', color: '#c13d4e'},
];
const labels: Record<string, string> = {
    key: 'Kode', label: 'Kategori', count: 'Jumlah', percentage: 'Persentase (%)', date: 'Tanggal', is_holiday: 'Hari libur',
    id: 'ID kantor', name: 'Cabang', total: 'Pegawai', present: 'Hadir', late: 'Terlambat', leave: 'Cuti / sakit / izin', missing: 'Belum absen', present_percentage: 'Kehadiran (%)',
    cuti: 'Cuti', sakit: 'Sakit', izin: 'Izin', alpha: 'Absent',
};
const datasets = [
    {key: 'attendance_composition', title: 'Komposisi kehadiran', type: 'composition'},
    {key: 'leave_composition', title: 'Komposisi jenis cuti', type: 'composition'},
    {key: 'attendance_trend', title: 'Tren kehadiran', type: 'trend'},
    {key: 'branches', title: 'Kehadiran per cabang', type: 'branches'},
];

export function hasDashboardData(body: unknown): boolean {
    return record(body) && record(body.data) && datasets.some(item => Object.hasOwn(body.data as Row, item.key));
}

function ResultTable({items, title}: {items: Row[]; title: string}) {
    const keys = [...new Set(items.flatMap(item => Object.keys(item)))];
    return <div className="api-response-table" role="region" aria-label={`Tabel ${title}`} tabIndex={0}>
        <DataTable headers={keys.map(key => labels[key] ?? key)} empty={items.length === 0} emptyTitle="Tidak ada data" emptyDescription="Tidak ada hasil untuk filter ini.">
            {items.map((item, index) => <tr key={index}>{keys.map(key => <td key={key}>{typeof item[key] === 'boolean' ? item[key] ? 'Ya' : 'Tidak' : display(item[key])}</td>)}</tr>)}
        </DataTable>
    </div>;
}

function CompositionChart({items, title}: {items: Row[]; title: string}) {
    const total = items.reduce((sum, item) => sum + count(item.count), 0);
    let angle = 0;
    const segments = items.map((item, index) => {
        const start = angle;
        angle += count(item.count) / (total || 1) * 100;
        return `${palette[index % palette.length]} ${start}% ${angle}%`;
    });
    return <div className="dashboard-composition !p-0" role="group" aria-label={`Grafik ${title}`}>
        <div className="dashboard-ring">
            <div className="dashboard-ring-fill" aria-hidden="true" style={{background: total ? `conic-gradient(${segments.join(', ')})` : '#eaf0f4'}}/>
            <div className="dashboard-ring-center"><strong>{number.format(total)}</strong><span>{title === 'Komposisi jenis cuti' ? 'Pengajuan' : 'Pegawai'}</span></div>
        </div>
        <ul className="dashboard-legend">{items.map((item, index) => <li key={index}>
            <span className="dashboard-swatch" style={{background: palette[index % palette.length]}}/>
            <span>{display(item.label)}</span><strong>{number.format(count(item.count))} <small>({number.format(total ? count(item.count) / total * 100 : 0)}%)</small></strong>
        </li>)}</ul>
    </div>;
}

function TrendChart({items}: {items: Row[]}) {
    const peak = Math.max(1, ...items.flatMap(item => series.map(entry => count(item[entry.key]))));
    const x = (index: number) => 40 + index * 620 / Math.max(1, items.length - 1);
    const y = (value: unknown) => 155 - count(value) / peak * 135;
    return <div className="space-y-3" role="group" aria-label="Grafik Tren kehadiran">
        <ul className="dashboard-trend-legend">{series.map(entry => <li key={entry.key}><span className="dashboard-swatch" style={{background: entry.color}}/>{entry.label}</li>)}</ul>
        <svg viewBox="0 0 700 185" className="h-52 w-full" role="img" aria-label="Grafik garis tren kehadiran">
            {[0, .5, 1].map(ratio => <g key={ratio}><line x1="40" x2="660" y1={y(peak * ratio)} y2={y(peak * ratio)} className="dashboard-trend-gridline"/><text x="32" y={y(peak * ratio) + 4} textAnchor="end" fontSize="11" fill="#526075">{number.format(peak * ratio)}</text></g>)}
            {series.map(entry => <g key={entry.key}>
                <path className="dashboard-trend-line" stroke={entry.color} d={items.map((item, index) => index === 0 ? `M ${x(index)},${y(item[entry.key])}` : `C ${(x(index - 1) + x(index)) / 2},${y(items[index - 1][entry.key])} ${(x(index - 1) + x(index)) / 2},${y(item[entry.key])} ${x(index)},${y(item[entry.key])}`).join(' ')}/>
                {items.map((item, index) => <circle key={index} cx={x(index)} cy={y(item[entry.key])} r="3" fill={entry.color}><title>{display(item.date)} - {entry.label} {display(item[entry.key])}</title></circle>)}
            </g>)}
            {items.map((item, index) => index % Math.ceil(items.length / 7) === 0 || index === items.length - 1 ? <text key={index} x={x(index)} y="179" textAnchor="middle" fontSize="10" fill={item.is_holiday ? '#c13d4e' : '#526075'}>{display(item.date).slice(5)}</text> : null)}
        </svg>
    </div>;
}

export default function ApiDashboardResponse({body, view}: {body: unknown; view: 'table' | 'chart'}) {
    if (!record(body) || !record(body.data)) return null;
    const data = body.data;
    return <div className="grid min-w-0 gap-6">{datasets.filter(dataset => Object.hasOwn(data, dataset.key)).map(dataset => {
        const payload = data[dataset.key];
        const items = rows(dataset.type === 'composition' && record(payload) ? payload.items : payload);
        return <section key={dataset.key} className="min-w-0 space-y-4" aria-label={`Respons ${dataset.title}`}>
            <h3 className="font-semibold">{dataset.title}</h3>
            {view === 'table' ? <ResultTable items={items} title={dataset.title}/> : items.length === 0 ? <p className="info-line">Tidak ada data untuk filter ini.</p> : dataset.type === 'composition' ? <CompositionChart items={items} title={dataset.title}/> : dataset.type === 'trend' ? <TrendChart items={items}/> : <ol className="dashboard-bars !p-0" aria-label="Grafik kehadiran per cabang">{items.map((item, index) => <li key={index}>
                <div className="dashboard-bar-label"><span>{display(item.name)}</span><strong>{number.format(count(item.present))} hadir ({number.format(count(item.present_percentage))}%)</strong></div>
                <div className="dashboard-bar-track"><div className="dashboard-bar-value" style={{width: `${Math.max(0, Math.min(100, count(item.present_percentage)))}%`}}/></div>
            </li>)}</ol>}
        </section>;
    })}</div>;
}
