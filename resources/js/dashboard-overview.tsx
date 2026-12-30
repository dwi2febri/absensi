import { CalendarDays, ChartColumn, ChartNoAxesCombined, CheckCircle2, Clock3, TrendingUp, Users } from 'lucide-react';
import { createContext, useContext, useEffect, useMemo, type CSSProperties, useState } from 'react';
import '../css/dashboard.css';

type AttendanceTotals = {
    total: number;
    present: number;
    late: number;
    leave: number;
    missing: number;
    branches: { id: number; name: string; present: number }[];
    trend?: AttendanceDay[];
    leave_types?: LeaveTypeCount[];
};

type AttendanceDay = { date: string; is_holiday?: boolean; late: number; cuti: number; sakit: number; izin: number; alpha: number };

type LeaveTypeCount = { label: string; count: number };

const trendSeries = [
    { key: 'late', label: 'Terlambat', color: '#b36d15' },
    { key: 'cuti', label: 'Cuti', color: '#087d81' },
    { key: 'sakit', label: 'Sakit', color: '#8856b6' },
    { key: 'izin', label: 'Izin', color: '#386bb3' },
    { key: 'alpha', label: 'Absent', color: '#c13d4e' },
] as const;

type TrendSeries = typeof trendSeries[number];
const detailTrends: { key: TrendSeries['key']; title: string; description: string }[] = [
    { key: 'late', title: 'Tren keterlambatan', description: 'Pegawai dengan Late Clock In' },
    { key: 'alpha', title: 'Tren absent', description: 'Ketidakhadiran tercatat setelah hari berakhir' },
    { key: 'sakit', title: 'Tren sakit', description: 'Pegawai dengan pengajuan sakit disetujui' },
    { key: 'cuti', title: 'Tren cuti harian', description: 'Pegawai dengan pengajuan cuti disetujui' },
];

const number = new Intl.NumberFormat('id-ID');
const shortDate = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', timeZone: 'UTC' });
const fullDate = new Intl.DateTimeFormat('id-ID', { dateStyle: 'full', timeZone: 'UTC' });
const colors = ['#087d81', '#ca8b28', '#617ab0', '#a9b7c6'];

const formatCount = (value: number) => number.format(value);

type ChartPeriod = 'daily' | 'monthly' | 'yearly';
type ChartResult = { days?: AttendanceDay[]; items?: LeaveTypeCount[] };
const ChartLoader = createContext<(period: ChartPeriod, chart: string, group: string) => Promise<ChartResult>>(async () => ({}));

function useChartData(period: ChartPeriod, chart: string, group = 'type') {
    const load = useContext(ChartLoader);
    const [result, setResult] = useState<ChartResult | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    useEffect(() => {
        let active = true;
        setResult(null);
        setError('');
        if (period === 'daily' && group === 'type') {
            setLoading(false);
            return;
        }
        setLoading(true);
        load(period, chart, group).then(value => {
            if (active) setResult(value);
        }).catch(() => {
            if (active) setError('Data belum berhasil dimuat. Pilih ulang periode untuk mencoba lagi.');
        }).finally(() => {
            if (active) setLoading(false);
        });
        return () => { active = false; };
    }, [period, chart, group, load]);
    return { result, loading, error };
}

function ChartPeriodSelect({ value, onChange, title }: { value: ChartPeriod; onChange: (period: ChartPeriod) => void; title: string }) {
    return <select className="dashboard-period-select" aria-label={`Periode ${title}`} value={value} onChange={event => onChange(event.target.value as ChartPeriod)}>
        <option value="daily">Harian</option><option value="monthly">Bulanan</option><option value="yearly">Tahunan</option>
    </select>;
}

export default function DashboardOverview({ data }: { data: AttendanceTotals }) {
    const loadChart = useMemo(() => {
        const pending = new Map<string, Promise<ChartResult>>();
        return (period: ChartPeriod, chart: string, group: string) => {
            const params = new URLSearchParams(window.location.search);
            const query = new URLSearchParams({
                from: data.trend?.at(-1)?.date ?? params.get('from') ?? new Date().toISOString().slice(0, 10),
                chart_period: period, chart, group,
            });
            for (const key of ['branch_id', 'office_id']) {
                if (params.get(key)) query.set(key, params.get(key)!);
            }
            const key = query.toString();
            if (!pending.has(key)) {
                pending.set(key, fetch('/admin/dashboard/chart?' + key, { headers: { Accept: 'application/json' }, cache: 'no-store' })
                    .then(response => { if (!response.ok) throw new Error('Request failed'); return response.json() as Promise<ChartResult>; })
                    .catch(error => { pending.delete(key); throw error; }));
            }
            return pending.get(key)!;
        };
    }, [data]);
    const metrics = [
        { label: 'Total pegawai', count: data.total, note: 'Pegawai aktif dalam cakupan', icon: Users, color: '#416797' },
        { label: 'Hadir', count: data.present, note: `${formatCount(data.late)} pegawai terlambat`, icon: CheckCircle2, color: colors[0] },
        { label: 'Cuti / sakit / izin', count: data.leave, note: 'Pengajuan telah disetujui', icon: CalendarDays, color: colors[2] },
        { label: 'Belum absen', count: data.missing, note: 'Belum ada transaksi masuk', icon: Clock3, color: '#876232' },
    ];
    const late = Math.min(data.late, data.present);
    const statuses = [
        { label: 'Hadir tepat waktu', count: data.present - late },
        { label: 'Terlambat', count: late },
        { label: 'Cuti / sakit / izin', count: data.leave },
        { label: 'Belum absen', count: data.missing },
    ];
    const statusTotal = statuses.reduce((total, { count }) => total + count, 0);
    let cumulative = 0;
    const segments = statuses.map(({ count }, index) => {
        const start = cumulative;
        cumulative += 100 * count / (statusTotal || 1);
        return `${colors[index]} ${start}% ${cumulative}%`;
    });
    const ring = statusTotal > 0 ? `conic-gradient(${segments.join(', ')})` : '#eaf0f4';
    const branches = data.branches.filter(({ present }) => present > 0)
        .sort((first, second) => second.present - first.present || first.name.localeCompare(second.name, 'id'))
        .slice(0, 5);
    const highestCount = branches[0]?.present ?? 1;
    const days = data.trend ?? [];

    return (
        <ChartLoader.Provider value={loadChart}><div className="dashboard-overview">
            <div className="metrics">
                {metrics.map(({ label, count, note, icon: Icon, color }, index) => (
                    <section key={label} className="metric dashboard-metric"
                        style={{ '--metric-color': color, '--dashboard-delay': `${index * 45}ms` } as CSSProperties}>
                        <div className="metric-top">
                            <h2>{label}</h2>
                            <span className="dashboard-metric-icon" aria-hidden="true"><Icon size={20} /></span>
                        </div>
                        <strong>{formatCount(count)}</strong>
                        <small>{note}</small>
                    </section>
                ))}
            </div>
            <div className="dashboard-charts grid grid-cols-1 gap-5">
                <section className="panel dashboard-chart" aria-labelledby="attendance-composition">
                    <div className="panel-heading">
                        <div><h2 id="attendance-composition">Komposisi kehadiran</h2><p>Status pegawai pada tanggal terpilih</p></div>
                    </div>
                    <div className="dashboard-composition">
                        <div className="dashboard-ring">
                            <div className="dashboard-ring-fill" style={{ background: ring }} aria-hidden="true" />
                            <div className="dashboard-ring-center">
                                <strong>{statusTotal ? `${formatCount(Math.round(data.present / statusTotal * 100))}%` : '–'}</strong>
                                <span>Hadir</span>
                            </div>
                        </div>
                        <ul className="dashboard-legend" aria-label="Jumlah pegawai menurut status">
                            {statuses.map(({ label, count }, index) => (
                                <li key={label}>
                                    <span className="dashboard-swatch" style={{ backgroundColor: colors[index] }} />
                                    <span>{label}</span>
                                    <strong>{formatCount(count)}</strong>
                                </li>
                            ))}
                        </ul>
                    </div>
                </section>
                <section className="panel dashboard-chart" aria-labelledby="attendance-comparison">
                    <div className="panel-heading">
                        <div><h2 id="attendance-comparison">Perbandingan kehadiran</h2><p>Hingga 5 cabang dengan jumlah hadir terbanyak</p></div>
                        <ChartNoAxesCombined className="muted shrink-0" size={21} aria-hidden="true" />
                    </div>
                    {branches.length > 0 ? (
                        <ol className="dashboard-bars">
                            {branches.map(({ id, name, present }) => (
                                <li key={id}>
                                    <div className="dashboard-bar-label"><span>{name}</span><strong>{formatCount(present)} hadir</strong></div>
                                    <div className="dashboard-bar-track" aria-hidden="true">
                                        <div key={present} className="dashboard-bar-value" style={{ width: `${present / highestCount * 100}%` }} />
                                    </div>
                                </li>
                            ))}
                        </ol>
                    ) : (
                        <p className="dashboard-chart-empty">Belum ada Clock In dalam ringkasan cabang untuk pilihan ini.</p>
                    )}
                </section>
            </div>
            {days.length > 0 && <>
                <AttendanceTrend days={days} />
                <section className="dashboard-analytics" aria-label="Grafik kehadiran dan cuti">
                    <div className="dashboard-analytics-heading">
                        <p>{shortDate.format(new Date(days[0].date))} &ndash; {shortDate.format(new Date(days[days.length - 1].date))}</p>
                    </div>
                    <div className="dashboard-charts grid grid-cols-1 gap-5">
                        {detailTrends.map(({ key, title, description }) => (
                            <AttendanceTrend key={key} id={`attendance-trend-${key}`} days={days}
                                title={title} description={description} series={trendSeries.filter(item => item.key === key)} />
                        ))}
                        <LeaveTypeChart items={data.leave_types ?? []} />
                    </div>
                </section>
            </>}
        </div></ChartLoader.Provider>
    );
}

function LeaveTypeChart({ items: initialItems }: { items: LeaveTypeCount[] }) {
    const [period, setPeriod] = useState<ChartPeriod>('daily');
    const [group, setGroup] = useState('type');
    const { result, loading, error } = useChartData(period, 'leave', group);
    const items = result?.items ?? (group === 'type' && period === 'daily' ? initialItems : []);
    const title = group === 'gender' ? 'Komposisi cuti menurut jenis kelamin' : 'Komposisi jenis cuti';
    const palette = ['#087d81', '#5271bd', '#8856b6', '#b36d15', '#c13d4e', '#467a5a'];
    const visible = items.slice(0, 6);
    const remaining = items.slice(6).reduce((sum, item) => sum + item.count, 0);
    if (remaining) visible.push({ label: 'Jenis lain', count: remaining });

    const total = visible.reduce((sum, item) => sum + item.count, 0);
    let angle = 0;
    const categories = visible.map((item, index) => {
        const color = palette[index] ?? '#8797a8';
        const start = angle;
        angle += item.count / total * 100;
        return { ...item, color, segment: `${color} ${start}% ${angle}%` };
    });

    return (
        <section className="panel dashboard-chart dashboard-leave-types" aria-labelledby="dashboard-leave-types">
            <div className="panel-heading flex-wrap gap-3">
                <div><h2 id="dashboard-leave-types">{title}</h2><p>Pengajuan disetujui yang mencakup periode ini</p></div>
                <div className="flex flex-wrap gap-2">
                    <select className="dashboard-period-select" aria-label="Kelompok komposisi cuti" value={group} onChange={event => setGroup(event.target.value)}>
                        <option value="type">Jenis cuti</option><option value="gender">Jenis kelamin</option>
                    </select>
                    <ChartPeriodSelect value={period} onChange={setPeriod} title="komposisi cuti" />
                </div>
            </div>
            {loading && <p className="dashboard-chart-empty" role="status">Memuat data...</p>}
            {error && <p className="dashboard-chart-empty" role="alert">{error}</p>}
            {!loading && !error && (total > 0 ? <div className="dashboard-composition">
                <div className="dashboard-ring">
                    <div className="dashboard-ring-fill" style={{ background: `conic-gradient(${categories.map(item => item.segment).join(', ')})` }} aria-hidden="true" />
                    <div className="dashboard-ring-center"><strong>{formatCount(total)}</strong><span>Pengajuan</span></div>
                </div>
                <ul className="dashboard-legend" aria-label="Jumlah pengajuan per jenis cuti">
                    {categories.map(({ label, count, color }, index) => <li key={index}>
                        <span className="dashboard-swatch" style={{ backgroundColor: color }} />
                        <span>{label}</span><strong>{formatCount(count)} <small>({formatCount(Math.round(count / total * 100))}%)</small></strong>
                    </li>)}
                </ul>
            </div> : <p className="dashboard-chart-empty">Tidak ada pengajuan cuti yang disetujui pada periode ini.</p>)}
        </section>
    );
}

function AttendanceTrend({
    days: initialDays,
    id = 'attendance-trend-title',
    title = 'Tren kehadiran',
    description = 'Jumlah pegawai per hari selama 7 hari hingga tanggal terpilih',
    series = trendSeries,
}: { days: AttendanceDay[]; id?: string; title?: string; description?: string; series?: readonly TrendSeries[] }) {
    const [period, setPeriod] = useState<ChartPeriod>('daily');
    const { result, loading, error } = useChartData(period, 'trend');
    const days = result?.days ?? initialDays;
    const periodNote = period === 'daily' ? description : period === 'monthly'
        ? 'Per tanggal, dari awal bulan hingga tanggal terpilih'
        : 'Total kejadian per bulan, dari awal tahun hingga tanggal terpilih';
    const [chartType, setChartType] = useState<'line' | 'bar'>('line');
    const [hoveredDate, setHoveredDate] = useState<string | null>(null);
    const [focusedDate, setFocusedDate] = useState<string | null>(null);
    const activeIndex = days.findIndex(day => day.date === (hoveredDate ?? focusedDate));
    const activeDay = days[activeIndex];
    const peak = Math.max(...days.flatMap(day => series.map(({ key }) => day[key])), 1);
    const unit = 10 ** Math.floor(Math.log10(Math.max(1, peak / 4)));
    const step = Math.ceil(peak / (4 * unit)) * unit;
    const ticks = [4, 3, 2, 1, 0].map(index => index * step);
    const coordinate = (count: number) => 150 - (count / (4 * step)) * 140;
    const dayWidth = 700 / days.length;
    const barWidth = Math.min(series.length === 1 ? 34 : 12, dayWidth / (series.length + 2));
    function curvePath(key: TrendSeries['key']): string {
        return days.map((day, index) => {
            const x = (index + .5) * dayWidth;
            const y = coordinate(day[key]);
            if (index === 0) {
                return `M ${x},${y}`;
            }
            const midpoint = index * dayWidth;
            const previousY = coordinate(days[index - 1][key]);
            return `C ${midpoint},${previousY} ${midpoint},${y} ${x},${y}`;
        }).join(' ');
    }
    const dateLabel = (date: string) => period === 'yearly'
        ? new Intl.DateTimeFormat('id-ID', { month: 'short', timeZone: 'UTC' }).format(new Date(date))
        : shortDate.format(new Date(date));
    const describeDay = (day: AttendanceDay) => [
        fullDate.format(new Date(day.date)),
        ...series.map(({ key, label }) => `${label} ${formatCount(day[key])}`),
    ].join(' · ');

    return (
        <section className="panel dashboard-chart dashboard-trend" aria-labelledby={id}>
            <div className="panel-heading flex-wrap gap-3">
                <div>
                    <h2 id={id}>{title}</h2>
                    <p>{periodNote}</p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                <ChartPeriodSelect value={period} onChange={setPeriod} title={title.toLowerCase()} />
                <div className="segmented shrink-0" role="group" aria-label={`Jenis grafik ${title.toLowerCase()}`}>
                    <button type="button" className={chartType === 'line' ? 'selected' : ''} aria-pressed={chartType === 'line'} onClick={() => setChartType('line')}><TrendingUp size={16} aria-hidden="true"/>Line</button>
                    <button type="button" className={chartType === 'bar' ? 'selected' : ''} aria-pressed={chartType === 'bar'} onClick={() => setChartType('bar')}><ChartColumn size={16} aria-hidden="true"/>Bar</button>
                </div>
            </div>
                </div>
            <div className="dashboard-trend-content" aria-busy={loading}>
                {loading && <p role="status">Memuat data...</p>}
                {error && <p role="alert">{error}</p>}
                {series.length > 1 && <ul className="dashboard-trend-legend">
                    {series.map(({ key, label, color }) => (
                        <li key={key}><span className="dashboard-swatch" style={{ backgroundColor: color }} />{label}</li>
                    ))}
                </ul>}
                <div className="dashboard-trend-grid" style={{opacity: loading ? .35 : 1}}>
                    <div className="dashboard-trend-axis" aria-hidden="true">
                        {ticks.map(tick => <span key={tick}>{formatCount(tick)}</span>)}
                    </div>
                    <div className="dashboard-trend-interactive">
                        <svg className="dashboard-trend-plot" viewBox="0 0 700 160" preserveAspectRatio="none" aria-hidden="true">
                            {ticks.map(tick => <line className="dashboard-trend-gridline" key={tick} x1="0" x2="700" y1={coordinate(tick)} y2={coordinate(tick)} />)}
                            {chartType === 'line' ? <g className="dashboard-trend-lines">
                                {series.map(({ key, color }) => (
                                    <path key={key} className="dashboard-trend-line" stroke={color} d={curvePath(key)} />
                                ))}
                            </g> : <g className="dashboard-trend-columns">
                                {days.map((day, dayIndex) => series.map(({ key, color }, seriesIndex) => (
                                    <rect key={`${day.date}-${key}`} fill={color} rx="1.5"
                                        x={(dayIndex + .5) * dayWidth + (seriesIndex - (series.length - 1) / 2) * (barWidth + 2) - barWidth / 2}
                                        y={coordinate(day[key])} width={barWidth} height={150 - coordinate(day[key])}
                                        opacity={activeDay && activeDay !== day ? .45 : .9}/>
                                )))}
                            </g>}
                        </svg>
                        <div className="dashboard-trend-dates" style={{gridTemplateColumns: `repeat(${days.length}, minmax(0, 1fr))`}} onPointerLeave={() => setHoveredDate(null)}>
                            {days.map((day, index) => (
                                <button
                                    key={day.date}
                                    type="button"
                                    aria-label={describeDay(day)}
                                    data-active={day === activeDay}
                                    data-holiday={day.is_holiday === true}
                                    onPointerEnter={event => {
                                        if (event.pointerType !== 'touch') setHoveredDate(day.date);
                                    }}
                                    onPointerDown={event => {
                                        if (event.pointerType === 'mouse') event.preventDefault();
                                    }}
                                    onFocus={() => setFocusedDate(day.date)}
                                    onBlur={() => setFocusedDate(null)}
                                    onClick={event => {
                                        if (event.detail === 0 || !hoveredDate) {
                                            event.currentTarget.focus();
                                            setFocusedDate(day.date);
                                        }
                                    }}
                                    onKeyDown={event => {
                                        if (event.key === 'Escape') {
                                            setFocusedDate(null);
                                            setHoveredDate(null);
                                        }
                                    }}
                                >
                                    <span>{index % Math.ceil(days.length / 7) === 0 || index === days.length - 1 ? dateLabel(day.date) : ''}</span>
                                </button>
                            ))}
                        </div>
                        {activeDay && (
                            <div className="dashboard-trend-popup" aria-hidden="true"
                                style={{ '--trend-point': `${(activeIndex + .5) / days.length * 100}%` } as CSSProperties}>
                                <strong>{fullDate.format(new Date(activeDay.date))}</strong>
                                <ul>
                                    {series.map(({ key, label, color }) => (
                                        <li key={key}>
                                            <span className="dashboard-swatch" style={{ backgroundColor: color }} />
                                            <span>{label}</span>
                                            <b>{formatCount(activeDay[key])}</b>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </section>
    );
}
