import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useId, useState } from 'react';
import { Empty, Pagination } from './components';
import { SelectControl } from './controls';

type BreakdownRow = {employee_id: number; daily_codes: Record<string, string>; [key: string]: string | number | Record<string, string>};
type Breakdown = {
    dates: Record<string, {day: string; month: string; highlight: string | null; label: string}>;
    identity: Record<string, string>;
    totals: Record<string, string>;
    legend: Record<string, string>;
};

export default function AttendanceBreakdown({data, rows, from, to, cutoff, singleCode, onCodeModeChange}: {
    data: Breakdown;
    rows: {data: BreakdownRow[]; from: number | null; total: number};
    from: string; to: string; cutoff: number;
    singleCode: boolean; onCodeModeChange: (single: boolean) => void;
}) {
    const [legendCollapsed, setLegendCollapsed] = useState(false);
    const [pinnedColumn, setPinnedColumn] = useState('');
    const legendId = useId();
    const dates = Object.entries(data.dates);
    const identity = Object.entries(data.identity);
    const pinOptions = [{value: '', label: 'Tanpa kunci'}, {value: 'number', label: 'No'}, ...identity.map(([value, label]) => ({value, label}))];
    const totals = Object.entries(data.totals);
    const months = new Map<string, number>();
    for (const [, date] of dates) months.set(date.month, (months.get(date.month) ?? 0) + 1);

    const formatDate = new Intl.DateTimeFormat('id-ID', {day: 'numeric', month: 'short', year: 'numeric', timeZone: 'Asia/Jakarta'});
    const periodLabel = [from, to].map(date => formatDate.format(new Date(date + 'T00:00:00+07:00'))).join(' – ');
    const pinnedClass = 'sticky left-0 z-10 max-w-[min(16rem,55vw)] whitespace-normal wrap-anywhere shadow-[2px_0_4px_#0f172a24]';
    const pinnedHeader = (key: string) => pinnedColumn === key ? pinnedClass + ' bg-slate-100!' : undefined;
    const pinnedCell = (key: string) => pinnedColumn === key ? pinnedClass + ' bg-white! group-hover:bg-slate-50!' : undefined;

    return <div className={`grid items-start gap-4 ${legendCollapsed ? 'xl:grid-cols-[minmax(0,1fr)_3rem]' : 'xl:grid-cols-[minmax(0,1fr)_17rem]'}`}>
        <section className="panel min-w-0">
        <div className="panel-heading flex-wrap gap-3">
            <h2>Rekap breakdown</h2>
            <div className="flex flex-wrap items-center gap-3">
                <label className="flex flex-wrap items-center gap-2">
                    <span className="muted text-xs">Kunci kolom</span>
                    <span className="w-38"><SelectControl label="Kunci kolom" value={pinnedColumn} options={pinOptions} onChange={setPinnedColumn}/></span>
                </label>
            <div className="segmented" role="group" aria-label="Tampilan kode kehadiran">
                <button type="button" className={singleCode ? 'selected' : ''} aria-pressed={singleCode} onClick={() => !singleCode && onCodeModeChange(true)}>Satu kode</button>
                <button type="button" className={!singleCode ? 'selected' : ''} aria-pressed={!singleCode} onClick={() => singleCode && onCodeModeChange(false)}>Semua kode</button>
            </div>
            </div>
        </div>
        <div className="table-scroll" role="region" tabIndex={0} aria-label="Rekap kehadiran per tanggal">
            <table className="whitespace-nowrap">
                <thead>
                    <tr>
                        <th rowSpan={2} scope="col" className={pinnedHeader('number')}>No</th>
                        {identity.map(([key, label]) => <th key={key} rowSpan={2} scope="col" className={pinnedHeader(key)}>{label}</th>)}
                        {[...months].map(([month, count]) => <th key={month} colSpan={count} scope="colgroup" className="text-center!">{month}</th>)}
                        <th colSpan={totals.length} scope="colgroup" className="text-center!">Total (hari)</th>
                    </tr>
                    <tr>
                        {dates.map(([date, item]) => <th key={date} scope="col" title={item.label} className="text-center!" style={{backgroundColor: item.highlight ?? undefined}}>{item.day}</th>)}
                        {totals.map(([key, label]) => <th key={key} scope="col" className="text-center!">{label}</th>)}
                    </tr>
                </thead>
                <tbody>
                    {rows.data.map((employee, index) => <tr key={employee.employee_id} className="group">
                        <td className={pinnedCell('number')}>{(rows.from ?? 1) + index}</td>
                        {identity.map(([key]) => <td key={key} className={pinnedCell(key)}>{String(employee[key] || '—')}</td>)}
                        {dates.map(([date, item]) => {
                            const code = employee.daily_codes[date];
                            return <td key={date} className="text-center!" style={{backgroundColor: item.highlight ?? undefined}} title={code?.split('/').map(value => data.legend[value]).join(' · ')}>{code ?? '—'}</td>;
                        })}
                        {totals.map(([key]) => <td key={key} className="text-center!">{Number(employee[key])}</td>)}
                    </tr>)}
                </tbody>
            </table>
            {!rows.data.length && <Empty title="Belum ada kehadiran pada periode ini" description="Coba periode atau kantor lain."/>}
        </div>
        <Pagination rows={rows}/>
        </section>
        <aside className={`panel ${legendCollapsed ? 'order-first justify-self-end p-1 xl:order-none xl:justify-self-stretch' : 'p-4'}`} aria-label="Periode dan legenda Rekap breakdown">
            <div className={`flex items-center ${legendCollapsed ? 'justify-center' : 'justify-between gap-2'}`}>
                {!legendCollapsed && <h3>Periode absensi</h3>}
                <button type="button" className="icon-button shrink-0" aria-controls={legendId} aria-expanded={!legendCollapsed}
                    aria-label={legendCollapsed ? 'Buka panel periode dan legenda' : 'Lipat panel periode dan legenda ke kanan'}
                    title={legendCollapsed ? 'Buka periode dan legenda' : 'Lipat panel ke kanan'}
                    onClick={() => setLegendCollapsed(collapsed => !collapsed)}>
                    {legendCollapsed ? <ChevronLeft size={18} aria-hidden="true"/> : <ChevronRight size={18} aria-hidden="true"/>}
                </button>
            </div>
            <div id={legendId} className={legendCollapsed ? 'hidden' : undefined}>
            <p className="mt-1 text-sm font-medium">{periodLabel}</p>
            <p className="muted mt-1 text-xs">Cutoff tanggal {cutoff} setiap bulan</p>
            <div className="mt-4 border-t border-slate-200 pt-3">
                <h3 className="text-sm!">Legenda kode</h3>
                <dl className="mt-3 grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-2 text-xs">
                    {Object.entries(data.legend).map(([code, label]) => <div className="contents" key={code}>
                        <dt className="self-start justify-self-start rounded bg-slate-100 px-1.5 py-0.5 font-semibold text-slate-700">{code}</dt>
                        <dd className="self-center leading-snug">{label}</dd>
                    </div>)}
                </dl>
            </div>
            </div>
        </aside>
    </div>;
}
