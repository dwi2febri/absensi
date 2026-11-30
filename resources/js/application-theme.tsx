import React, { useEffect } from 'react';
import { usePage } from '@inertiajs/react';

export type Appearance = {theme_colors: string[]; login_colors: string[]};
export const defaultAppearance: Appearance = {theme_colors: ['#087D81'], login_colors: ['#DFEDF7', '#E4F2ED', '#F3F3DF']};
export function colorFill(colors: string[]) {
    const safe = colors.filter(color => /^#[0-9a-f]{6}$/i.test(color)).slice(0, 3);
    return safe.length > 1 ? `linear-gradient(135deg, ${safe.join(', ')})` : safe[0] || '#087D81';
}
function luminance(hex: string) {
    const channels = hex.slice(1).match(/../g)!.map(value => parseInt(value, 16) / 255).map(value => value <= .04045 ? value / 12.92 : ((value + .055) / 1.055) ** 2.4);
    return channels[0] * .2126 + channels[1] * .7152 + channels[2] * .0722;
}
export function foreground(colors: string[]) {
    const values = colors.filter(color => /^#[0-9a-f]{6}$/i.test(color)).map(luminance);
    return values.length && (Math.min(...values) + .05) / .05 > 1.05 / (Math.max(...values) + .05) ? '#10213B' : '#FFFFFF';
}
export default function ApplicationTheme() {
    const appearance = (usePage().props.applicationAppearance || defaultAppearance) as Appearance;
    useEffect(() => {
        const style = document.documentElement.style;
        const accent = appearance.theme_colors[0] || '#087D81';
        style.setProperty('--teal', accent);
        style.setProperty('--color-brand', accent);
        style.setProperty('--app-fill', colorFill(appearance.theme_colors));
        style.setProperty('--app-on-fill', foreground(appearance.theme_colors));
        style.setProperty('--soft', `color-mix(in srgb, ${accent} 9%, white)`);
        style.setProperty('--login-fill', colorFill(appearance.login_colors));
        style.setProperty('--login-ink', foreground(appearance.login_colors));
    }, [JSON.stringify(appearance)]);
    return null;
}
