type Option = {value: string | number; label: string};
type Office = {id: number; code: string; name: string; type: string; branch_id: number | null; active: boolean};

export function branchFilterOptions(branches: {id: number; code: string; name: string}[]): Option[] {
    return branches.filter(branch => branch.code !== '000005').map(branch => ({value: branch.id,
        label: /^00000[0-4]$/.test(branch.code) ? branch.name : `${branch.code} · ${branch.name}`}));
}

export function workplaceFilterOptions(branchId: string, offices: Office[], units: Option[]): Option[] {
    const officeType = offices.find(office => String(-office.id) === branchId)?.type;
    const workUnits = units.map(unit => ({value: `unit:${unit.value}`, label: unit.label}));
    if (officeType === 'KP') {
        return workUnits.filter(unit => !/\b(?:kantor\s+(wilayah|cabang|kas)|kankas)\b/i.test(unit.label));
    }
    if (officeType === 'KW') return [];
    const cashOffices = offices.filter(office => office.type === 'KK' && office.active
        && !/\(\s*(off|nonaktif)\s*\)/i.test(office.name) && (!branchId || String(office.branch_id) === branchId))
        .map(office => ({value: `office:${office.id}`, label: `${office.code} · ${office.name}`}));
    return branchId ? cashOffices : [...workUnits, ...cashOffices];
}
