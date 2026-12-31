import React from 'react';
import {PushStatusPanel, type PushStatus} from './apns-status-panel';

export type FcmStatus = PushStatus & {project_id: string};

export default function FcmStatusPanel({status}: {status: FcmStatus}) {
    const checks = [
        ['FCM dari konfigurasi server', status.enabled ? 'Aktif' : 'Nonaktif'],
        ['Tabel database', status.tables_ready ? 'Tersedia' : 'Migration push belum lengkap'],
        ['File service account', status.key_readable ? 'Dapat dibaca' : 'Belum dapat dibaca'],
        ['Struktur service account & Project ID', status.credentials_set ? 'Sesuai' : 'Belum lengkap atau tidak sesuai'],
        ['Firebase Project ID', status.project_id || 'Belum diatur'],
        ['Koneksi antrean', `${status.queue_connection} (${status.queue_async ? 'asinkron' : 'perlu diperiksa'})`],
    ];
    return <PushStatusPanel status={status} checks={checks} title="Notifikasi Android / FCM" description="Pemantauan konfigurasi dan pengiriman notifikasi APK Android." provider="FCM" deliveryNote="Diterima FCM berarti Google menerima pengiriman, belum membuktikan notifikasi tampil di perangkat Android. Pemeriksaan struktur service account tidak menguji validitas key atau izin akses Google. Konfigurasi memakai FCM_ENABLED, FCM_PROJECT_ID dan FCM_CREDENTIALS_PATH."/>;
}
