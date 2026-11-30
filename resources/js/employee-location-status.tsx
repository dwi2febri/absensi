import React from 'react';
import { MapPin, CircleAlert } from 'lucide-react';

export type LocationAccess = {status:string; office_code:string|null; office_name:string|null; allowed_count:number; default_count:number; additional_count:number; review_count:number};
export const locationMessages:Record<string,string> = {missing:'Titik kantor belum ditentukan',review:'Titik kantor perlu ditinjau',inactive:'Lokasi kantor nonaktif',unassigned:'Kantor belum ditentukan',restricted:'Akses lokasi kantor dibatasi'};

export default function EmployeeLocationStatus({access}:{access?:LocationAccess}) {
    if(!access)return <span className="muted">Memuat lokasi...</span>;
    const warning=locationMessages[access.status];
    return <div className={`employee-location-access location-access-${access.status}`}>
        <span className="employee-location-count"><MapPin size={14}/>{access.allowed_count} lokasi diizinkan</span>
        {access.default_count>0&&<small>Default kantor {access.office_code}</small>}
        {access.additional_count>0&&<small>Termasuk {access.additional_count} lokasi tambahan</small>}
        {warning&&<span className="employee-location-tag"><CircleAlert size={12}/>{access.status==='missing'?'Titik kantor belum ditentukan':access.status==='review'?'Titik kantor perlu ditinjau':access.status==='inactive'?'Lokasi nonaktif':access.status==='restricted'?'Akses dibatasi':'Belum ada kantor'}</span>}
    </div>;
}
