import React, { useEffect } from 'react';
import { usePage } from '@inertiajs/react';

export type Appearance = {theme_colors: string[]; login_colors: string[]; sidebar_colors: string[]; sidebar_icon_color?: string | null};
export const defaultAppearance: Appearance = {theme_colors: ['#087D81'], login_colors: ['#DFEDF7', '#E4F2ED', '#F3F3DF'], sidebar_colors: ['#FFFFFF']};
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
        const sidebar = appearance.sidebar_colors || defaultAppearance.sidebar_colors;
        const ink = foreground(sidebar);
        const accentLuminance = luminance(accent);
        const accentReadable = sidebar.every(color => {
            const background = luminance(color);
            return (Math.max(background, accentLuminance) + .05) / (Math.min(background, accentLuminance) + .05) >= 4.5;
        });
        style.setProperty('--sidebar-fill', colorFill(sidebar));
        style.setProperty('--sidebar-ink', ink);
        style.setProperty('--sidebar-active-ink', accentReadable ? accent : ink);
        style.setProperty('--sidebar-active-fill', accentReadable ? 'var(--soft)' : `color-mix(in srgb, ${ink} 16%, transparent)`);
        style.setProperty('--sidebar-logo-surface', sidebar.some(color => luminance(color) < .5) ? '#FFFFFF' : 'transparent');
        const iconColor = appearance.sidebar_icon_color;
        if (iconColor && /^#[0-9a-f]{6}$/i.test(iconColor)) {
            style.setProperty('--sidebar-icon-color', iconColor);
        } else {
            style.removeProperty('--sidebar-icon-color');
        }
    }, [JSON.stringify(appearance)]);
    return null;
}
