import { Empty, Pagination } from './components';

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
    const dates = Object.entries(data.dates);
    const identity = Object.entries(data.identity);
    const totals = Object.entries(data.totals);
    const months = new Map<string, number>();
    for (const [, date] of dates) months.set(date.month, (months.get(date.month) ?? 0) + 1);

    return <section className="panel">
        <div className="panel-heading flex-wrap gap-3">
            <div><h2>Rekap breakdown</h2><p>{from} s.d. {to} · Cutoff tanggal {cutoff}</p></div>
            <div className="segmented" role="group" aria-label="Tampilan kode kehadiran">
                <button type="button" className={singleCode ? 'selected' : ''} aria-pressed={singleCode} onClick={() => !singleCode && onCodeModeChange(true)}>Satu kode</button>
                <button type="button" className={!singleCode ? 'selected' : ''} aria-pressed={!singleCode} onClick={() => singleCode && onCodeModeChange(false)}>Semua kode</button>
            </div>
        </div>
        <div className="table-scroll" role="region" tabIndex={0} aria-label="Rekap kehadiran per tanggal">
            <table className="whitespace-nowrap">
                <thead>
                    <tr>
                        <th rowSpan={2} scope="col">No</th>
                        {identity.map(([key, label]) => <th key={key} rowSpan={2} scope="col">{label}</th>)}
                        {[...months].map(([month, count]) => <th key={month} colSpan={count} scope="colgroup" className="text-center!">{month}</th>)}
                        <th colSpan={totals.length} scope="colgroup" className="text-center!">Total (hari)</th>
                    </tr>
                    <tr>
                        {dates.map(([date, item]) => <th key={date} scope="col" title={item.label} className="text-center!" style={{backgroundColor: item.highlight ?? undefined}}>{item.day}</th>)}
                        {totals.map(([key, label]) => <th key={key} scope="col" className="text-center!">{label}</th>)}
                    </tr>
                </thead>
                <tbody>
                    {rows.data.map((employee, index) => <tr key={employee.employee_id}>
                        <td>{(rows.from ?? 1) + index}</td>
                        {identity.map(([key]) => <td key={key}>{String(employee[key] || '—')}</td>)}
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
        <p className="muted px-5 py-3 text-xs">{Object.entries(data.legend).map(([code, label]) => `${code} = ${label}`).join(' · ')}</p>
        <Pagination rows={rows}/>
    </section>;
}
