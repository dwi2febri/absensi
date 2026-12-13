import React, {useEffect, useId, useRef, useState} from 'react';
import {Download, Eye, FileText, X} from 'lucide-react';

type Attachment = {url: string; name: string};
const attachmentUrl = (url: string, mode: 'preview' | 'thumbnail') => `${url}${url.includes('?') ? '&' : '?'}${mode}=1`;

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
                : <img src={preview.url} alt={`Lampiran ${name}`} className="mx-auto block w-full rounded-lg object-contain" style={{height: '60vh'}} onError={() => setError('Gambar belum dapat ditampilkan. Silakan unduh file.')}/>)}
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
