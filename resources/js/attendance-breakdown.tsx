import { ChevronLeft, ChevronRight, SlidersHorizontal, X } from 'lucide-react';
import { useId, useLayoutEffect, useRef, useState } from 'react';
import { Empty, Pagination } from './components';

type BreakdownRow = {employee_id: number; daily_codes: Record<string, string>; [key: string]: string | number | Record<string, string>};
type Breakdown = {
    dates: Record<string, {day: string; month: string; highlight: string | null; label: string}>;
    identity: Record<string, string>;
    totals: Record<string, string>;
    legend: Record<string, string>;
    colors: Record<'present' | 'absent' | 'late' | 'other' | 'empty' | 'even' | 'odd', string>;
};

type ColumnSettings = {hidden: string[]; pinned: string[]};
const settingsKey = 'siabsen.attendance.breakdown.columns.v1';

function readColumnSettings(): ColumnSettings {
    try {
        const saved: unknown = JSON.parse(window.localStorage.getItem(settingsKey) ?? 'null');
        if (saved && typeof saved === 'object' && 'hidden' in saved && 'pinned' in saved
            && Array.isArray(saved.hidden) && Array.isArray(saved.pinned)) {
            return {hidden: saved.hidden.filter((key): key is string => typeof key === 'string'), pinned: saved.pinned.filter((key): key is string => typeof key === 'string')};
        }
    } catch {
        // Browser storage can be unavailable.
    }
    return {hidden: [], pinned: []};
}

export default function AttendanceBreakdown({data, rows, from, to, cutoff, singleCode, onCodeModeChange}: {
    data: Breakdown;
    rows: {data: BreakdownRow[]; from: number | null; total: number};
    from: string; to: string; cutoff: number | null;
    singleCode: boolean; onCodeModeChange: (single: boolean) => void;
}) {
    const [legendCollapsed, setLegendCollapsed] = useState(false);
    const [columnSettings, setColumnSettings] = useState<ColumnSettings>(readColumnSettings);
    const tableRef = useRef<HTMLTableElement>(null);
    const settingsRef = useRef<HTMLDialogElement>(null);
    const settingsContentRef = useRef<HTMLDivElement>(null);
    const settingsTitleId = useId();
    const legendId = useId();
    const identityColumns = [['number', 'No'], ...Object.entries(data.identity)];
    const columns = identityColumns.filter(([key]) => !columnSettings.hidden.includes(key));
    const pinnedColumns = columns.filter(([key]) => columnSettings.pinned.includes(key));
    const pinnedCount = pinnedColumns.length;
    const dates = columnSettings.hidden.includes('attendance_dates') ? [] : Object.entries(data.dates);
    const totals = Object.entries(data.totals).filter(([key]) => !columnSettings.hidden.includes(`total:${key}`));
    const columnLayout = JSON.stringify([columns.map(([key]) => key), pinnedColumns.map(([key]) => key)]);
    const months = new Map<string, number>();
    for (const [, date] of dates) months.set(date.month, (months.get(date.month) ?? 0) + 1);

    const formatDate = new Intl.DateTimeFormat('id-ID', {day: 'numeric', month: 'short', year: 'numeric', timeZone: 'Asia/Jakarta'});
    const periodLabel = [from, to].map(date => formatDate.format(new Date(date + 'T00:00:00+07:00'))).join(' – ');
    useLayoutEffect(() => {
        const table = tableRef.current;
        if (!table || pinnedCount === 0) return;

        const headers = Array.from(table.querySelectorAll<HTMLElement>('thead [data-breakdown-column]'))
            .filter(header => columnSettings.pinned.includes(header.dataset.breakdownColumn ?? ''));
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
        observer.observe(table, {box: 'border-box'});
        headers.forEach(header => observer.observe(header, {box: 'border-box'}));
        return () => observer.disconnect();
    }, [columnLayout, rows.data]);

    function saveColumnSettings(settings: ColumnSettings) {
        setColumnSettings(settings);
        try {
            window.localStorage.setItem(settingsKey, JSON.stringify(settings));
        } catch {
            // Browser storage can be unavailable.
        }
    }

    function toggleColumn(key: string, visible: boolean) {
        saveColumnSettings({
            hidden: visible ? columnSettings.hidden.filter(value => value !== key) : [...columnSettings.hidden, key],
            pinned: visible ? columnSettings.pinned : columnSettings.pinned.filter(value => value !== key),
        });
    }

    function togglePin(key: string, pinned: boolean) {
        saveColumnSettings({...columnSettings, pinned: pinned ? [...columnSettings.pinned, key] : columnSettings.pinned.filter(value => value !== key)});
    }

    const pinnedProps = (key: string, heading: boolean) => {
        const index = pinnedColumns.findIndex(([column]) => column === key);
        if (index < 0) return {};

        return {
            className: [
                'sticky z-10 px-2!',
                heading ? 'bg-slate-100!' : 'bg-[var(--breakdown-row)]!',
                index === pinnedCount - 1 ? 'shadow-[2px_0_4px_#0f172a24]' : '',
            ].join(' '),
            style: {left: `var(--breakdown-left-${index}, 0px)`},
        };
    };

    const columnText = (text: string | number, key: string) => pinnedColumns.some(([column]) => column === key)
        ? <span className="block truncate" title={String(text)} style={{maxWidth: `min(16rem, calc(80cqw / ${pinnedCount} - 1rem))`}}>{text}</span>
        : text;

    return <div className={`grid items-start gap-4 ${legendCollapsed ? 'xl:grid-cols-[minmax(0,1fr)_3rem]' : 'xl:grid-cols-[minmax(0,1fr)_17rem]'}`}>
        <section className="panel min-w-0">
        <div className="panel-heading flex-wrap gap-3">
            <div className="flex flex-wrap items-center gap-3">
                <h2>Rekap breakdown</h2>
                <span className="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-700" role="status" aria-live="polite">
                    {new Intl.NumberFormat('id-ID').format(rows.total)} data
                </span>
                <button type="button" className="secondary" onClick={() => {
                    settingsRef.current?.showModal();
                    settingsContentRef.current?.scrollTo(0, 0);
                }}>
                    <SlidersHorizontal size={16}/>Pengaturan kolom
                </button>
            </div>
            <div className="segmented" role="group" aria-label="Tampilan kode kehadiran">
                <button type="button" className={singleCode ? 'selected' : ''} aria-pressed={singleCode} onClick={() => !singleCode && onCodeModeChange(true)}>Satu kode</button>
                <button type="button" className={!singleCode ? 'selected' : ''} aria-pressed={!singleCode} onClick={() => singleCode && onCodeModeChange(false)}>Semua kode</button>
            </div>
            <dialog ref={settingsRef} className="modal employee-password-dialog open:flex open:flex-col overflow-hidden! max-h-[calc(100dvh-2rem)]!" aria-labelledby={settingsTitleId}>
                <header className="shrink-0">
                    <h2 id={settingsTitleId}>Pengaturan kolom</h2>
                    <button type="button" className="icon-button" aria-label="Tutup pengaturan kolom" onClick={() => settingsRef.current?.close()}><X size={20}/></button>
                </header>
                <div ref={settingsContentRef} className="min-h-0 flex-1 overflow-auto overscroll-contain border-t border-slate-200">
                    <table className="w-full" aria-label="Pengaturan kolom rekap breakdown">
                        <thead className="sticky top-0 z-10"><tr><th scope="col">Kolom identitas</th><th scope="col" className="text-center!">Tampilkan</th><th scope="col" className="text-center!">Kunci</th></tr></thead>
                        <tbody>{identityColumns.map(([key, label]) => <tr key={key}>
                            <th scope="row" className="text-left font-normal">{label}</th>
                            <td className="text-center!"><input type="checkbox" aria-label={`Tampilkan ${label}`} checked={!columnSettings.hidden.includes(key)} disabled={columns.length === 1 && columns[0][0] === key}
                                onChange={event => toggleColumn(key, event.target.checked)}/></td>
                            <td className="text-center!"><input type="checkbox" aria-label={`Kunci ${label}`} checked={columnSettings.pinned.includes(key)} disabled={columnSettings.hidden.includes(key)}
                                onChange={event => togglePin(key, event.target.checked)}/></td>
                        </tr>)}</tbody>
                    </table>
                    <fieldset className="border-t border-slate-200 p-3">
                        <legend className="px-1 text-xs font-medium">Tanggal dan total kehadiran</legend>
                        <div className="flex flex-wrap gap-x-4 gap-y-2">
                            {[['attendance_dates', 'Tanggal kehadiran'], ...Object.entries(data.totals).map(([key, label]) => [`total:${key}`, label])].map(([key, label]) => <label key={key} className="checkbox-field cursor-pointer">
                                <input type="checkbox" checked={!columnSettings.hidden.includes(key)} onChange={event => toggleColumn(key, event.target.checked)}/>{label}
                            </label>)}
                        </div>
                    </fieldset>
                </div>
                <footer className="m-0! shrink-0 flex-wrap gap-2 p-4!">
                    <p className="muted mr-auto text-xs">Pilihan tersimpan di browser ini.</p>
                    <button type="button" className="secondary" onClick={() => saveColumnSettings({hidden: [], pinned: []})}>Reset kolom</button>
                    <button type="button" className="primary" onClick={() => settingsRef.current?.close()}>Selesai</button>
                </footer>
            </dialog>
        </div>
        <div className="table-scroll [container-type:inline-size]" role="region" tabIndex={0} aria-label="Rekap kehadiran per tanggal">
            <table ref={tableRef} className="border-separate! border-spacing-0 whitespace-nowrap">
                <thead>
                    <tr>
                        {columns.map(([key, label]) => <th key={key} rowSpan={2} scope="col" data-breakdown-column={key} {...pinnedProps(key, true)}>{columnText(label, key)}</th>)}
                        {[...months].map(([month, count]) => <th key={month} colSpan={count} scope="colgroup" className="text-center!">{month}</th>)}
                        {totals.length > 0 && <th colSpan={totals.length} scope="colgroup" className="text-center!">Total (hari)</th>}
                    </tr>
                    <tr>
                        {dates.map(([date, item]) => <th key={date} scope="col" title={item.label} className="text-center!" style={{backgroundColor: item.highlight ?? undefined}}>{item.day}</th>)}
                        {totals.map(([key, label]) => <th key={key} scope="col" className="text-center!">{label}</th>)}
                    </tr>
                </thead>
                <tbody>
                    {rows.data.map((employee, index) => <tr key={employee.employee_id} className="group" style={{'--breakdown-row': index % 2 ? data.colors.even : data.colors.odd, backgroundColor: index % 2 ? data.colors.even : data.colors.odd} as React.CSSProperties}>
                        {columns.map(([key]) => {
                            const text = key === 'number' ? (rows.from ?? 1) + index : String(employee[key] || '—');
                            return <td key={key} {...pinnedProps(key, false)}>{columnText(text, key)}</td>;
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
            <p className="muted mt-1 text-xs">{cutoff == null ? 'Rentang tanggal pilihan' : `Cutoff tanggal ${cutoff} setiap bulan`}</p>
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
