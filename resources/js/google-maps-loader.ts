export type MapPoint = { lat: number; lng: number };
type LatLng = { lat: () => number; lng: () => number };
type Listener = { remove: () => void };
export type MapMouseEvent = { latLng?: LatLng | null };
type Bounds = object;

export interface GoogleMap {
    addListener(name: string, callback: (event: MapMouseEvent) => void): Listener;
    fitBounds(bounds: Bounds, padding?: number): void;
    getCenter(): LatLng | undefined;
    setCenter(point: MapPoint): void;
    setZoom(zoom: number): void;
}
export interface GoogleCircle {
    setCenter(point: MapPoint): void;
    setRadius(radius: number): void;
    setMap(map: GoogleMap | null): void;
    getBounds(): Bounds | null;
}
export interface GoogleMarker {
    map: GoogleMap | null;
    position: MapPoint | LatLng | null;
    gmpDraggable: boolean;
    addEventListener(name: string, callback: () => void): void;
    removeEventListener(name: string, callback: () => void): void;
}
export type MapsLibrary = {
    Map: new (element: HTMLElement, options: Record<string, unknown>) => GoogleMap;
    Circle: new (options: Record<string, unknown>) => GoogleCircle;
};
export type MarkerLibrary = {
    AdvancedMarkerElement: new (options: Record<string, unknown>) => GoogleMarker;
};
export type PlaceSelection = Event & {
    placePrediction: {
        toPlace(): {
            location?: LatLng | null;
            fetchFields(options: {fields: string[]}): Promise<unknown>;
        };
    };
};
type PlaceAutocomplete = HTMLElement & {
    placeholder: string;
    description: string;
    locationBias: {center: MapPoint; radius: number};
};
type PlacesLibrary = {
    PlaceAutocompleteElement: new (options: {
        includedRegionCodes: string[];
        requestedLanguage: string;
        requestedRegion: string;
    }) => PlaceAutocomplete;
};
type MapsSDK = { importLibrary: (library: string) => Promise<unknown> };
declare global {
    interface Window {
        google?: { maps: MapsSDK };
        __hadirGoogleMapsReady?: () => void;
        gm_authFailure?: () => void;
    }
}

let pending: Promise<{ maps: MapsLibrary; marker: MarkerLibrary }> | null = null;
const authFailureListeners = new Set<() => void>();
let authHookInstalled = false;
let authenticationFailed = false;

export function onGoogleMapsAuthFailure(listener: () => void): () => void {
    authFailureListeners.add(listener);
    if (!authHookInstalled) {
        const previous = window.gm_authFailure;
        window.gm_authFailure = () => {
            authenticationFailed = true;
            previous?.();
            authFailureListeners.forEach(callback => callback());
        };
        authHookInstalled = true;
    }
    if (authenticationFailed) listener();
    return () => { authFailureListeners.delete(listener); };
}

export function loadGoogleMaps(apiKey: string): Promise<{ maps: MapsLibrary; marker: MarkerLibrary }> {
    if (pending) return pending;
    pending = new Promise<MapsSDK>((resolve, reject) => {
        if (window.google?.maps.importLibrary) { resolve(window.google.maps); return; }
        const script = document.createElement('script');
        const timer = window.setTimeout(() => {
            script.remove();
            delete window.__hadirGoogleMapsReady;
            reject(new Error('Google Maps tidak merespons. Periksa koneksi internet.'));
        }, 20000);
        window.__hadirGoogleMapsReady = () => {
            window.clearTimeout(timer);
            delete window.__hadirGoogleMapsReady;
            if (window.google?.maps.importLibrary) resolve(window.google.maps);
            else reject(new Error('Google Maps tidak dapat dimuat.'));
        };
        const parameters = new URLSearchParams({ key: apiKey, loading: 'async', callback: '__hadirGoogleMapsReady', v: 'weekly', language: 'id', region: 'ID' });
        script.src = `https://maps.googleapis.com/maps/api/js?${parameters}`;
        script.async = true;
        script.referrerPolicy = 'strict-origin-when-cross-origin';
        script.onerror = () => {
            window.clearTimeout(timer);
            script.remove();
            delete window.__hadirGoogleMapsReady;
            reject(new Error('Google Maps gagal dimuat. Periksa internet atau pemblokir skrip.'));
        };
        document.head.appendChild(script);
    }).then(async sdk => {
        const [maps, marker] = await Promise.all([sdk.importLibrary('maps'), sdk.importLibrary('marker')]);
        return { maps: maps as MapsLibrary, marker: marker as MarkerLibrary };
    }).catch(error => { pending = null; throw error; });
    return pending;
}

export async function loadGooglePlaces(apiKey: string): Promise<PlacesLibrary> {
    await loadGoogleMaps(apiKey);
    const sdk = window.google?.maps;
    if (!sdk) throw new Error('Google Maps tidak tersedia.');
    return sdk.importLibrary('places') as Promise<PlacesLibrary>;
}

export function mapPoint(value: MapPoint | LatLng | null | undefined): MapPoint | null {
    if (!value) return null;
    const lat = typeof value.lat === 'function' ? value.lat() : value.lat;
    const lng = typeof value.lng === 'function' ? value.lng() : value.lng;
    return Number.isFinite(lat) && Number.isFinite(lng) && Math.abs(lat) <= 90 && Math.abs(lng) <= 180
        ? { lat: Number(lat.toFixed(7)), lng: Number(lng.toFixed(7)) } : null;
}
