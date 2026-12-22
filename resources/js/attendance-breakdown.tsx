import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useId, useLayoutEffect, useRef, useState } from 'react';
import { Empty, Pagination } from './components';
import { SelectControl } from './controls';

type BreakdownRow = {employee_id: number; daily_codes: Record<string, string>; [key: string]: string | number | Record<string, string>};
type Breakdown = {
    dates: Record<string, {day: string; month: string; highlight: string | null; label: string}>;
    identity: Record<string, string>;
    totals: Record<string, string>;
    legend: Record<string, string>;
    colors: Record<'present' | 'absent' | 'late' | 'other' | 'empty' | 'even' | 'odd', string>;
};

export default function AttendanceBreakdown({data, rows, from, to, cutoff, singleCode, onCodeModeChange, selectedCode, onCodeChange}: {
    data: Breakdown;
    rows: {data: BreakdownRow[]; from: number | null; total: number};
    from: string; to: string; cutoff: number;
    singleCode: boolean; onCodeModeChange: (single: boolean) => void;
    selectedCode: string; onCodeChange: (code: string) => void;
}) {
    const [legendCollapsed, setLegendCollapsed] = useState(false);
    const [pinnedCount, setPinnedCount] = useState(0);
    const tableRef = useRef<HTMLTableElement>(null);
    const legendId = useId();
    const dates = Object.entries(data.dates);
    const columns = [['number', 'No'], ...Object.entries(data.identity)];
    const totals = Object.entries(data.totals);
    const months = new Map<string, number>();
    for (const [, date] of dates) months.set(date.month, (months.get(date.month) ?? 0) + 1);

    const formatDate = new Intl.DateTimeFormat('id-ID', {day: 'numeric', month: 'short', year: 'numeric', timeZone: 'Asia/Jakarta'});
    const periodLabel = [from, to].map(date => formatDate.format(new Date(date + 'T00:00:00+07:00'))).join(' – ');
    useLayoutEffect(() => {
        const table = tableRef.current;
        if (!table || pinnedCount === 0) return;

        const headers = Array.from(table.querySelectorAll('thead [data-breakdown-column]')).slice(0, pinnedCount);
        const updateOffsets = () => {
            const cssWidth = Number.parseFloat(getComputedStyle(table).width);
            const renderedWidth = table.getBoundingClientRect().width;
            if (!(cssWidth > 0 && renderedWidth > 0)) return;

            const cssScale = cssWidth / renderedWidth;
            const widths = headers.map(header => header.getBoundingClientRect().width);
            let left = 0;
            widths.forEach((width, index) => {
                table.style.setProperty(`--breakdown-left-${index}`, `${left * cssScale}px`);
                left += width;
            });
        };

        updateOffsets();
        const observer = new ResizeObserver(updateOffsets);
        headers.forEach(header => observer.observe(header, {box: 'border-box'}));
        return () => observer.disconnect();
    }, [data.identity, pinnedCount]);

    const pinnedProps = (index: number, heading: boolean) => {
        if (index >= pinnedCount) return {};

        return {
            className: [
                'sticky z-10 px-2!',
                heading ? 'bg-slate-100!' : 'bg-[var(--breakdown-row)]!',
                index === pinnedCount - 1 ? 'shadow-[2px_0_4px_#0f172a24]' : '',
            ].join(' '),
            style: {left: `var(--breakdown-left-${index}, 0px)`},
        };
    };

    const columnText = (text: string | number, index: number) => index < pinnedCount
        ? <span className="block truncate" title={String(text)} style={{maxWidth: `min(16rem, calc(80cqw / ${pinnedCount} - 1rem))`}}>{text}</span>
        : text;

    return <div className={`grid items-start gap-4 ${legendCollapsed ? 'xl:grid-cols-[minmax(0,1fr)_3rem]' : 'xl:grid-cols-[minmax(0,1fr)_17rem]'}`}>
        <section className="panel min-w-0">
        <div className="panel-heading flex-wrap gap-3">
            <h2>Rekap breakdown</h2>
            <label className="grid min-w-56 gap-1 text-xs">Kode kehadiran
                <SelectControl label="Kode kehadiran" value={selectedCode} onChange={onCodeChange}
                    options={[{value: '', label: 'Semua kode kehadiran'}, ...Object.entries(data.legend).map(([code, label]) => ({value: code, label: `${code} · ${label}`}))]}/>
            </label>
            <div className="segmented" role="group" aria-label="Tampilan kode kehadiran">
                <button type="button" className={singleCode ? 'selected' : ''} aria-pressed={singleCode} onClick={() => !singleCode && onCodeModeChange(true)}>Satu kode</button>
                <button type="button" className={!singleCode ? 'selected' : ''} aria-pressed={!singleCode} onClick={() => singleCode && onCodeModeChange(false)}>Semua kode</button>
            </div>
            <fieldset className="w-full min-w-0">
                <legend className="muted mb-1 text-xs">Kunci kolom sampai</legend>
                <div className="flex flex-wrap gap-x-4 gap-y-2">
                    {columns.map(([key, label], index) => <label key={key} className="checkbox-field cursor-pointer">
                        <input type="checkbox" checked={index < pinnedCount}
                            onChange={event => setPinnedCount(event.target.checked ? index + 1 : index)}/>
                        {label}
                    </label>)}
                </div>
            </fieldset>
        </div>
        <div className="table-scroll [container-type:inline-size]" role="region" tabIndex={0} aria-label="Rekap kehadiran per tanggal">
            <table ref={tableRef} className="border-separate! border-spacing-0 whitespace-nowrap">
                <thead>
                    <tr>
                        {columns.map(([key, label], index) => <th key={key} rowSpan={2} scope="col" data-breakdown-column {...pinnedProps(index, true)}>{columnText(label, index)}</th>)}
                        {[...months].map(([month, count]) => <th key={month} colSpan={count} scope="colgroup" className="text-center!">{month}</th>)}
                        <th colSpan={totals.length} scope="colgroup" className="text-center!">Total (hari)</th>
                    </tr>
                    <tr>
                        {dates.map(([date, item]) => <th key={date} scope="col" title={item.label} className="text-center!" style={{backgroundColor: item.highlight ?? undefined}}>{item.day}</th>)}
                        {totals.map(([key, label]) => <th key={key} scope="col" className="text-center!">{label}</th>)}
                    </tr>
                </thead>
                <tbody>
                    {rows.data.map((employee, index) => <tr key={employee.employee_id} className="group" style={{'--breakdown-row': index % 2 ? data.colors.even : data.colors.odd, backgroundColor: index % 2 ? data.colors.even : data.colors.odd} as React.CSSProperties}>
                        {columns.map(([key], columnIndex) => {
                            const text = key === 'number' ? (rows.from ?? 1) + index : String(employee[key] || '—');
                            return <td key={key} {...pinnedProps(columnIndex, false)}>{columnText(text, columnIndex)}</td>;
                        })}
                        {dates.map(([date]) => {
                            const code = employee.daily_codes[date];
                            const codes = code?.split('/') ?? [];
                            const color = codes.includes('A') ? 'absent' : codes.includes('LI') ? 'late' : codes.includes('H') ? 'present' : code ? 'other' : 'empty';
                            return <td key={date} className="text-center!" style={{backgroundColor: data.colors[color]}} title={codes.map(value => data.legend[value]).join(' · ')}>{code ?? '—'}</td>;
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
