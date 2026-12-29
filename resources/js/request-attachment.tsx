import React, {useEffect, useId, useRef, useState} from 'react';
import {Download, Eye, FileText, RotateCcw, X, ZoomIn, ZoomOut} from 'lucide-react';

type Attachment = {url: string; name: string};
const attachmentUrl = (url: string, mode: 'preview' | 'thumbnail') => `${url}${url.includes('?') ? '&' : '?'}${mode}=1`;

type ImageView = {scale: number; x: number; y: number};

function ZoomableImage({url, name, onError}: Attachment & {onError: () => void}) {
    const viewport = useRef<HTMLDivElement>(null);
    const drag = useRef<{pointerId: number; x: number; y: number; originX: number; originY: number} | null>(null);
    const [view, setView] = useState<ImageView>({scale: 1, x: 0, y: 0});
    const [dragging, setDragging] = useState(false);
    const [size, setSize] = useState({width: 0, height: 0});
    const [natural, setNatural] = useState({width: 0, height: 0});
    const fit = natural.width && natural.height ? Math.min(size.width / natural.width, size.height / natural.height) : 0;
    const width = natural.width * fit, height = natural.height * fit;
    const constrain = (next: ImageView): ImageView => {
        const maxX = Math.max(0, (width * next.scale - size.width) / 2);
        const maxY = Math.max(0, (height * next.scale - size.height) / 2);
        return {...next, x: Math.max(-maxX, Math.min(maxX, next.x)), y: Math.max(-maxY, Math.min(maxY, next.y))};
    };
    const zoom = (amount: number) => setView(current => constrain({...current, scale: Math.max(1, Math.min(5, Math.round((current.scale + amount) * 100) / 100))}));
    const reset = () => {drag.current = null; setDragging(false); setView({scale: 1, x: 0, y: 0});};

    useEffect(() => {
        const element = viewport.current;
        if (!element) return;
        const observer = new ResizeObserver(([entry]) => setSize({width: entry.contentRect.width, height: entry.contentRect.height}));
        observer.observe(element);
        return () => observer.disconnect();
    }, []);

    useEffect(() => {
        setView(current => constrain(current));
        drag.current = null;
        setDragging(false);
    }, [size.width, size.height, width, height]);

    useEffect(() => {
        const element = viewport.current;
        if (!element) return;
        const wheel = (event: WheelEvent) => {
            event.preventDefault();
            if (event.deltaY === 0) return;
            const bounds = element.getBoundingClientRect();
            const point = {x: event.clientX - bounds.left - size.width / 2, y: event.clientY - bounds.top - size.height / 2};
            setView(current => {
                const scale = Math.max(1, Math.min(5, current.scale + (event.deltaY < 0 ? 0.25 : -0.25)));
                const ratio = scale / current.scale;
                return constrain({scale, x: point.x - (point.x - current.x) * ratio, y: point.y - (point.y - current.y) * ratio});
            });
        };
        element.addEventListener('wheel', wheel, {passive: false});
        return () => element.removeEventListener('wheel', wheel);
    }, [size.width, size.height, width, height]);

    return <div className="space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="flex items-center gap-2" role="group" aria-label="Zoom lampiran gambar">
                <button type="button" className="secondary" aria-label="Perkecil gambar" title="Perkecil gambar" disabled={view.scale <= 1} onClick={() => zoom(-0.25)}><ZoomOut size={18}/></button>
                <output className="min-w-14 text-center text-sm font-semibold" aria-label="Tingkat zoom">{Math.round(view.scale * 100)}%</output>
                <button type="button" className="secondary" aria-label="Perbesar gambar" title="Perbesar gambar" disabled={view.scale >= 5} onClick={() => zoom(0.25)}><ZoomIn size={18}/></button>
                <button type="button" className="secondary" onClick={reset}><RotateCcw size={16}/>Reset</button>
            </div>
            <p className="muted text-sm">Scroll untuk zoom. Drag gambar yang diperbesar untuk menggeser.</p>
        </div>
        <div ref={viewport} role="region" aria-label={`Gambar lampiran ${name}. Gunakan tombol tambah dan kurang untuk zoom, tombol panah untuk menggeser, dan angka nol untuk reset.`} tabIndex={0}
            className="relative grid w-full place-items-center overflow-hidden rounded-lg bg-slate-100 outline-offset-2"
            style={{height: '60vh', cursor: view.scale > 1 ? (dragging ? 'grabbing' : 'grab') : 'default', touchAction: view.scale > 1 ? 'none' : 'pan-y', userSelect: 'none'}}
            onDoubleClick={reset}
            onKeyDown={event => {
                if (['+', '=', '-', '0', 'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key)) event.preventDefault();
                if (event.key === '+' || event.key === '=') zoom(0.25);
                else if (event.key === '-') zoom(-0.25);
                else if (event.key === '0') reset();
                else if (event.key.startsWith('Arrow')) setView(current => constrain({...current, x: current.x + (event.key === 'ArrowLeft' ? 40 : event.key === 'ArrowRight' ? -40 : 0), y: current.y + (event.key === 'ArrowUp' ? 40 : event.key === 'ArrowDown' ? -40 : 0)}));
            }}
            onPointerDown={event => {
                if (view.scale <= 1 || event.button !== 0 || !event.isPrimary) return;
                event.preventDefault();
                event.currentTarget.focus({preventScroll: true});
                event.currentTarget.setPointerCapture(event.pointerId);
                drag.current = {pointerId: event.pointerId, x: event.clientX, y: event.clientY, originX: view.x, originY: view.y};
                setDragging(true);
            }}
            onPointerMove={event => {
                const start = drag.current;
                if (!start || start.pointerId !== event.pointerId) return;
                setView(current => constrain({...current, x: start.originX + event.clientX - start.x, y: start.originY + event.clientY - start.y}));
            }}
            onPointerUp={event => {
                if (drag.current?.pointerId !== event.pointerId) return;
                drag.current = null;
                setDragging(false);
                if (event.currentTarget.hasPointerCapture(event.pointerId)) event.currentTarget.releasePointerCapture(event.pointerId);
            }}
            onPointerCancel={() => {drag.current = null; setDragging(false);}}
            onLostPointerCapture={() => {drag.current = null; setDragging(false);}}>
            <img src={url} alt={`Lampiran ${name}`} draggable={false} className="pointer-events-none block max-w-none object-contain" style={{width: width || '100%', height: height || '100%', transform: `translate(${view.x}px, ${view.y}px) scale(${view.scale})`}}
                onLoad={event => setNatural({width: event.currentTarget.naturalWidth, height: event.currentTarget.naturalHeight})} onError={onError}/>
        </div>
    </div>;
}

function AttachmentPreview({url, name, onClose}: Attachment & {onClose: () => void}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const titleId = useId();
    const [preview, setPreview] = useState<{url: string; mime: string} | null>(null);
    const [error, setError] = useState('');

    useEffect(() => {
        dialog.current?.showModal();
        const overflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        return () => {document.body.style.overflow = overflow;};
    }, []);

    useEffect(() => {
        const controller = new AbortController();
        let objectUrl: string | undefined;
        fetch(attachmentUrl(url, 'preview'), {signal: controller.signal, credentials: 'same-origin'})
            .then(async response => {
                if (response.status === 415) throw new Error('Preview tersedia untuk gambar dan PDF. Unduh file ini untuk membukanya.');
                if (!response.ok || response.redirected) throw new Error('Lampiran belum dapat dimuat. Periksa akses Anda atau coba buka kembali.');
                const blob = await response.blob();
                if (controller.signal.aborted) return;
                if (!['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'].includes(blob.type)) {
                    throw new Error('Format file ini belum mendukung preview. Silakan unduh file.');
                }
                objectUrl = URL.createObjectURL(blob);
                setPreview({url: objectUrl, mime: blob.type});
            })
            .catch(cause => {
                if (!controller.signal.aborted) setError(cause instanceof Error ? cause.message : 'Lampiran belum dapat dimuat.');
            });
        return () => {controller.abort(); if (objectUrl) URL.revokeObjectURL(objectUrl);};
    }, [url]);

    return <dialog ref={dialog} className="modal modal-wide face-data-dialog border-0 p-0 backdrop:bg-slate-900/50" style={{position: 'fixed', inset: 'auto', top: '50%', left: '50%', transform: 'translate(-50%, -50%)', margin: 0, width: 'min(1100px, 94vw)', maxHeight: '90dvh', overflow: 'hidden'}} aria-labelledby={titleId} onCancel={onClose} onClose={onClose}>
        <header><div className="min-w-0"><h2 id={titleId}>Preview lampiran</h2><p className="break-words">{name}</p></div><button type="button" className="icon-button" aria-label="Tutup preview lampiran" onClick={onClose}><X size={20}/></button></header>
        <div className="face-data-content bg-slate-50" aria-busy={!preview && !error}>
            {!preview && !error && <p className="flex min-h-64 items-center justify-center gap-2" role="status"><FileText size={22}/>Memuat lampiran...</p>}
            {error && <div className="error" role="alert">{error}</div>}
            {preview && (preview.mime === 'application/pdf'
                ? <><iframe src={preview.url} title={`Preview PDF ${name}`} className="w-full rounded-lg border-0 bg-white" style={{height: '60vh'}}/><p className="muted mt-3 text-sm">Jika PDF tidak tampil di browser Anda, gunakan tombol Unduh.</p></>
                : <ZoomableImage url={preview.url} name={name} onError={() => setError('Gambar belum dapat ditampilkan. Silakan unduh file.')}/>)}
        </div>
        <footer className="face-dialog-footer"><a href={url} className="primary"><Download size={17}/>Download</a><button type="button" className="secondary" onClick={onClose}>Tutup</button></footer>
    </dialog>;
}

export default function RequestAttachment({url, name, inlinePreview, selection}: Attachment & {inlinePreview?: 'grid' | 'list'; selection?: React.ReactNode}) {
    const [open, setOpen] = useState(false);
    const [imageFailed, setImageFailed] = useState(false);
    const isImage = /\.(?:jpe?g|png|gif|webp)$/i.test(name);
    const isPdf = /\.pdf$/i.test(name);
    return <div className="min-w-0 space-y-2 py-1">
        {inlinePreview && <div className={`relative overflow-hidden rounded-lg bg-slate-100 ${inlinePreview === 'grid' ? 'h-48' : 'h-24 w-40'}`}>
            <button type="button" className="flex h-full w-full items-center justify-center gap-2 text-slate-500" aria-label={`Buka pratinjau ${name}`} onClick={() => setOpen(true)}>
                {isImage && !imageFailed
                    ? <img loading="lazy" decoding="async" src={attachmentUrl(url, 'thumbnail')} alt={name} className="h-full w-full object-contain" onError={() => setImageFailed(true)}/>
                    : <><FileText size={28} aria-hidden="true"/>{isPdf && <span>Buka PDF</span>}</>}
            </button>
            {selection && <div className="absolute top-2 left-2 z-10 rounded bg-white p-1 shadow-sm">{selection}</div>}
        </div>}
        <p className="break-words">{name}</p>
        <div className="flex items-center gap-2">
            <button type="button" className="secondary" style={{minHeight: 30, padding: '5px 9px', fontSize: 12, gap: 5, whiteSpace: 'nowrap'}} aria-label={`Preview ${name}`} onClick={() => setOpen(true)}><Eye size={14} aria-hidden="true"/>Preview</button>
            <a href={url} className="secondary" style={{minHeight: 30, padding: '5px 9px', fontSize: 12, gap: 5, whiteSpace: 'nowrap'}} aria-label={`Download ${name}`}><Download size={14} aria-hidden="true"/>Download</a>
        </div>
        {open && <AttachmentPreview url={url} name={name} onClose={() => setOpen(false)}/>}
    </div>;
}
