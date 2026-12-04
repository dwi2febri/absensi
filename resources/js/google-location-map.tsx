import React, { lazy, Suspense, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { Crosshair, LoaderCircle, MapPin } from 'lucide-react';
import { GoogleCircle, GoogleMap, GoogleMarker, MarkerLibrary, PlaceSelection, loadGoogleMaps, loadGooglePlaces, mapPoint, onGoogleMapsAuthFailure } from './google-maps-loader';
const OpenStreetLocationMap = lazy(() => import('./openstreet-location-map'));

type Props = {
    apiKey: string; mapId?: string; latitude: number | null; longitude: number | null;
    radius: number; onMove?: (latitude: number, longitude: number) => void;
};

const initialView = { lat: -6.99, lng: 110.42 };

export default function GoogleLocationMap({ apiKey, mapId = 'DEMO_MAP_ID', latitude, longitude, radius, onMove }: Props) {
    const canvas = useRef<HTMLDivElement>(null);
    const searchHost = useRef<HTMLDivElement>(null);
    const instance = useRef<{ map: GoogleMap; circle: GoogleCircle; marker: GoogleMarker | null; library: MarkerLibrary } | null>(null);
    const listeners = useRef<{remove: () => void}[]>([]);
    const move = useRef(onMove); move.current = onMove;
    const selected = latitude === null || longitude === null ? null : mapPoint({lat: latitude, lng: longitude});
    const current = useRef({selected, radius}); current.current = {selected, radius};
    const [ready, setReady] = useState(false);
    const [error, setError] = useState('');
    const [locating, setLocating] = useState(false);
    const [gpsMessage, setGpsMessage] = useState('');
    const [searchReady, setSearchReady] = useState(false);
    const [searchMessage, setSearchMessage] = useState('');
    const pointRevision = useRef(0);
    const active = useRef(true);
    const useFallback = !apiKey || !!error;
    const canSearch = !!onMove && ready && !error;
    const openInGoogle = selected
        ? `https://www.google.com/maps/search/?api=1&query=${selected.lat},${selected.lng}`
        : 'https://www.google.com/maps/';

    useLayoutEffect(() => {
        active.current = true;
        setGpsMessage('');
        setError('');
        setReady(false);
        if (!apiKey) return () => { active.current = false; };
        let cancelled = false;
        const removeAuthListener = onGoogleMapsAuthFailure(() => {
            if (!cancelled) setError('Google Maps menolak akses. Periksa kuota, billing, dan pembatasan domain API key.');
        });
        loadGoogleMaps(apiKey).then(({maps, marker}) => {
            if (cancelled || !canvas.current) return;
            const map = new maps.Map(canvas.current, {
                center: current.current.selected || initialView,
                zoom: current.current.selected ? 17 : 11,
                mapId, streetViewControl: false, mapTypeControl: false,
                fullscreenControl: true, clickableIcons: false, gestureHandling: 'cooperative',
            });
            const circle = new maps.Circle({ map: null, radius: 100, strokeColor: '#087d81', strokeOpacity: .8, strokeWeight: 2, fillColor: '#087d81', fillOpacity: .15, clickable: false });
            instance.current = {map, circle, marker: null, library: marker};
            listeners.current.push(map.addListener('click', event => {
                const point = mapPoint(event.latLng);
                if (point && move.current) { setGpsMessage(''); move.current(point.lat, point.lng); }
            }));
            setReady(true);
        }).catch(reason => { if (!cancelled) setError(reason instanceof Error ? reason.message : 'Google Maps tidak dapat dimuat.'); });
        return () => {
            cancelled = true;
            active.current = false;
            removeAuthListener();
            listeners.current.forEach(listener => listener.remove());
            listeners.current = [];
            if (instance.current) {
                instance.current.circle.setMap(null);
                if (instance.current.marker) instance.current.marker.map = null;
            }
            instance.current = null;
        };
    }, [apiKey, mapId]);

    useLayoutEffect(() => {
        const host = searchHost.current;
        const map = instance.current?.map;
        if (!canSearch || !host || !map) return;

        const events = new AbortController();
        let idleListener: {remove: () => void} | undefined;
        setSearchReady(false);
        setSearchMessage('');
        const unavailable = () => setSearchMessage('Pencarian belum tersedia. Periksa akses Places API (New) pada Google Maps, atau pilih titik langsung di peta.');

        loadGooglePlaces(apiKey).then(({PlaceAutocompleteElement}) => {
            if (events.signal.aborted) return;
            const search = new PlaceAutocompleteElement({includedRegionCodes: ['id'], requestedLanguage: 'id', requestedRegion: 'id'});
            search.placeholder = 'Cari nama tempat atau alamat';
            search.description = 'Pilih hasil pencarian untuk menempatkan pin absensi di peta.';
            const updateBias = () => {
                const center = mapPoint(map.getCenter()) ?? initialView;
                search.locationBias = {center, radius: 25000};
            };
            updateBias();
            idleListener = map.addListener('idle', updateBias);
            search.addEventListener('gmp-error', unavailable, {signal: events.signal});
            search.addEventListener('gmp-select', async event => {
                const revision = ++pointRevision.current;
                setSearchMessage('');
                try {
                    const place = (event as PlaceSelection).placePrediction.toPlace();
                    await place.fetchFields({fields: ['location']});
                    if (events.signal.aborted || revision !== pointRevision.current) return;
                    const point = mapPoint(place.location);
                    if (!point) throw new Error('Lokasi tidak memiliki koordinat.');
                    setGpsMessage('');
                    setSearchMessage('Pin dipindahkan. Periksa titik sebelum menyimpan.');
                    move.current?.(point.lat, point.lng);
                    map.setCenter(point);
                } catch {
                    if (!events.signal.aborted && revision === pointRevision.current) {
                        setSearchMessage('Lokasi belum dapat dimuat. Coba hasil lain atau pilih titik langsung di peta.');
                    }
                }
            }, {signal: events.signal});
            host.appendChild(search);
            setSearchReady(true);
        }).catch(() => { if (!events.signal.aborted) unavailable(); });

        return () => {
            events.abort();
            idleListener?.remove();
            host.replaceChildren();
        };
    }, [apiKey, canSearch]);

    useEffect(() => {
        pointRevision.current++;
        const map = instance.current;
        if (!map || !ready || useFallback) return;
        if (!selected) {
            map.circle.setMap(null);
            if (map.marker) map.marker.map = null;
            map.map.setCenter(initialView);
            map.map.setZoom(11);
            return;
        }
        if (!map.marker) {
            map.marker = new map.library.AdvancedMarkerElement({map: map.map, position: selected, title: 'Titik absensi', gmpDraggable: !!move.current});
            const marker = map.marker;
            const dragEnd = () => {
                const point = mapPoint(marker.position);
                if (point && move.current) { setGpsMessage(''); move.current(point.lat, point.lng); }
            };
            marker.addEventListener('gmp-dragend', dragEnd);
            listeners.current.push({remove: () => marker.removeEventListener('gmp-dragend', dragEnd)});
        }
        map.marker.position = selected;
        map.marker.map = map.map;
        map.marker.gmpDraggable = !!move.current;
        map.circle.setCenter(selected);
        map.circle.setRadius(Math.max(10, Math.min(2000, radius || 10)));
        map.circle.setMap(map.map);
        const bounds = map.circle.getBounds();
        if (bounds) map.map.fitBounds(bounds, 35);
    }, [ready, latitude, longitude, radius, useFallback]);

    const locate = () => {
        if (!navigator.geolocation) { setGpsMessage('Browser ini tidak mendukung lokasi perangkat. Pilih titik di peta.'); return; }
        setLocating(true); setGpsMessage('');
        navigator.geolocation.getCurrentPosition(position => {
            if (!active.current) return;
            setLocating(false);
            move.current?.(Number(position.coords.latitude.toFixed(7)), Number(position.coords.longitude.toFixed(7)));
            setGpsMessage(`Akurasi perangkat ±${Math.round(position.coords.accuracy)} m. Pastikan pin berada di kantor yang benar.`);
        }, failure => {
            if (!active.current) return;
            setLocating(false);
            setGpsMessage(failure.code === 1 ? 'Izin lokasi ditolak. Pilih titik di peta atau aktifkan izin lokasi browser.' : 'Posisi perangkat belum tersedia. Coba lagi atau pilih titik langsung di peta.');
        }, {enableHighAccuracy: true, timeout: 10000, maximumAge: 0});
    };

    return <div className="google-location-picker">
        <div className="map-picker-toolbar"><span><MapPin size={16}/>{selected ? `Radius ${radius || 0} meter` : 'Pilih titik absensi di peta'}</span>
            {onMove && <button type="button" className="text-button" disabled={locating} onClick={locate}>{locating ? <LoaderCircle size={15}/> : <Crosshair size={15}/>} {locating ? 'Mencari posisi…' : 'Gunakan lokasi saya'}</button>}
        </div>
        {canSearch && <div className="map-place-search">
            <div ref={searchHost} className="map-place-search-input"/>
            {!searchReady && !searchMessage && <p role="status">Memuat pencarian tempat…</p>}
            {searchMessage && <p role="status">{searchMessage}</p>}
        </div>}
        {useFallback && <div className="map-place-search">
            <p role="status">{error || 'Google Maps belum dikonfigurasi.'} Peta cadangan OpenStreetMap aktif. <a href={openInGoogle} target="_blank" rel="noopener noreferrer">Buka Google Maps di tab baru</a></p>
        </div>}
        <div className="google-map-frame">
            {useFallback
                ? <Suspense fallback={<div className="map-load-state" role="status"><MapPin size={26}/><strong>Memuat peta cadangan…</strong></div>}>
                    <OpenStreetLocationMap initialView={initialView} selected={selected} radius={radius} onMove={onMove}/>
                </Suspense>
                : <>
                    <div ref={canvas} className="google-map-canvas" role="region" aria-label="Google Maps untuk memilih titik dan radius absensi"/>
                    {!ready && <div className="map-load-state" role="status"><MapPin size={26}/><strong>Memuat Google Maps…</strong></div>}
                </>}
        </div>
        {gpsMessage && <p className="map-gps-message" role="status">{gpsMessage}</p>}
        {!selected && ready && !error && <p className="map-gps-message">Peta awal berpusat di Semarang sebagai area pencarian. Koordinat baru terisi setelah Anda memilih titik.</p>}
    </div>;
}
