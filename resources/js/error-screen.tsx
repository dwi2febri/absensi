import React, {useEffect, useState, type ReactNode} from 'react';
import {router} from '@inertiajs/react';
import messages from '../../public/errors/messages.json';
import '../../public/errors/theme.css';

type ErrorCode = keyof typeof messages;
export default function ErrorScreen({code = '500'}: {code?: ErrorCode}) {
    const page = messages[code];
    return <div className="semar-error-page"><header className="error-header"><img className="error-logo" src="/images/semar-logo.svg" alt="SEMAR BKK Jateng" width={170} height={46}/></header><main className="error-main"><section className="error-card" aria-labelledby="error-title"><div className="error-symbol" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.6} strokeLinecap="round" strokeLinejoin="round"><path d={page[4]}/></svg></div><div className="error-code">{code==='offline'?'KONEKSI':code}</div><h1 id="error-title">{page[0]}</h1><p className="error-description">{page[1]}</p><div className="error-actions">{page[3]==='retry'?<button type="button" className="error-button" onClick={()=>window.location.reload()}>{page[2]}</button>:<a className="error-button" href={page[3]==='login'?'/login':'/admin'}>{page[2]}</a>}{['500','502','504'].includes(code)&&<a className="error-button secondary" href="/admin">Ke Beranda</a>}</div></section></main><footer className="error-footer">SEMAR BKK Jateng</footer></div>;
}

export function ErrorResponseHandler({children}: {children: ReactNode}) {
    const [code, setCode] = useState<ErrorCode | null>(null);
    useEffect(()=>{
        if (code === null) return;
        const root = document.documentElement;
        const previousOverflow = root.style.overflow;
        const previousGutter = root.style.scrollbarGutter;
        root.style.overflow = 'hidden';
        root.style.scrollbarGutter = 'auto';
        return ()=>{
            root.style.overflow = previousOverflow;
            root.style.scrollbarGutter = previousGutter;
        };
    },[code]);
    useEffect(()=>{
        const network = router.on('networkError', event=>{event.preventDefault();setCode('offline');});
        const http = router.on('httpException', event=>{
            const status = String(event.detail.response.status);
            if (Object.hasOwn(messages,status)) {event.preventDefault();setCode(status as ErrorCode);}
        });
        const navigated = router.on('navigate', ()=>setCode(null));
        return ()=>{network();http();navigated();};
    },[]);
    return <>{children}{code&&<div className="semar-error-overlay"><ErrorScreen code={code}/></div>}</>;
}
