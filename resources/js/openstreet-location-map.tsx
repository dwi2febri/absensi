import { useLayoutEffect, useRef } from 'react';
import L from 'leaflet';
import markerIcon from 'leaflet/dist/images/marker-icon.png';
import markerIconRetina from 'leaflet/dist/images/marker-icon-2x.png';
import markerShadow from 'leaflet/dist/images/marker-shadow.png';
import 'leaflet/dist/leaflet.css';
import { mapPoint, type MapPoint } from './google-maps-loader';

type Props = {
    initialView: MapPoint;
    selected: MapPoint | null;
    radius: number;
    onMove?: (latitude: number, longitude: number) => void;
};

const icon = L.icon({
    iconUrl: markerIcon, iconRetinaUrl: markerIconRetina, shadowUrl: markerShadow,
    iconSize: [25, 41], iconAnchor: [12, 41], shadowSize: [41, 41],
});

export default function OpenStreetLocationMap({ initialView, selected, radius, onMove }: Props) {
    const canvas = useRef<HTMLDivElement>(null);
    const instance = useRef<{ map: L.Map; marker: L.Marker; circle: L.Circle } | null>(null);
    const move = useRef(onMove);
    move.current = onMove;
    const editable = !!onMove;
    const latitude = selected?.lat;
    const longitude = selected?.lng;

    useLayoutEffect(() => {
        if (!canvas.current) return;
        const center = L.latLng(initialView.lat, initialView.lng);
        const map = L.map(canvas.current, {
            scrollWheelZoom: false, maxZoom: 19,
            zoomAnimation: false, fadeAnimation: false, markerZoomAnimation: false,
        }).setView(center, 11);
        map.attributionControl.setPrefix(false);
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
        }).addTo(map);
        const marker = L.marker(center, { icon, draggable: editable, title: 'Titik absensi' });
        const circle = L.circle(center, { color: '#087d81', weight: 2, fillOpacity: .15, interactive: false });
        instance.current = { map, marker, circle };

        if (editable) {
            const selectPoint = (location: L.LatLng) => {
                const point = mapPoint(location.wrap());
                if (point) move.current?.(point.lat, point.lng);
            };
            map.on('click', (event: L.LeafletMouseEvent) => selectPoint(event.latlng));
            marker.on('dragend', () => selectPoint(marker.getLatLng()));
        }

        return () => {
            instance.current = null;
            map.stop();
            marker.off();
            map.off('click');
            map.remove();
        };
    }, [editable, initialView]);

    useLayoutEffect(() => {
        const layers = instance.current;
        if (!layers) return;
        const { map, circle, marker } = layers;
        if (latitude === undefined || longitude === undefined) {
            circle.remove();
            marker.remove();
            return;
        }

        const point = L.latLng(latitude, longitude);
        marker.setLatLng(point).addTo(map);
        if (radius > 0) {
            circle.setLatLng(point).setRadius(radius).addTo(map);
            map.fitBounds(circle.getBounds(), { padding: [35, 35], maxZoom: 18, animate: false });
        } else {
            circle.remove();
            map.setView(point, 17, { animate: false });
        }
    }, [latitude, longitude, radius, editable, initialView]);

    return <div ref={canvas} className="google-map-canvas" role="region" aria-label="Peta OpenStreetMap dengan titik absensi"/>;
}
