import ApplicationTheme from '../application-theme';
import React, { useEffect, useState } from 'react';
import { Head, useForm, usePage } from '@inertiajs/react';
import { ShieldCheck, ArrowRight, Eye, EyeOff, UserRound, LockKeyhole, CircleHelp, ChevronDown } from 'lucide-react';
import '../../css/login.css';
import '../../css/application-theme.css';

const headlines = ['Layanan tetap dekat.', 'Absensi lebih mudah.', 'Kelola tim lebih rapi.'];

function TypedHeadline() {
    const [text, setText] = useState(headlines[0]);
    useEffect(() => {
        const preference = window.matchMedia('(prefers-reduced-motion: reduce)');
        let timer: ReturnType<typeof setTimeout> | undefined;
        let phrase = 0, count = headlines[0].length, deleting = true;
        const tick = () => {
            if (preference.matches) return;
            const current = headlines[phrase];
            count += deleting ? -1 : 1;
            setText(current.slice(0, count));
            let delay = deleting ? 35 : 70;
            if (count === 0) { phrase = (phrase + 1) % headlines.length; deleting = false; delay = 350; }
            else if (count === current.length && !deleting) { deleting = true; delay = 2800; }
            timer = setTimeout(tick, delay);
        };
        const start = () => {
            clearTimeout(timer);
            phrase = 0; count = headlines[0].length; deleting = true;
            setText(headlines[0]);
            if (!preference.matches) timer = setTimeout(tick, 3200);
        };
        start(); preference.addEventListener('change', start);
        return () => { clearTimeout(timer); preference.removeEventListener('change', start); };
    }, []);
    return <h1 aria-label="Kehadiran tercatat. Layanan tetap dekat.">
        <span aria-hidden="true">Kehadiran tercatat.</span>
        <span className="login-typed-line" aria-hidden="true">{text}<span className="login-type-cursor"/></span>
    </h1>;
}

export default function Login() {
    const { flash, sessionNotice } = usePage<{ flash: { warning?: string | null }; sessionNotice?: string | null }>().props;
    const form = useForm({username: '', password: ''});
    const [showPassword, setShowPassword] = useState(false);
    const [showHelp, setShowHelp] = useState(false);
    return <div className="login-screen login-with-illustration">
        <ApplicationTheme/><Head title="Masuk"/>
        <section className="login-story" aria-label="SEMAR BKK Jawa Tengah">
            <div className="brand"><img className="brand-logo" src="/images/semar-logo.svg" alt="SEMAR BKK Jawa Tengah" width="353" height="96" decoding="async"/></div>
            <div className="login-story-content">
                <div className="login-story-copy">
                    <span className="eyebrow">SISTEM KEHADIRAN PEGAWAI</span>
                    <TypedHeadline/>
                    <p>Kelola kehadiran, lokasi absensi, dan pengajuan pegawai dalam satu tempat.</p>
                </div>
                <div className="login-illustration">
                    <img src="/images/siabsen-login-team.webp" alt="Ilustrasi tim pegawai mengelola absensi, kalender, dan verifikasi lokasi" width="1000" height="750" fetchPriority="high" decoding="async"/>
                </div>
            </div>
            <small>SEMAR BKK Jateng · Administrasi SDM</small>
        </section>
        <main className="login-form" aria-labelledby="login-title"><div className="login-form-inner">
            <div className="login-access-header">
                <span className="login-access-icon"><ShieldCheck size={26} aria-hidden="true"/></span>
                <div><strong>AKSES ADMINISTRATOR</strong><span>SEMAR · BKK Jawa Tengah</span></div>
            </div>
            <h2 id="login-title">Selamat datang<br/>kembali</h2>
            <p className="muted">Masuk untuk mengelola kehadiran pegawai.</p>
            {(flash?.warning || sessionNotice) && <div className="info-line mb-5" role="status">{flash?.warning || sessionNotice}</div>}
            <form onSubmit={event => {event.preventDefault(); form.post('/login', {
                onHttpException: response => {
                    if ([401, 404, 419].includes(response.status)) {
                        form.reset('password');
                        window.location.replace('/login?refresh=1');
                        return false;
                    }
                },
            });}}>
                <div className="login-field">
                    <label htmlFor="login-username">Username atau email</label>
                    <div className="login-input-wrap"><UserRound size={20} aria-hidden="true"/><input id="login-username" name="username" type="text" autoComplete="username" required aria-invalid={!!form.errors.username} aria-describedby={form.errors.username?'login-username-error':undefined} value={form.data.username} onChange={event=>form.setData('username',event.target.value)} placeholder="Masukkan username"/></div>
                    {form.errors.username&&<p className="login-field-error" role="alert" id="login-username-error">{form.errors.username}</p>}
                </div>
                <div className="login-field">
                    <label htmlFor="login-password">Kata sandi</label>
                    <div className="login-input-wrap"><LockKeyhole size={20} aria-hidden="true"/><input id="login-password" name="password" type={showPassword?'text':'password'} autoComplete="current-password" required aria-invalid={!!form.errors.password} aria-describedby="login-account-hint" value={form.data.password} onChange={event=>form.setData('password',event.target.value)} placeholder="Masukkan kata sandi"/><button type="button" className="icon-button" aria-label={showPassword?'Sembunyikan kata sandi':'Tampilkan kata sandi'} aria-pressed={showPassword} onClick={()=>setShowPassword(!showPassword)}>{showPassword?<EyeOff size={20}/>:<Eye size={20}/>}</button></div>
                    {form.errors.password&&<p className="login-field-error" role="alert">{form.errors.password}</p>}
                    <p className="login-account-hint" id="login-account-hint"><ShieldCheck size={16} aria-hidden="true"/><span>Gunakan akun yang diberikan Admin SDM.</span></p>
                </div>
                {Object.entries(form.errors).filter(([key])=>!['username','password'].includes(key)).map(([key,error])=><div className="error" role="alert" key={key}>{error}</div>)}
                <button className="primary full login-submit" disabled={form.processing}><span>{form.processing?'Memproses…':'Masuk ke SEMAR'}</span><ArrowRight size={21} aria-hidden="true"/></button>
            </form>
            <div className="login-support">
                <CircleHelp size={26} aria-hidden="true"/>
                <div><strong>Perlu bantuan akses?</strong><button type="button" aria-expanded={showHelp} aria-controls="login-support-detail" onClick={()=>setShowHelp(!showHelp)}>Hubungi Admin SDM<ChevronDown size={14} aria-hidden="true" style={{transform:showHelp?'rotate(180deg)':undefined}}/></button>
                    {showHelp&&<p id="login-support-detail">Hubungi Admin SDM di unit kerja Anda untuk bantuan akun atau pemulihan akses.</p>}
                </div>
            </div>
        </div><small className="login-copyright">© {new Date().getFullYear()} PT BPR BKK Jateng (Perseroda)</small></main>
    </div>;
}
