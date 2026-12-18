import {Link} from '@inertiajs/react';
import {ChevronDown, Info} from 'lucide-react';
import {Fragment, useEffect, useId, useState} from 'react';
import {DataTable, Pagination, dateTime, labels} from './components';

const columns = [
    ['Hari kerja', 'work_days'], ['Kehadiran', 'attendance_days'], ['Absent', 'absent'],
    ['Sakit', 'sakit'], ['Cuti', 'cuti'], ['Izin', 'izin'], ['Belum tercatat', 'unrecorded'],
    ['Late Clock In', 'late_clock_in'], ['Early Clock Out', 'early_clock_out'],
    ['No Clock In', 'no_clock_in'], ['No Clock Out', 'no_clock_out'],
] as const;

type Metric = typeof columns[number][1];
type RecapEmployee = {employee_id: number; name: string; nip: string; office_name: string} & Record<Metric, number>;
type RecapFilters = Partial<Record<'from' | 'to' | 'branch_id' | 'office_id' | 'q', string | number | null>>;
type RecapDay = {
    date: string;
    office: string;
    status: Metric;
    session_id: number | null;
    check_in_at: string | null;
    check_out_at: string | null;
    late_minutes: number;
    early_minutes: number;
    request: {id: number; type: string; label: string | null; start_date: string; end_date: string} | null;
};

const statusLabels: Partial<Record<Metric, string>> = {
    attendance_days: 'Hadir', absent: 'Absent', sakit: 'Sakit', cuti: 'Cuti', izin: 'Izin', unrecorded: 'Belum tercatat',
};

function RecapBreakdown({url, title, metric, onDetail}: {url: string; title: string; metric: Metric; onDetail: (id: number) => void}) {
    const [days, setDays] = useState<RecapDay[] | null>(null);
    const [failed, setFailed] = useState(false);
    const [retry, setRetry] = useState(0);

    useEffect(() => {
        const controller = new AbortController();
        fetch(url, {signal: controller.signal, credentials: 'same-origin', headers: {Accept: 'application/json'}})
            .then(async response => {
                if (!response.ok) throw new Error('Rincian rekap belum dapat dimuat.');
                const result = await response.json();
                if (!controller.signal.aborted) setDays(result.data);
            })
            .catch(() => {
                if (!controller.signal.aborted) setFailed(true);
            });
        return () => controller.abort();
    }, [url, retry]);

    return <div className="space-y-3 p-3" aria-busy={days === null && !failed}>
        <div className="flex flex-wrap items-baseline gap-2">
            <strong>{title}</strong>
            {days && <span className="muted">{days.length.toLocaleString('id-ID')} hari</span>}
        </div>
        {failed ? <div role="alert" className="flex flex-wrap items-center gap-2">
            <span>Rincian rekap belum dapat dimuat.</span>
            <button type="button" className="text-button" onClick={() => {setFailed(false); setRetry(value => value + 1);}}>Coba lagi</button>
        </div> : days === null ? <p role="status" className="muted">Memuat rincian…</p>
            : days.length === 0 ? <p className="muted">Tidak ada tanggal pada rincian ini.</p>
                : <div className="max-h-96 overflow-auto rounded border border-slate-200 bg-white">
                    <table className="w-full" aria-label={title}>
                        <thead><tr>{['Tanggal', 'Kantor', 'Status', 'Clock In (WIB)', 'Clock Out (WIB)', 'Rincian'].map(label => <th key={label} scope="col">{label}</th>)}</tr></thead>
                        <tbody>{days.map(day => <tr key={day.date}>
                            <td>{day.date}</td>
                            <td>{day.office}</td>
                            <td>{statusLabels[day.status] ?? day.status}
                                {metric === 'late_clock_in' && <small className="cell-sub">{day.late_minutes} menit</small>}
                                {metric === 'early_clock_out' && <small className="cell-sub">{day.early_minutes} menit</small>}
                            </td>
                            <td>{dateTime(day.check_in_at ?? undefined)}</td>
                            <td>{dateTime(day.check_out_at ?? undefined)}</td>
                            <td><div className="flex flex-wrap items-center gap-3">
                                {day.request && <Link className="text-link" href={'/admin/requests?selected_request=' + day.request.id}>
                                    {day.request.label || labels[day.request.type] || 'Pengajuan'}
                                </Link>}
                                {day.session_id !== null && <button type="button" className="text-button" onClick={() => {
                                    if (day.session_id !== null) onDetail(day.session_id);
                                }}>Detail kehadiran</button>}
                                {!day.request && day.session_id === null && <span className="muted">—</span>}
                            </div></td>
                        </tr>)}</tbody>
                    </table>
                </div>}
    </div>;
}

export default function AttendanceRecap({rows, filters, onDetail}: {
    rows: {data: RecapEmployee[]; from: number | null; [key: string]: unknown};
    filters: RecapFilters;
    onDetail: (id: number) => void;
}) {
    const panelId = useId();
    const parameters = new URLSearchParams();
    for (const key of ['from', 'to', 'branch_id', 'office_id', 'q'] as const) {
        const value = filters[key];
        if (value !== undefined && value !== null && value !== '') parameters.set(key, String(value));
    }
    const scope = parameters.toString();
    const [selected, setSelected] = useState<{scope: string; id: number; metric: Metric; label: string} | null>(null);
    const current = selected?.scope === scope ? selected : null;

    return <>
        <section className="panel">
            <div className="panel-heading"><div><h2>Rekap kehadiran</h2><p>Klik angka untuk melihat rincian tanggal.</p></div></div>
            <DataTable headers={['No', 'Pegawai / NIP', 'Kantor', ...columns.map(([label]) => label)]} empty={!rows.data.length} emptyTitle="Tidak ada pegawai" emptyDescription="Coba kantor atau periode lain untuk melihat rekap.">
                {rows.data.map((employee, index) => <Fragment key={employee.employee_id}>
                    <tr>
                        <td>{(rows.from ?? 1) + index}</td>
                        <td><strong>{employee.name}</strong><small className="cell-sub">{employee.nip}</small></td>
                        <td>{employee.office_name}</td>
                        {columns.map(([label, metric]) => {
                            const expanded = current?.id === employee.employee_id && current.metric === metric;
                            const count = employee[metric];
                            return <td key={metric} className="text-center tabular-nums">
                                {count > 0 ? <button type="button" className="text-link inline-flex items-center gap-1"
                                    aria-label={label + ', ' + employee.name + ', ' + count + ' hari'} aria-expanded={expanded}
                                    aria-controls={expanded ? panelId : undefined}
                                    onClick={() => setSelected(expanded ? null : {scope, id: employee.employee_id, metric, label})}>
                                    {count}<ChevronDown size={12} className={expanded ? 'rotate-180' : ''}/>
                                </button> : count}
                            </td>;
                        })}
                    </tr>
                    {current?.id === employee.employee_id && <tr id={panelId} className="bg-slate-50">
                        <td colSpan={columns.length + 3}>
                            <RecapBreakdown key={scope + ':' + current.id + ':' + current.metric}
                                url={'/admin/attendance/recap/' + current.id + '?' + scope + '&metric=' + current.metric}
                                title={current.label + ' · ' + employee.name} metric={current.metric} onDetail={onDetail}/>
                        </td>
                    </tr>}
                </Fragment>)}
            </DataTable>
            <Pagination rows={rows}/>
        </section>
        <div className="info-line"><Info size={16}/>Hari kerja = Kehadiran + Absent + Sakit + Cuti + Izin + Belum tercatat. Empat kolom jam di kanan adalah indikator tambahan.</div>
    </>;
}

