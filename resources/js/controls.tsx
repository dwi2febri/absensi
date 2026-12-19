import React, { useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { CalendarDays, Clock3, Minus, Plus, Check, ChevronDown, ChevronLeft, ChevronRight, Search } from 'lucide-react';

type Option = { value: string | number; label: string; disabled?: boolean };
type Anchor = React.RefObject<HTMLButtonElement | null>;

function ControlPopover({ anchor, children, className = '', width = 280 }: {
    anchor: Anchor; children: React.ReactNode; className?: string; width?: number;
}) {
    const ref = useRef<HTMLDivElement>(null);
    useLayoutEffect(() => {
        const popup = ref.current;
        if (!popup || !anchor.current) return;
        popup.showPopover?.();
        const viewport = window.visualViewport;
        const position = () => {
            if (!anchor.current) return;
            const box = anchor.current.getBoundingClientRect();
            const zoom = (popup as HTMLElement & { currentCSSZoom?: number }).currentCSSZoom
                || Number.parseFloat(getComputedStyle(document.documentElement).zoom) || 1;
            const gap = 6 * zoom;
            const edge = 12;
            const left = (viewport?.offsetLeft ?? 0) + edge;
            const right = left + (viewport?.width ?? window.innerWidth) - edge * 2;
            const top = (viewport?.offsetTop ?? 0) + edge;
            const bottom = top + (viewport?.height ?? window.innerHeight) - edge * 2;
            const physicalWidth = Math.max(1, Math.min(right - left, Math.max(box.width, width * zoom)));
            popup.style.width = `${physicalWidth / zoom}px`;
            popup.style.left = `${Math.max(left, Math.min(box.left, right - physicalWidth)) / zoom}px`;
            popup.style.maxHeight = 'none';
            const preferredHeight = popup.getBoundingClientRect().height;
            const roomBelow = bottom - box.bottom - gap;
            const roomAbove = box.top - top - gap;
            const above = roomBelow < preferredHeight && roomAbove > roomBelow;
            const available = Math.min(bottom - top, Math.max(Math.min(preferredHeight, 180 * zoom), above ? roomAbove : roomBelow));
            popup.style.maxHeight = `${available / zoom}px`;
            const height = popup.getBoundingClientRect().height;
            const anchorTop = above ? box.top - gap - height : box.bottom + gap;
            popup.style.top = `${Math.max(top, Math.min(anchorTop, bottom - height)) / zoom}px`;
        };
        position();
        const resize = new ResizeObserver(position);
        resize.observe(popup);
        window.addEventListener('resize', position);
        window.addEventListener('scroll', position, true);
        viewport?.addEventListener('resize', position);
        viewport?.addEventListener('scroll', position);
        popup.querySelector<HTMLElement>('[data-control-autofocus]')?.focus({preventScroll:true});
        return () => {
            resize.disconnect();
            window.removeEventListener('resize', position);
            window.removeEventListener('scroll', position, true);
            viewport?.removeEventListener('resize', position);
            viewport?.removeEventListener('scroll', position);
            if (popup.matches(':popover-open')) popup.hidePopover();
        };
    }, [anchor, width]);
    return <div ref={ref} popover="manual" className={`control-popover ${className}`} data-control-popup>{children}</div>;
}

function useDismiss(root: React.RefObject<HTMLSpanElement | null>, open: boolean, close: () => void) {
    useEffect(() => {
        if (!open) return;
        const pointer = (event: PointerEvent) => {
            if (!root.current?.contains(event.target as Node)) close();
        };
        const focus = (event: FocusEvent) => { if (!root.current?.contains(event.target as Node)) close(); };
        const escape = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                close();
                root.current?.querySelector<HTMLButtonElement>('.control-trigger')?.focus();
            }
        };
        document.addEventListener('pointerdown', pointer, true);
        document.addEventListener('keydown', escape, true);
        document.addEventListener('focusin', focus);
        return () => {
            document.removeEventListener('pointerdown', pointer, true);
            document.removeEventListener('keydown', escape, true);
            document.removeEventListener('focusin', focus);
        };
    }, [open, root, close]);
}

export function SelectControl({ value, onChange, options, label, placeholder = 'Pilih…', multiple = false, required = false, disabled = false }: {
    value: string | number | (string | number)[]; onChange: (value: any) => void;
    options: Option[]; label: string; placeholder?: string; multiple?: boolean; required?: boolean; disabled?: boolean;
}) {
    const root = useRef<HTMLSpanElement>(null);
    const anchor = useRef<HTMLButtonElement>(null);
    const id = useId();
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [active, setActive] = useState(0);
    const [invalid, setInvalid] = useState(false);
    const selected = (Array.isArray(value) ? value : [value ?? '']).map(String);
    const chosen = options.filter(option => selected.includes(String(option.value)));
    const filtered = options.filter(option => option.label.toLocaleLowerCase('id-ID').includes(query.toLocaleLowerCase('id-ID')));
    const searchable = options.length > 6;
    useDismiss(root, open, () => setOpen(false));
    useEffect(() => setActive(0), [query]);
    useEffect(() => {
        root.current?.querySelector<HTMLElement>(`[data-option-index="${active}"]`)?.scrollIntoView({ block: 'nearest' });
    }, [active, open]);
    const toggle = () => {
        setQuery('');
        setActive(Math.max(0, options.findIndex(option => selected.includes(String(option.value)))));
        setOpen(!open);
    };
    const pick = (option: Option) => {
        if (option.disabled) return;
        const key = String(option.value);
        onChange(multiple ? (selected.includes(key) ? selected.filter(item => item !== key) : [...selected.filter(Boolean), key]) : key);
        setInvalid(false);
        if (!multiple) { setOpen(false); anchor.current?.focus(); }
    };
    const navigate = (event: React.KeyboardEvent) => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            setActive(index => Math.max(0, Math.min(filtered.length - 1, index + (event.key === 'ArrowDown' ? 1 : -1))));
        } else if (event.key === 'Enter') {
            event.preventDefault();
            if (filtered[active]) pick(filtered[active]);
        } else if (event.key === 'Tab') {
            setOpen(false);
            anchor.current?.focus();
        } else if (event.key === 'Home' && event.target === event.currentTarget) {
            event.preventDefault(); setActive(0);
        } else if (event.key === 'End' && event.target === event.currentTarget) {
            event.preventDefault(); setActive(filtered.length - 1);
        }
    };
    return <span ref={root} className="custom-control select-control">
        <button ref={anchor} type="button" className={`control-trigger ${invalid ? 'is-invalid' : ''}`} disabled={disabled}
            role="combobox" aria-label={label} aria-expanded={open} aria-controls={open ? id : undefined} aria-haspopup="listbox" aria-invalid={invalid}
            onClick={toggle} onKeyDown={event => {
                if (['ArrowDown', 'ArrowUp'].includes(event.key)) { event.preventDefault(); if (!open) toggle(); }
            }}>
            <span className={!chosen.length ? 'control-placeholder' : ''}>{chosen[0]?.label || placeholder}{multiple && chosen.length > 1 && <span className="control-selection-count"> +{chosen.length - 1}</span>}</span>
            <ChevronDown size={16} className={open ? 'control-chevron-open' : ''}/>
        </button>
        <select className="control-validation" aria-hidden="true" tabIndex={-1} multiple={multiple} required={required} disabled={disabled}
            value={multiple ? selected : selected[0]} onChange={() => {}} onFocus={() => anchor.current?.focus()}
            onInvalid={event => { event.preventDefault(); setInvalid(true); anchor.current?.focus(); }}>
            {!multiple && <option value="">{placeholder}</option>}
            {options.map(option => <option key={option.value} value={option.value}>{option.label}</option>)}
        </select>
        {invalid && <span className="control-field-error">Pilih {label.toLocaleLowerCase('id-ID')}.</span>}
        {open && <ControlPopover anchor={anchor} className="select-popover">
            {searchable && <div className="control-search"><Search size={16}/><input className="search-input" data-control-autofocus type="text" value={query} onChange={event => setQuery(event.target.value)}
                placeholder={`Cari ${label.toLocaleLowerCase('id-ID')}…`} aria-label={`Cari ${label}`} role="searchbox" aria-controls={id}
                aria-activedescendant={filtered[active] ? `${id}-${active}` : undefined} onKeyDown={navigate}/></div>}
            <div id={id} role="listbox" aria-label={label} aria-multiselectable={multiple || undefined} className="control-options"
                tabIndex={searchable ? -1 : 0} data-control-autofocus={searchable ? undefined : true} onKeyDown={searchable ? undefined : navigate}
                aria-activedescendant={filtered[active] ? `${id}-${active}` : undefined}>
                {filtered.length ? filtered.map((option, index) => {
                    const checked = selected.includes(String(option.value));
                    return <button key={option.value} id={`${id}-${index}`} type="button" role="option" aria-selected={checked} aria-disabled={option.disabled || undefined} disabled={option.disabled} tabIndex={-1}
                        data-option-index={index} className={`control-option ${checked ? 'is-selected' : ''} ${active === index ? 'is-active' : ''}`}
                        onMouseEnter={() => setActive(index)} onMouseDown={event => event.preventDefault()} onClick={() => pick(option)}>
                        {multiple && <span className={`control-check ${checked ? 'checked' : ''}`}>{checked && <Check size={12}/>}</span>}
                        <span>{option.label}</span>{!multiple && checked && <Check size={16}/>}</button>;
                }) : <div className="control-no-results">Tidak ada hasil untuk “{query}”.</div>}
            </div>
            <div className="control-popover-footer"><span>{multiple ? `${chosen.length} dipilih` : `${filtered.length} pilihan`}</span>
                {multiple && <button type="button" onClick={() => { setOpen(false); anchor.current?.focus(); }}>Selesai</button>}</div>
        </ControlPopover>}
    </span>;
}

const months = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
const localISO = (date: Date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
const parseISO = (value: string) => { const [year, month, day] = value.split('-').map(Number); return new Date(year, month - 1, day, 12); };
const todayISO = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Jakarta', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());

export function DateControl({ value = '', onChange, label, min, max, required = false, disabled = false, monthOnly = false }: {
    value?: string; onChange: (value: string) => void; label: string; min?: string; max?: string; required?: boolean; disabled?: boolean; monthOnly?: boolean;
}) {
    const root = useRef<HTMLSpanElement>(null);
    const anchor = useRef<HTMLButtonElement>(null);
    const id = useId();
    const today = todayISO();
    const dateValue = (date: string) => monthOnly ? date.slice(0, 7) : date;
    const seed = value || dateValue(today);
    const bounded = min && seed < min ? min : max && seed > max ? max : seed;
    const initial = monthOnly ? bounded + '-01' : bounded;
    const initialView = monthOnly ? 'months' : 'days';
    const displayValue = value ? parseISO(monthOnly ? value + '-01' : value).toLocaleDateString('id-ID',
        monthOnly ? { month: 'long', year: 'numeric' } : { day: '2-digit', month: 'short', year: 'numeric' }) : '';
    const [open, setOpen] = useState(false);
    const [month, setMonth] = useState(() => parseISO(initial));
    const [cursor, setCursor] = useState(initial);
    const [view, setView] = useState<'days' | 'months' | 'years'>(initialView);
    const [invalid, setInvalid] = useState(false);
    useDismiss(root, open, () => setOpen(false));
    const allowed = (date: string) => (!min || dateValue(date) >= min) && (!max || dateValue(date) <= max);
    const choose = (date: string) => {
        if (!allowed(date)) return;
        onChange(dateValue(date)); setInvalid(false); setOpen(false); anchor.current?.focus();
    };
    const show = () => {
        setMonth(parseISO(initial)); setCursor(initial); setView(initialView); setOpen(!open);
    };
    const year = month.getFullYear();
    const monthIndex = month.getMonth();
    const first = new Date(year, monthIndex, 1, 12);
    const offset = (first.getDay() + 6) % 7;
    const yearStart = Math.floor(year / 12) * 12;
    const move = (step: number) => { const next = new Date(year + (view === 'months' ? step : view === 'years' ? step * 12 : 0), monthIndex + (view === 'days' ? step : 0), 1, 12); setMonth(next); setCursor(localISO(next)); };
    const keyDown = (event: React.KeyboardEvent) => {
        if (view !== 'days') return;
        const next = parseISO(cursor);
        const delta: Record<string, number> = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };
        if (event.key in delta) next.setDate(next.getDate() + delta[event.key]);
        else if (event.key === 'PageUp' || event.key === 'PageDown') { const targetMonth = next.getMonth() + (event.key === 'PageUp' ? -1 : 1) * (event.shiftKey ? 12 : 1); const lastDay = new Date(next.getFullYear(), targetMonth + 1, 0).getDate(); next.setFullYear(next.getFullYear(), targetMonth, Math.min(next.getDate(), lastDay)); }
        else if (event.key === 'Home') next.setDate(next.getDate() - (next.getDay() + 6) % 7);
        else if (event.key === 'End') next.setDate(next.getDate() + 6 - (next.getDay() + 6) % 7);
        else return;
        event.preventDefault();
        const date = localISO(next);
        if (allowed(date)) { setCursor(date); setMonth(next); requestAnimationFrame(() => root.current?.querySelector<HTMLButtonElement>(`[data-date="${date}"]`)?.focus()); }
    };
    return <span ref={root} className="custom-control date-control">
        <button ref={anchor} type="button" className={`control-trigger ${invalid ? 'is-invalid' : ''}`} disabled={disabled}
            aria-label={displayValue ? label + ': ' + displayValue : label}
            aria-haspopup="dialog" aria-expanded={open} aria-controls={open ? id : undefined} aria-invalid={invalid} onClick={show}>
            <span className={!value ? 'control-placeholder' : ''}>{displayValue || (monthOnly ? 'Pilih bulan' : 'Pilih tanggal')}</span><CalendarDays size={17}/>
        </button>
        <input type={monthOnly ? 'month' : 'date'} className="control-validation" tabIndex={-1} aria-hidden="true" value={value} min={min} max={max} required={required} disabled={disabled}
            onChange={() => {}} onFocus={() => anchor.current?.focus()} onInvalid={event => { event.preventDefault(); setInvalid(true); anchor.current?.focus(); }}/>
        {invalid && <span className="control-field-error">{monthOnly ? 'Pilih bulan yang sesuai.' : 'Pilih tanggal yang sesuai.'}</span>}
        {open && <ControlPopover anchor={anchor} className="calendar-popover" width={300}>
            <section id={id} role="dialog" aria-label={label} onKeyDown={keyDown}>
                <div className="calendar-heading"><button type="button" aria-label={view === 'days' ? 'Bulan sebelumnya' : 'Tahun sebelumnya'} onClick={() => move(-1)}><ChevronLeft size={17}/></button>
                    <button type="button" className="calendar-period" onClick={() => setView(view === 'days' ? 'months' : view === 'months' ? 'years' : initialView)}>{view === 'days' ? `${months[monthIndex]} ${year}` : view === 'months' ? year : `${yearStart}–${yearStart + 11}`}<ChevronDown size={13}/></button>
                    <button type="button" aria-label={view === 'days' ? 'Bulan berikutnya' : 'Tahun berikutnya'} onClick={() => move(1)}><ChevronRight size={17}/></button></div>
                {view === 'days' ? <><div className="calendar-weekdays">{['Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab', 'Min'].map(day => <span key={day}>{day}</span>)}</div>
                    <div className="calendar-days" role="group" aria-label={`${months[monthIndex]} ${year}`}>
                        {Array.from({ length: 42 }, (_, index) => {
                            const date = new Date(year, monthIndex, index - offset + 1, 12);
                            const iso = localISO(date); const otherMonth = date.getMonth() !== monthIndex;
                            return <button key={iso} type="button" data-date={iso} data-control-autofocus={iso === cursor ? true : undefined} tabIndex={iso === cursor ? 0 : -1}
                                className={`${otherMonth ? 'other-month' : ''} ${iso === today ? 'is-today' : ''} ${iso === value ? 'is-chosen' : ''}`}
                                aria-label={date.toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' })} aria-current={iso === today ? 'date' : undefined}
                                aria-pressed={iso === value} disabled={!allowed(iso)} onFocus={() => setCursor(iso)} onClick={() => choose(iso)}>{date.getDate()}</button>;
                        })}
                    </div></> : <div className="calendar-period-grid">{Array.from({ length: 12 }, (_, index) => <button key={index} type="button"
                        className={(view === 'months' ? monthIndex === index : year === yearStart + index) ? 'is-current-period' : ''}
                        disabled={monthOnly && view === 'months' && !allowed(localISO(new Date(year, index, 1, 12)))}
                        aria-label={view === 'months' ? `${months[index]} ${year}` : String(yearStart + index)}
                        aria-pressed={monthOnly && view === 'months' ? dateValue(localISO(new Date(year, index, 1, 12))) === value : undefined}
                        data-control-autofocus={monthOnly && (view === 'months' ? monthIndex === index : year === yearStart + index) ? true : undefined}
                        onClick={() => {
                            const next = new Date(view === 'months' ? year : yearStart + index, view === 'months' ? index : monthIndex, 1, 12);
                            if (monthOnly && view === 'months') {
                                choose(localISO(next));
                                return;
                            }
                            setMonth(next); setCursor(localISO(next)); setView(view === 'months' ? 'days' : 'months');
                            requestAnimationFrame(() => root.current?.querySelector<HTMLButtonElement>(view === 'months' ? `[data-date="${localISO(next)}"]:not(:disabled)` : '.calendar-period-grid .is-current-period')?.focus());
                        }}>
                        {view === 'months' ? months[index].slice(0, 3) : yearStart + index}</button>)}</div>}
                <div className="calendar-footer"><button type="button" disabled={!allowed(today)} onClick={() => choose(today)}>{monthOnly ? 'Bulan ini' : 'Hari ini'}</button>
                    {!required && value && <button type="button" onClick={() => { onChange(''); setOpen(false); anchor.current?.focus(); }}>Kosongkan</button>}
                    <span>WIB</span></div>
            </section>
        </ControlPopover>}
    </span>;
}


const twoDigits = (value: number) => String(value).padStart(2, '0');

export function TimeControl({value = '', onChange, label, required = false, disabled = false, min, max}: {
    value?: string; onChange: (value: string) => void; label: string; required?: boolean; disabled?: boolean; min?: string; max?: string;
}) {
    const root = useRef<HTMLSpanElement>(null);
    const anchor = useRef<HTMLButtonElement>(null);
    const id = useId();
    const [open, setOpen] = useState(false);
    const [invalid, setInvalid] = useState(false);
    const [hour, setHour] = useState('08');
    const [minute, setMinute] = useState('00');
    useDismiss(root, open, () => setOpen(false));
    useEffect(() => {
        if (!open) return;
        root.current?.querySelectorAll<HTMLElement>('.time-options').forEach(list=>{
            const selected = list.querySelector<HTMLElement>('[data-time-selected=true]');
            if (selected) {
                list.scrollTop = selected.offsetTop - (list.clientHeight - selected.offsetHeight) / 2;
            }
        });
    }, [open]);
    const valid = /^\d{1,2}$/.test(hour) && Number(hour)<24 && /^\d{1,2}$/.test(minute) && Number(minute)<60;
    const draft = `${twoDigits(Number(hour))}:${twoDigits(Number(minute))}`;
    const allowed = valid && (!min || draft>=min) && (!max || draft<=max);
    const close = () => {setOpen(false);anchor.current?.focus();};
    const commit = () => {if(!allowed)return;onChange(draft);setInvalid(false);close();};
    const show = () => {
        const parts = /^([01]\d|2[0-3]):([0-5]\d)/.exec(value);
        setHour(parts?.[1]??'08');setMinute(parts?.[2]??'00');setOpen(!open);
    };
    const adjust = (event:React.KeyboardEvent<HTMLInputElement>, current:string, limit:number, set:(value:string)=>void) => {
        const change = event.key==='ArrowUp'?1:event.key==='ArrowDown'?-1:0;
        if(change){event.preventDefault();set(twoDigits((Number(current)+change+limit)%limit));}
        if(event.key==='Home'||event.key==='End'){event.preventDefault();set(twoDigits(event.key==='Home'?0:limit-1));}
        if(event.key==='Enter'){event.preventDefault();commit();}
    };
    return <span className="custom-control time-control" ref={root}>
        <button ref={anchor} type="button" className={`control-trigger ${invalid?'is-invalid':''}`} disabled={disabled} aria-label={`${label}${value?': '+value.slice(0,5):''}`} aria-haspopup="dialog" aria-expanded={open} aria-controls={open?id:undefined} aria-invalid={invalid} onClick={show} onKeyDown={event=>{if(event.key==='ArrowDown'){event.preventDefault();if(!open)show();}}}>
            <span className={`time-control-value ${!value?'control-placeholder':''}`}><Clock3 size={17}/><span>{value?value.slice(0,5).replace(':',' : '):'Pilih waktu'}</span></span><span className="time-zone-label">24 jam</span>
        </button>
        <input type="time" className="control-validation" tabIndex={-1} aria-hidden="true" value={value.slice(0,5)} min={min} max={max} required={required} disabled={disabled} onChange={()=>{}} onFocus={()=>anchor.current?.focus()} onInvalid={event=>{event.preventDefault();setInvalid(true);anchor.current?.focus();}}/>
        {invalid&&<span className="control-field-error">Pilih waktu yang sesuai.</span>}
        {open&&<ControlPopover anchor={anchor} className="time-popover" width={280}><section role="dialog" id={id} aria-label={`Atur ${label.toLowerCase()}`} className="time-picker">
            <div className="time-picker-heading"><strong>Atur waktu</strong><span>Format 24 jam</span></div>
            <div className="time-entry"><div><span>Jam</span><input data-control-autofocus aria-label="Jam" type="text" inputMode="numeric" autoComplete="off" maxLength={2} role="spinbutton" aria-valuemin={0} aria-valuemax={23} aria-valuenow={hour?Number(hour):undefined} value={hour} onFocus={event=>event.target.select()} onChange={event=>setHour(event.target.value.replace(/[^0-9]/g,''))} onKeyDown={event=>adjust(event,hour,24,setHour)}/></div><span>:</span><div><span>Menit</span><input aria-label="Menit" type="text" inputMode="numeric" autoComplete="off" maxLength={2} role="spinbutton" aria-valuemin={0} aria-valuemax={59} aria-valuenow={minute?Number(minute):undefined} value={minute} onFocus={event=>event.target.select()} onChange={event=>setMinute(event.target.value.replace(/[^0-9]/g,''))} onKeyDown={event=>adjust(event,minute,60,setMinute)}/></div></div>
            <div className="time-columns">{[{label:'Jam',count:24,value:hour,set:setHour},{label:'Menit',count:60,value:minute,set:setMinute}].map(column=><div className="time-options" key={column.label} role="group" aria-label={`Pilihan ${column.label.toLowerCase()}`}>{Array.from({length:column.count},(_,index)=><button type="button" key={index} aria-pressed={column.value!==''&&Number(column.value)===index} data-time-selected={column.value!==''&&Number(column.value)===index} onClick={()=>column.set(twoDigits(index))}>{twoDigits(index)}{column.value!==''&&Number(column.value)===index&&<Check size={13}/>}</button>)}</div>)}</div>
            {!allowed&&<p className="time-picker-error" role="status">{!valid?'Isi jam 00-23 dan menit 00-59.':'Waktu di luar rentang yang diizinkan.'}</p>}
            <div className="time-picker-footer"><button type="button" onClick={close}>Batal</button><button type="button" disabled={!allowed} onClick={commit}>Gunakan waktu<Check size={14}/></button></div>
        </section></ControlPopover>}
    </span>;
}

export function NumberControl({value, onChange, label, min, max, step = 1, required = false, disabled = false}: {
    value: string | number; onChange: (value: string) => void; label: string; min?: number; max?: number; step?: number; required?: boolean; disabled?: boolean;
}) {
    const adjust = (direction:number) => {
        const current = value==='' ? (min??0) : Number(value);
        const next = Math.min(max??Infinity,Math.max(min??-Infinity,current+direction*step));
        onChange(String(Number(next.toFixed(8))));
    };
    return <span className={`number-control ${disabled?'is-disabled':''}`}>
        <button type="button" disabled={disabled||(value!==''&&min!==undefined&&Number(value)<=min)} onClick={()=>adjust(-1)} aria-label={`Kurangi ${label.toLowerCase()}`}><Minus size={15}/></button>
        <input aria-label={label} type="number" value={value} min={min} max={max} step={step} required={required} disabled={disabled} onChange={event=>onChange(event.target.value)}/>
        <button type="button" disabled={disabled||(value!==''&&max!==undefined&&Number(value)>=max)} onClick={()=>adjust(1)} aria-label={`Tambah ${label.toLowerCase()}`}><Plus size={15}/></button>
    </span>;
}
