import React, { useEffect, useId, useRef, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { CalendarDays, Check, ChevronLeft, ChevronRight, Clock3, Info, Plus, RefreshCw, Users, Trash2, X } from 'lucide-react';
import { DateControl, NumberControl, SelectControl, TimeControl } from './controls';
import { DataTable, Pagination, dateTime, type FormSpec } from './components';
import '../css/schedules.css';

const days = ['Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu', 'Minggu'];
const months = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
const decode = (value: any) => typeof value === 'string' ? JSON.parse(value) : value;

type DayTimes = {start_time:string;end_time:string;grace_minutes:number};
type Candidate = {id:number; name:string; nip:string; office_id:number; position:string|null; active:boolean};
type CustomAssignment = {id:number; employee_id:number; shift_id:number; starts_on:string; ends_on:string|null};
type FlexiblePositionRule = {position: string; weekdays: number[]; overnight_checkout?: boolean};
type FlexiblePositionSettings = {rules: FlexiblePositionRule[]; options: {value: string; label: string}[]};
const patternSummary = (shift:any, weekdays:number[]) => shift.daily_times
    ? weekdays.map(day=>`${days[day-1].slice(0,3)} ${shift.daily_times[day]?.start_time?.slice(0,5)??shift.start_time.slice(0,5)} - ${shift.daily_times[day]?.end_time?.slice(0,5)??shift.end_time.slice(0,5)}`).join(' | ')
    : `${weekdays.map(day=>days[day-1].slice(0,3)).join(', ')} | ${shift.start_time.slice(0,5)} - ${shift.end_time.slice(0,5)}`;

function Workdays({selected, onChange}: {selected:number[]; onChange:(days:number[])=>void}) {
    return <>
        <div className="weekly-days-heading"><span>Hari kerja</span><div>
            <button type="button" onClick={()=>onChange([1,2,3,4,5])}>Senin–Jumat</button>
            <button type="button" onClick={()=>onChange([1,2,3,4,5,6])}>Senin–Sabtu</button>
        </div></div>
        <div className="weekly-days" role="group" aria-label="Pilih hari kerja">{days.map((day,index)=>{
            const number = index+1;
            const checked = selected.includes(number);
            return <label key={day} className={checked?'checked':''}>
                <input type="checkbox" checked={checked} aria-label={day} onChange={event=>onChange(event.target.checked
                    ? [...selected,number].sort((a,b)=>a-b) : selected.filter(item=>item!==number))}/><span>{day.slice(0,3)}</span>
            </label>;
        })}</div>
    </>;
}

function DailyTimes({selected, times, onChange}: {selected:number[]; times:Record<string,DayTimes>; onChange:(day:number,field:keyof DayTimes,value:string|number)=>void}) {
    return <div className="daily-schedule-table">{days.map((day,index)=>{
        const number = index+1;
        const enabled = selected.includes(number);
        const time = times[number];
        return <div className={`daily-schedule-row ${enabled?'':'is-off'}`} key={day}>
            <strong>{day}</strong>{enabled?<>
                <label>Jam masuk<TimeControl label={`Jam masuk ${day}`} required value={time.start_time} onChange={value=>onChange(number,'start_time',value)}/></label>
                <label>Jam pulang<TimeControl label={`Jam pulang ${day}`} required value={time.end_time} onChange={value=>onChange(number,'end_time',value)}/></label>
                {time.end_time && time.end_time<time.start_time&&<small className="muted">Pulang hari berikutnya</small>}
                <label>Toleransi (menit)<NumberControl label={`Toleransi ${day}`} min={0} max={120} required value={time.grace_minutes} onChange={value=>onChange(number,'grace_minutes',Number(value))}/></label>
            </>:<span className="muted">Tidak dijadwalkan</span>}
        </div>;
    })}</div>;
}

function CustomScheduleDialog({employees,offices,serverDate,onClose}: {employees:Candidate[];offices:{id:number;name:string}[];serverDate:string;onClose:()=>void}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const title = useId();
    const form = useForm({office:'', position:'', employee_ids:[] as string[], name:'', from:serverDate, to:'', weekdays:[] as number[], overnight_checkout:false, flexible:true,
        times:Object.fromEntries(days.map((_,index)=>[index+1,{start_time:'',end_time:'',grace_minutes:0}])) as Record<string,DayTimes>});
    useEffect(()=>{
        const element = dialog.current;
        const previouslyFocused = document.activeElement as HTMLElement|null;
        const previousOverflow = document.body.style.overflow;
        element?.showModal();
        document.body.style.overflow = 'hidden';
        return ()=>{
            element?.close();
            document.body.style.overflow = previousOverflow;
            if (previouslyFocused?.isConnected) previouslyFocused.focus({preventScroll:true});
        };
    },[]);

    const active = employees.filter(employee=>employee.active);
    const officeIds = new Set(active.map(employee=>employee.office_id));
    const inOffice = active.filter(employee=>!form.data.office||String(employee.office_id)===form.data.office);
    const positions = [...new Set(inOffice.flatMap(employee=>employee.position?[employee.position]:[]))].sort((a,b)=>a.localeCompare(b,'id'));
    const candidates = inOffice.filter(employee=>!form.data.position||employee.position===form.data.position);
    const errors = Object.values(form.errors);

    return <dialog ref={dialog} aria-labelledby={title}
        className="m-auto max-h-[90dvh] w-[min(1100px,calc(100vw-32px))] max-w-none overflow-hidden rounded-xl border border-slate-200 bg-white p-0 text-slate-900 shadow-2xl backdrop:bg-slate-900/45"
        onCancel={event=>{event.preventDefault();if(!form.processing)onClose();}}>
        <form onSubmit={event=>{
            event.preventDefault();
            form.transform(values=>({name:values.name,employee_ids:values.employee_ids,from:values.from,to:values.to||null,
                overnight_checkout:values.overnight_checkout,flexible:values.flexible,
                days:values.weekdays.map(weekday=>values.flexible ? {weekday} : {weekday,...values.times[weekday]})}));
            form.post('/admin/schedules/custom',{preserveScroll:true,onSuccess:onClose});
        }} className="flex max-h-[90dvh] flex-col">
            <header className="flex justify-between gap-4 border-b border-slate-200 p-5">
                <div><h2 id={title}>Jadwal khusus pegawai</h2><p className="muted text-sm">Tentukan pegawai, hari, dan jam kerja. Hari libur perusahaan dilewati.</p></div>
                <button type="button" className="icon-button" aria-label="Tutup" disabled={form.processing} onClick={onClose}><X size={20}/></button>
            </header>
            <div className="weekly-pattern-form min-h-0 overflow-y-auto overscroll-contain p-5">
                {errors.length>0&&<div role="alert" className="error">{errors.map((error,index)=><div key={index}>{error}</div>)}</div>}
                <div className="grid min-w-0 gap-3 md:grid-cols-3">
                    <label>Kantor<SelectControl label="Kantor" value={form.data.office} options={[{value:'',label:'Semua kantor'},...offices.filter(office=>officeIds.has(office.id)).map(office=>({value:office.id,label:office.name}))]} onChange={office=>form.setData(current=>({...current,office,position:'',employee_ids:[]}))}/></label>
                    <label>Jabatan<SelectControl label="Jabatan" value={form.data.position} options={[{value:'',label:'Semua jabatan'},...positions.map(position=>({value:position,label:position}))]} onChange={position=>form.setData(current=>({...current,position,employee_ids:[]}))}/></label>
                    <label>Pegawai<SelectControl label="Pegawai" multiple required value={form.data.employee_ids} options={candidates.map(employee=>({value:employee.id,label:`${employee.name} · ${employee.nip}`}))} onChange={ids=>form.setData('employee_ids',ids)}/></label>
                </div>
                <div className="grid min-w-0 gap-3 md:grid-cols-3">
                    <label>Nama jadwal khusus<input required maxLength={100} value={form.data.name} onChange={event=>form.setData('name',event.target.value)}/></label>
                    <label>Dari tanggal<DateControl label="Dari tanggal" required value={form.data.from} onChange={value=>form.setData(current=>({...current,from:value,to:current.to&&current.to<value?'':current.to}))}/></label>
                    <label>Sampai tanggal<DateControl label="Sampai tanggal" min={form.data.from} value={form.data.to} onChange={value=>form.setData('to',value)}/>
                        <small className="cell-sub">{form.data.to?<button className="text-button" type="button" onClick={()=>form.setData('to','')}>Kosongkan tanggal akhir</button>:'Kosong berarti berlaku sampai penugasan dihentikan.'}</small>
                    </label>
                </div>
                <label className="weekly-apply-all">
                    <input type="checkbox" checked={form.data.flexible} onChange={event=>form.setData('flexible',event.target.checked)}/>
                    <span><strong>Absen fleksibel 24 jam</strong><small>Clock In dan Clock Out tersedia pukul 00.00–23.59 WIB pada hari kerja yang dipilih.</small></span>
                </label>
                <label className="weekly-apply-all">
                    <input type="checkbox" checked={form.data.overnight_checkout} onChange={event=>form.setData('overnight_checkout',event.target.checked)}/>
                    <span><strong>Izinkan Clock Out lintas hari</strong><small>Clock Out tetap tercatat pada tanggal kerja saat Clock In, hingga 24 jam sejak Clock In.</small></span>
                </label>
                <Workdays selected={form.data.weekdays} onChange={selected=>form.setData('weekdays',selected)}/>
                {!form.data.flexible && <>
                    <div className="weekly-days-heading"><span>Jam kerja per hari (WIB)</span></div>
                    <DailyTimes selected={form.data.weekdays} times={form.data.times} onChange={(day,field,value)=>form.setData(current=>({...current,times:{...current.times,[day]:{...current.times[day],[field]:value}}}))}/>
                </>}
            </div>
            <footer className="flex shrink-0 justify-end gap-3 border-t border-slate-200 p-4">
                <button type="button" className="secondary" disabled={form.processing} onClick={onClose}>Batal</button>
                <button type="submit" className="primary" disabled={form.processing||!form.data.employee_ids.length||!form.data.weekdays.length}>{form.processing?'Menyimpan…':'Simpan jadwal khusus'}</button>
            </footer>
        </form>
    </dialog>;
}

function PatternForm({shift, canActivate, employeeCount}:any) {
    const form = useForm({name:shift.name, start_time:shift.start_time.slice(0,5), end_time:shift.end_time.slice(0,5), grace_minutes:shift.grace_minutes, weekdays:shift.weekdays ?? [1,2,3,4,5], daily_times:Object.fromEntries(days.map((_,index)=>[index+1,{start_time:shift.daily_times?.[index+1]?.start_time?.slice(0,5)??shift.start_time.slice(0,5),end_time:shift.daily_times?.[index+1]?.end_time?.slice(0,5)??shift.end_time.slice(0,5),grace_minutes:Number(shift.daily_times?.[index+1]?.grace_minutes??shift.grace_minutes)}])) as Record<string,DayTimes>, activate_all:canActivate});
    const selected: number[] = form.data.weekdays;
    const changeDay = (day:number,field:keyof DayTimes,value:string|number) => form.setData(current=>({...current,daily_times:{...current.daily_times,[day]:{...current.daily_times[day],[field]:value}}}));
    const applyBkkHours = () => form.setData({...form.data,start_time:'07:45',end_time:'17:00',weekdays:[1,2,3,4,5,6],daily_times:Object.fromEntries(days.map((_,index)=>[index+1,{start_time:'07:45',end_time:index===5?'12:00':'17:00',grace_minutes:form.data.grace_minutes}]))});
    return <form className="weekly-pattern-form" onSubmit={event=>{event.preventDefault();form.put(`/admin/shifts/${shift.id}`,{preserveScroll:true,preserveState:'errors',onError:()=>requestAnimationFrame(()=>document.getElementById('weekly-pattern-errors')?.scrollIntoView({block:'center',behavior:'smooth'}))});}}>
        {Object.values(form.errors).length>0&&<div id="weekly-pattern-errors" className="error" role="alert">{Object.values(form.errors).map((error,index)=><div key={index}>{error}</div>)}</div>}
        <label>Nama pola<input required maxLength={100} value={form.data.name} onChange={event=>form.setData('name',event.target.value)}/></label>
        <Workdays selected={selected} onChange={weekdays=>form.setData('weekdays',weekdays)}/>
        <div className="weekly-days-heading"><span>Jam kerja per hari (WIB)</span><button type="button" onClick={applyBkkHours}>Gunakan jam BKK Jateng</button></div>
        <DailyTimes selected={selected} times={form.data.daily_times} onChange={changeDay}/>
        {canActivate&&<label className="weekly-apply-all"><input type="checkbox" checked={form.data.activate_all} onChange={event=>form.setData('activate_all',event.target.checked)}/><span><strong>Terapkan untuk seluruh pegawai</strong><small>{employeeCount.toLocaleString('id-ID')} pegawai aktif, termasuk pegawai baru dari SIMPEG. Berlaku mulai hari ini.</small></span></label>}
        <p className="weekly-policy-hint"><Info size={15}/><span>Jadwal reguler melewati libur nasional dan cuti bersama. Penugasan khusus Satpam dan jadwal absen 24 jam tetap mengikuti hari yang ditetapkan.</span></p>
        <div className="weekly-form-footer"><small>{form.data.activate_all?'Jadwal khusus per pegawai tetap diprioritaskan.':'Pola disimpan tanpa mengganti jadwal aktif seluruh pegawai.'}</small><button className="primary" disabled={form.processing||!selected.length}><Check size={17}/>{form.processing?'Menyimpan...':form.data.activate_all?'Simpan & aktifkan':'Simpan pola'}</button></div>
    </form>;
}

function HolidayCalendar({data,isAdmin,serverDate,filters,open}:any) {
    const [month,setMonth]=useState(Number(serverDate.slice(5,7))-1);
    const [selected,setSelected]=useState(serverDate);
    const [syncing,setSyncing]=useState(false);
    const attempted=useRef<number[]>([]);
    const year:number=data.calendarYear;
    const state=data.holidaySync;
    const sync=(force:boolean)=>router.post('/admin/holidays/sync',{year,force},{preserveScroll:true,preserveState:true,onStart:()=>setSyncing(true),onFinish:()=>setSyncing(false)});
    useEffect(()=>{
        const stale=!state?.last_success_at||Date.now()-Date.parse(state.last_success_at+'Z')>86400000;
        if(isAdmin&&data.canActivateAll&&stale&&!attempted.current.includes(year)) {attempted.current.push(year);sync(false);}
    },[year]);
    const changeYear=(value:number)=>router.get('/admin/schedules',{...filters,calendar_year:value},{preserveScroll:true,preserveState:true});
    const move=(direction:number)=>{const next=month+direction;if(next<0){setMonth(11);changeYear(year-1);}else if(next>11){setMonth(0);changeYear(year+1);}else setMonth(next);};
    const first=(new Date(year,month,1).getDay()+6)%7;
    const count=new Date(year,month+1,0).getDate();
    const holidays:any[]=data.holidays;
    const monthHolidays=holidays.filter(item=>Number(item.date.slice(5,7))===month+1);
    const selectedHoliday=holidays.find(item=>item.date===selected);
    const key=(day:number)=>`${year}-${String(month+1).padStart(2,'0')}-${String(day).padStart(2,'0')}`;
    return <section className="panel holiday-calendar"><div className="panel-heading"><div><h2>Kalender hari libur</h2><p>Libur nasional dan cuti bersama Indonesia</p></div><CalendarDays size={22}/></div>
        <div className="holiday-calendar-body"><div className="holiday-month-controls"><button className="icon-button" type="button" aria-label="Bulan sebelumnya" disabled={year===2020&&month===0} onClick={()=>move(-1)}><ChevronLeft size={18}/></button><SelectControl label="Bulan kalender" value={month} options={months.map((label,value)=>({value,label}))} onChange={value=>setMonth(Number(value))}/><SelectControl label="Tahun kalender" value={year} options={Array.from({length:81},(_,index)=>({value:2020+index,label:String(2020+index)}))} onChange={value=>changeYear(Number(value))}/><button className="icon-button" type="button" aria-label="Bulan berikutnya" disabled={year===2100&&month===11} onClick={()=>move(1)}><ChevronRight size={18}/></button></div>
            <div className="holiday-grid" role="group" aria-label={`${months[month]} ${year}`}>{days.map(day=><span className="holiday-weekday" key={day}>{day.slice(0,3)}</span>)}{Array.from({length:first},(_,index)=><span key={`blank-${index}`} />)}{Array.from({length:count},(_,index)=>{const date=key(index+1);const holiday=holidays.find(item=>item.date===date);return <button type="button" key={date} onClick={()=>setSelected(date)} aria-label={`${index+1} ${months[month]} ${year}${holiday?': '+holiday.name:''}`} aria-pressed={selected===date} className={`${holiday?'is-holiday':''} ${selected===date?'is-selected':''} ${serverDate===date?'is-today':''}`}><span>{index+1}</span>{holiday&&<i/>}</button>;})}</div>
            <div className="holiday-legend"><span><i/>Hari libur</span><span><i/>Hari ini</span></div>
            {selectedHoliday&&<div className="selected-holiday"><strong>{new Date(selected+'T12:00:00').toLocaleDateString('id-ID',{day:'numeric',month:'long'})}</strong><span>{selectedHoliday.name}</span></div>}
            <div className="holiday-month-list"><h3>{monthHolidays.length?`Hari libur ${months[month]}`:'Tidak ada hari libur bulan ini'}</h3>{monthHolidays.map(holiday=><button type="button" key={holiday.id} onClick={()=>setSelected(holiday.date)}><span>{Number(holiday.date.slice(8,10))}<small>{months[month].slice(0,3)}</small></span><div>{holiday.name}<small>{holiday.source==='national-collective-leave'?'Cuti bersama':holiday.source?'Libur nasional':'Ditambahkan admin'}</small></div></button>)}</div>
            <div className="holiday-sync-state" role="status"><span className={`holiday-sync-dot ${state?.status==='failed'?'failed':''}`}/><div><strong>{syncing?'Memperbarui hari libur...':state?.status==='success'?'Data tersinkron':state?.last_success_at?'Memakai data tersimpan':'Data belum tersedia'}</strong><small>{state?.last_success_at?`Terakhir berhasil: ${dateTime(state.last_success_at)} WIB`:'Menunggu data dari API hari libur.'}</small>{state?.status==='failed'&&<small className="holiday-sync-warning">{state.error}</small>}<small>{state?.provider||'API Hari Libur'} | Pembaruan otomatis harian</small></div></div>
            {isAdmin&&<div className="holiday-calendar-actions">{data.canActivateAll&&<button type="button" className="secondary" disabled={syncing} onClick={()=>sync(true)}><RefreshCw size={15}/>{syncing?'Memperbarui...':'Perbarui API'}</button>}<button type="button" className="text-button" onClick={()=>open({title:'Tambah hari libur internal',url:'/admin/holidays',fields:[{name:'date',label:'Tanggal',type:'date',required:true},{name:'name',label:'Nama hari libur',required:true}]})}><Plus size={15}/>Libur internal</button></div>}
        </div>
    </section>;
}

function FlexiblePositions({rules, options}: FlexiblePositionSettings) {
    const form = useForm({rules});
    const setPositions = (positions: string[]) => form.setData('rules', positions.map(position =>
        form.data.rules.find(rule => rule.position === position) ?? {position, weekdays: [1, 2, 3, 4, 5, 6, 7]},
    ));
    const toggleDay = (position: string, day: number) => form.setData('rules', form.data.rules.map(rule => rule.position === position
        ? {...rule, weekdays: rule.weekdays.includes(day) ? rule.weekdays.filter(value => value !== day) : [...rule.weekdays, day].sort((a, b) => a - b)}
        : rule));
    const missingWeekdays = form.data.rules.some(rule => rule.weekdays.length === 0);
    const satpam = form.data.rules.find(rule => rule.position === 'satpam');

    return <section className="panel">
        <div className="panel-heading"><div><h2>Absen 24 jam berdasarkan jabatan</h2><p>Clock In dan Clock Out tersedia 24 jam pada hari yang dipilih, termasuk hari libur yang jatuh pada hari tersebut.</p></div><Clock3 size={22} aria-hidden="true"/></div>
        <form className="weekly-settings-body flex flex-col gap-4" onSubmit={event => {
            event.preventDefault();
            form.put('/admin/schedules/flexible-positions', {preserveScroll: true});
        }}>
            <label>Jabatan
                <SelectControl label="Jabatan absen 24 jam" placeholder="Pilih jabatan dari SIMPEG" value={form.data.rules.map(rule => rule.position)} options={options} multiple disabled={form.processing} onChange={setPositions}/>
            </label>
            {satpam && <label className="weekly-apply-all">
                <input type="checkbox" checked={satpam.overnight_checkout ?? true} disabled={form.processing}
                    onChange={event=>form.setData('rules', form.data.rules.map(rule=>rule.position === satpam.position
                        ? {...rule, overnight_checkout: event.target.checked} : rule))}/>
                <span><strong>Izinkan Clock Out lintas hari Satpam</strong><small>Berlaku hingga 24 jam sejak Clock In, termasuk saat hari berikutnya libur.</small></span>
            </label>}
            {form.data.rules.map(rule => <fieldset key={rule.position} disabled={form.processing}>
                <legend className="mb-2 text-sm font-semibold">Hari kerja {options.find(option => option.value === rule.position)?.label ?? rule.position}</legend>
                <div className="weekly-days">{days.map((label, index) => {
                    const day = index + 1;
                    const checked = rule.weekdays.includes(day);
                    return <label className={checked ? 'checked' : ''} key={label}>
                        <input type="checkbox" checked={checked} aria-label={label} onChange={() => toggleDay(rule.position, day)}/>
                        {label.slice(0, 3)}
                    </label>;
                })}</div>
            </fieldset>)}
            <div className="flex flex-wrap items-center justify-end gap-3">
                {missingWeekdays && <p className="field-error" role="alert">Pilih minimal satu hari kerja untuk setiap jabatan.</p>}
                <button type="submit" className="primary" disabled={form.processing || !form.isDirty || missingWeekdays}>{form.processing ? 'Menyimpan…' : 'Simpan jadwal jabatan'}</button>
            </div>
            {Object.values(form.errors).length > 0 && <p className="field-error mt-2" role="alert">{Object.values(form.errors)[0]}</p>}
        </form>
    </section>;
}

export default function SchedulePage({data,isAdmin,serverDate,filters,offices,open}:any) {
    const active=data.activePattern;
    const snapshot=active?decode(active.shift_snapshot):null;
    const [selectedId,setSelectedId]=useState<number|undefined>(active?.shift_id??data.shifts[0]?.id);
    const selected=data.shifts.find((shift:any)=>shift.id===selectedId)??data.shifts[0];
    const [customOpen, setCustomOpen] = useState(false);
    const openSpecialSchedule = () => {
        const spec: FormSpec = {
            title: 'Penugasan jadwal khusus',
            description: 'Penugasan per jabatan mencakup pegawai aktif di kantor dalam cakupan Anda saat disimpan.',
            url: '/admin/schedules',
            initial: {assignment_target: 'employees', employee_ids: [], positions: [], from: serverDate, to: serverDate, weekdays_only: true},
            fields: [
                {name: 'assignment_target', label: 'Terapkan kepada', type: 'select', required: true, options: [
                    {value: 'employees', label: 'Per pegawai'}, {value: 'positions', label: 'Per jabatan'},
                ]},
                {name: 'employee_ids', label: 'Pegawai', type: 'multiselect', required: true, visibleWhen: values => values.assignment_target === 'employees', options: data.employees.map((employee: {id: number; name: string; nip: string}) => ({value: employee.id, label: `${employee.name} · ${employee.nip}`}))},
                {name: 'positions', label: 'Jabatan', type: 'multiselect', required: true, visibleWhen: values => values.assignment_target === 'positions', options: data.assignmentPositions},
                {name: 'shift_id', label: 'Pola jadwal', type: 'select', required: true, options: data.shifts.map((shift: {id: number; name: string}) => ({value: shift.id, label: shift.name}))},
                {name: 'from', label: 'Dari tanggal', type: 'date', required: true},
                {name: 'to', label: 'Sampai tanggal', type: 'date', required: true},
                {name: 'weekdays_only', label: 'Senin-Jumat saja', type: 'checkbox'},
            ],
        };
        open(spec);
    };
    return <><div className="weekly-page-summary"><span><Clock3 size={17}/>{data.shifts.length} pola jadwal</span><span><Users size={17}/>{data.employeeCount.toLocaleString('id-ID')} pegawai aktif</span></div>
        <div className="weekly-page-grid"><section className="panel weekly-settings"><div className="panel-heading"><div><h2>Pola kerja mingguan</h2><p>Pilih pola dan tentukan hari kerja pegawai.</p></div>{isAdmin&&<button type="button" className="text-button" onClick={()=>open({title:'Tambah pola kerja',url:'/admin/shifts',initial:{grace_minutes:0},fields:[{name:'name',label:'Nama pola',required:true},{name:'start_time',label:'Jam masuk (WIB)',type:'time',required:true},{name:'end_time',label:'Jam pulang (WIB)',type:'time',required:true},{name:'grace_minutes',label:'Toleransi keterlambatan (menit)',type:'number',min:0,max:120,required:true}]})}><Plus size={16}/>Tambah pola</button>}</div>
            <div className="weekly-settings-body">{active?<div className="weekly-active-note"><span><Check size={16}/></span><div><strong>{snapshot.name} aktif untuk seluruh pegawai</strong><small>{patternSummary(snapshot,decode(active.weekdays))} WIB | sejak {active.effective_from}</small></div></div>:<div className="info-line"><Info size={17}/>Belum ada pola mingguan yang diaktifkan untuk seluruh pegawai.</div>}
            <div className="weekly-pattern-options">{data.shifts.map((shift:any,index:number)=><div key={shift.id} className={`weekly-pattern-row ${selected?.id===shift.id?'is-selected':''}`}><label><span className="weekly-pattern-number">{index+1}.</span><input type="checkbox" checked={selected?.id===shift.id} onChange={()=>setSelectedId(shift.id)} aria-label={`Pilih pola ${shift.name}`}/><div><strong>{shift.name}</strong><small>{patternSummary(shift,shift.weekdays??[1,2,3,4,5])} WIB</small></div>{active?.shift_id===shift.id&&<span className="weekly-active-badge">Aktif</span>}</label>{isAdmin&&data.canActivateAll&&<button type="button" className="employee-action" style={{color:active?.shift_id===shift.id?undefined:'#bd3446'}} disabled={active?.shift_id===shift.id} title={active?.shift_id===shift.id?'Pola aktif tidak dapat dihapus':'Hapus pola'} aria-label={`Hapus pola ${shift.name}`} onClick={()=>open({title:`Hapus pola ${shift.name}?`,description:'Pola akan dihapus dari pilihan. Riwayat jadwal yang telah tercatat tetap tersimpan.',url:`/admin/shifts/${shift.id}`,method:'delete',submitLabel:'Hapus pola',initial:{},fields:[]})}><Trash2 size={17}/></button>}</div>)}</div>
            {selected?(isAdmin?<PatternForm key={selected.id+':'+selected.updated_at} shift={selected} canActivate={data.canActivateAll} employeeCount={data.employeeCount}/>:<p className="muted">{(selected.weekdays??[1,2,3,4,5]).map((day:number)=>days[day-1]).join(', ')}</p>):<p className="muted">Tambahkan pola kerja untuk memulai.</p>}
            </div></section>
            <div className="min-w-0">
                <HolidayCalendar {...{data,isAdmin,serverDate,filters,open}}/>
                {data.flexiblePositions && <FlexiblePositions key={JSON.stringify(data.flexiblePositions.rules)} {...data.flexiblePositions}/>}
            </div>
        </div>
        <section className="panel weekly-manual">
            <div className="panel-heading">
                <div><h2>Penugasan jadwal khusus</h2><p>Tetapkan hari dan jam kerja untuk pegawai.</p></div>
                {isAdmin&&<div className="flex flex-wrap gap-2">
                    <button type="button" className="secondary" onClick={openSpecialSchedule}>Pakai pola tersimpan</button>
                    <button type="button" className="primary" onClick={()=>setCustomOpen(true)}><Plus size={16}/>Jadwal khusus pegawai</button>
                </div>}
            </div>
            <DataTable headers={['Pegawai','Jadwal khusus','Mulai','Sampai','Tindakan']} empty={!data.customSchedules.data.length} emptyTitle="Belum ada penugasan berulang">
                {data.customSchedules.data.map((row: CustomAssignment) => {
                    const employee = data.employees.find((item: Candidate) => item.id === row.employee_id);
                    const expired = Boolean(row.ends_on && row.ends_on < serverDate);
                    return <tr key={row.id}>
                        <td>{employee?.name}</td><td>{data.shiftNames[row.shift_id]}</td><td>{row.starts_on}</td>
                        <td>{row.ends_on || 'Tanpa batas tanggal'}</td>
                        <td>{isAdmin && !expired && <button type="button" className="danger-button" onClick={()=>open({
                            title:'Hentikan penugasan?',
                            description:'Jadwal khusus untuk '+employee?.name+' dihentikan mulai hari ini dan dihapus dari daftar. Kehadiran yang sudah tercatat tetap tersimpan.',
                            url:`/admin/schedules/custom/${row.id}`,method:'delete',submitLabel:'Hentikan penugasan',fields:[],
                        })}>Hentikan</button>}</td>
                    </tr>;
                })}
            </DataTable>
            <Pagination rows={data.customSchedules}/>
        </section>
        {data.rows.total > 0 && <section className="panel weekly-manual">
            <div className="panel-heading"><h2>Penugasan per tanggal</h2></div>
            <DataTable headers={['Tanggal','Pegawai','Pola jadwal','Tindakan']}>
                {data.rows.data.map((row:any)=><tr key={row.id}>
                    <td>{row.work_date}</td><td>{data.employees.find((employee:Candidate)=>employee.id===row.employee_id)?.name}</td>
                    <td>{data.shiftNames?.[row.shift_id]}</td>
                    <td>{isAdmin && row.work_date >= serverDate && <button type="button" className="danger-button" onClick={()=>open({
                        title:'Hapus penugasan tanggal ini?',
                        description:`Penugasan pada ${row.work_date} akan dihapus. Kehadiran yang sudah tercatat tetap tersimpan.`,
                        url:`/admin/schedules/daily/${row.id}`,method:'delete',submitLabel:'Hapus penugasan',fields:[],
                    })}>Hapus</button>}</td>
                </tr>)}
            </DataTable>
            <Pagination rows={data.rows}/>
        </section>}
        {customOpen && <CustomScheduleDialog employees={data.employees} offices={offices} serverDate={serverDate} onClose={()=>setCustomOpen(false)}/>}
    </>;
}
