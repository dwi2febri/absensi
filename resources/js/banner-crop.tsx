import {useEffect, useRef, useState} from 'react';
import {Crop, RotateCcw, X} from 'lucide-react';
import '../css/banner-crop.css';

const bannerWidth = 349;
const bannerHeight = 63;

export default function BannerCrop({file, onApply, onSkip}: {file: File; onApply: (file: File) => void; onSkip: () => void}) {
    const dialog = useRef<HTMLDialogElement>(null);
    const stage = useRef<HTMLDivElement>(null);
    const image = useRef<HTMLImageElement>(null);
    const pointer = useRef<{id: number; x: number; y: number} | null>(null);
    const [source, setSource] = useState('');
    const [size, setSize] = useState({width: 0, height: 0});
    const [stageWidth, setStageWidth] = useState(bannerWidth);
    const [center, setCenter] = useState({x: 0, y: 0});
    const [zoom, setZoom] = useState(1);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    useEffect(() => {
        const url = URL.createObjectURL(file);
        setSource(url);
        dialog.current?.showModal();
        const target = stage.current;
        const observer = new ResizeObserver(entries => setStageWidth(entries[0].contentRect.width || bannerWidth));
        if (target) observer.observe(target);
        return () => {observer.disconnect(); URL.revokeObjectURL(url);};
    }, [file]);
    const height = stageWidth * bannerHeight / bannerWidth;
    const scale = size.width ? Math.max(stageWidth / size.width, height / size.height) * zoom : 1;
    const cropWidth = stageWidth / scale;
    const cropHeight = height / scale;
    const x = size.width ? Math.max(cropWidth / 2, Math.min(size.width - cropWidth / 2, center.x)) : 0;
    const y = size.height ? Math.max(cropHeight / 2, Math.min(size.height - cropHeight / 2, center.y)) : 0;
    async function apply() {
        if (!image.current || !size.width || busy) return;
        setBusy(true); setError('');
        try {
            const multiplier = Math.max(1, Math.min(3, Math.floor(Math.min(cropWidth / bannerWidth, cropHeight / bannerHeight))));
            const canvas = document.createElement('canvas');
            canvas.width = bannerWidth * multiplier; canvas.height = bannerHeight * multiplier;
            const context = canvas.getContext('2d');
            if (!context) throw new Error();
            context.fillStyle = '#ffffff'; context.fillRect(0, 0, canvas.width, canvas.height);
            context.drawImage(image.current, x - cropWidth / 2, y - cropHeight / 2, cropWidth, cropHeight, 0, 0, canvas.width, canvas.height);
            const blob = await new Promise<Blob>((resolve, reject) => canvas.toBlob(value => value ? resolve(value) : reject(new Error()), 'image/webp', 0.9));
            if (blob.size > 2 * 1024 * 1024) throw new Error();
            const extension = blob.type === 'image/webp' ? 'webp' : 'png';
            onApply(new File([blob], `${file.name.replace(/\.[^.]+$/, '')}.${extension}`, {type: blob.type, lastModified: Date.now()}));
        } catch {setError('Crop belum berhasil. Coba lagi atau pilih gambar lain.'); setBusy(false);}
    }
    return <dialog ref={dialog} className="banner-crop-dialog" aria-labelledby="banner-crop-title" onCancel={event => {event.preventDefault(); if (!busy) onSkip();}}>
        <header className="banner-crop-heading"><div><h2 id="banner-crop-title">Crop banner</h2><p className="muted">Area tampil 349 x 63 piksel (rasio 349:63).</p></div><button type="button" className="icon-button" aria-label="Tutup crop banner" disabled={busy} onClick={onSkip}><X size={20}/></button></header>
        <div className="banner-crop-content"><p>{file.name}</p><p className="muted">Geser gambar untuk memilih area yang ditampilkan, lalu sesuaikan zoom.</p>
            <div ref={stage} className="banner-crop-stage" role="group" tabIndex={0} aria-label="Area crop banner, geser dengan pointer atau tombol panah" onKeyDown={event => {
                if (!['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(event.key) || busy) return;
                event.preventDefault();
                setCenter({x: x + (event.key === 'ArrowLeft' ? -1 : event.key === 'ArrowRight' ? 1 : 0) * cropWidth * 0.03, y: y + (event.key === 'ArrowUp' ? -1 : event.key === 'ArrowDown' ? 1 : 0) * cropHeight * 0.1});
            }} onPointerDown={event => {
                if (busy || !size.width) return;
                if (event.pointerType === 'mouse' && event.button !== 0) return;
                event.currentTarget.setPointerCapture(event.pointerId);
                pointer.current = {id: event.pointerId, x: event.clientX, y: event.clientY};
            }} onPointerMove={event => {
                const drag = pointer.current;
                if (!drag || drag.id !== event.pointerId || busy) return;
                const coordinateScale = event.currentTarget.clientWidth / event.currentTarget.getBoundingClientRect().width;
                setCenter({x: x - (event.clientX - drag.x) * coordinateScale / scale, y: y - (event.clientY - drag.y) * coordinateScale / scale});
                pointer.current = {...drag, x: event.clientX, y: event.clientY};
            }} onPointerUp={() => {pointer.current = null;}} onPointerCancel={() => {pointer.current = null;}} onLostPointerCapture={() => {pointer.current = null;}}>
                {source && <img ref={image} src={source} alt="Gambar yang sedang di-crop" draggable={false} style={{width: size.width * scale || '100%', height: size.height * scale || 'auto', left: stageWidth / 2 - x * scale, top: height / 2 - y * scale, opacity: size.width ? 1 : 0}} onLoad={event => {
                    const picture = event.currentTarget;
                    if (picture.naturalWidth < bannerWidth || picture.naturalHeight < bannerHeight || picture.naturalWidth > 4096 || picture.naturalHeight > 4096) {setError('Ukuran sumber minimal 349 x 63 dan maksimal 4096 x 4096 piksel.'); return;}
                    setSize({width: picture.naturalWidth, height: picture.naturalHeight}); setCenter({x: picture.naturalWidth / 2, y: picture.naturalHeight / 2});
                }} onError={() => setError('Gambar tidak dapat dibaca. Pilih JPG, PNG, atau WebP lain.')}/>}
            </div>
            <label>Zoom gambar: {Math.round(zoom * 100)}%<input aria-label="Zoom crop banner" type="range" min={1} max={4} step={0.01} value={zoom} disabled={busy || !size.width} onChange={event => {setCenter({x, y}); setZoom(Number(event.target.value));}}/></label>
            <button type="button" className="secondary justify-self-start" disabled={busy || !size.width} onClick={() => {setZoom(1); setCenter({x: size.width / 2, y: size.height / 2});}}><RotateCcw size={16}/>Reset posisi</button>
            <small className="muted">Hasil mengikuti rasio 349:63. Resolusi hingga 1047 x 189 piksel (3x) digunakan jika sumber mencukupi agar gambar tetap tajam.</small>
            {error && <p role="alert" className="error">{error}</p>}
        </div><footer className="banner-crop-footer"><button type="button" className="secondary" disabled={busy} onClick={onSkip}>Lewati gambar</button><button type="button" className="primary" disabled={busy || !size.width} onClick={() => void apply()}><Crop size={17}/>{busy ? 'Memproses...' : 'Gunakan hasil crop'}</button></footer>
    </dialog>;
}
