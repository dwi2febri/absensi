import { CalendarDays, ChartNoAxesCombined, CheckCircle2, Clock3, TrendingUp, Users } from 'lucide-react';
import { type CSSProperties } from 'react';
import '../css/dashboard.css';

type AttendanceTotals = {
    total: number;
    present: number;
    late: number;
    leave: number;
    missing: number;
    branches: { id: number; name: string; present: number }[];
    trend?: AttendanceDay[];
};

type AttendanceDay = { date: string; clock_ins: number; late: number };

const number = new Intl.NumberFormat('id-ID');
const shortDate = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', timeZone: 'UTC' });
const colors = ['#087d81', '#ca8b28', '#617ab0', '#a9b7c6'];

const formatCount = (value: number) => number.format(value);

export default function DashboardOverview({ data }: { data: AttendanceTotals }) {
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

    return (
        <div className="dashboard-overview">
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
            {data.trend?.length ? <AttendanceTrend days={data.trend} /> : null}
        </div>
    );
}

function AttendanceTrend({ days }: { days: AttendanceDay[] }) {
    const peak = Math.max(...days.map(({ clock_ins }) => clock_ins), 1);
    const unit = 10 ** Math.floor(Math.log10(Math.max(1, peak / 4)));
    const step = Math.ceil(peak / (4 * unit)) * unit;
    const ticks = [4, 3, 2, 1, 0].map(index => index * step);
    const series = [
        { key: 'clock_ins', label: 'Clock In', color: colors[0] },
        { key: 'late', label: 'Terlambat', color: colors[1] },
    ] as const;
    const coordinate = (count: number) => 150 - (count / (4 * step)) * 140;
    const dateLabel = (date: string) => shortDate.format(new Date(date));

    return (
        <section className="panel dashboard-chart dashboard-trend" aria-labelledby="attendance-trend-title">
            <div className="panel-heading">
                <div>
                    <h2 id="attendance-trend-title">Tren kehadiran</h2>
                    <p>Jumlah pegawai per hari selama 7 hari hingga tanggal terpilih</p>
                </div>
                <TrendingUp className="muted shrink-0" size={21} aria-hidden="true" />
            </div>
            <div className="dashboard-trend-content">
                <ul className="dashboard-trend-legend">
                    {series.map(({ key, label, color }) => (
                        <li key={key}><span className="dashboard-swatch" style={{ backgroundColor: color }} />{label}</li>
                    ))}
                </ul>
                <div className="dashboard-trend-grid" aria-hidden="true">
                    <div className="dashboard-trend-axis">
                        {ticks.map(tick => <span key={tick}>{formatCount(tick)}</span>)}
                    </div>
                    <svg className="dashboard-trend-plot" viewBox="0 0 700 160" preserveAspectRatio="none">
                        {ticks.map(tick => <line className="dashboard-trend-gridline" key={tick} x1="0" x2="700" y1={coordinate(tick)} y2={coordinate(tick)} />)}
                        {series.map(({ key, color }) => (
                            <polyline key={key} className="dashboard-trend-line" stroke={color} pathLength={1}
                                points={days.map((day, index) => `${50 + index * 100},${coordinate(day[key])}`).join(' ')} />
                        ))}
                        {days.map((day, index) => (
                            <rect key={day.date} x={index * 100} y="0" width="100" height="160" fill="transparent">
                                <title>{`${dateLabel(day.date)} · ${formatCount(day.clock_ins)} Clock In · ${formatCount(day.late)} terlambat`}</title>
                            </rect>
                        ))}
                    </svg>
                    <div className="dashboard-trend-dates">
                        {days.map(({ date }) => <span key={date}>{dateLabel(date)}</span>)}
                    </div>
                </div>
                <ul className="sr-only" aria-label="Data tren kehadiran">
                    {days.map(({ date, clock_ins, late }) => (
                        <li key={date}>{dateLabel(date)}, {formatCount(clock_ins)} Clock In, {formatCount(late)} terlambat</li>
                    ))}
                </ul>
            </div>
        </section>
    );
}
