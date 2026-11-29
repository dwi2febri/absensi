import React from 'react';
import { createRoot } from 'react-dom/client';
import { createInertiaApp } from '@inertiajs/react';
import '../css/app.css';
import '../css/controls.css';

createInertiaApp({
    title: title => `${title} · Ruang Hadir BKK Jateng`,
    resolve: async name => name === 'Login' ? (await import('./pages/Login')).default : (await import('./pages/Admin')).default,
    setup({ el, App, props }) { createRoot(el).render(<App {...props} />); },
    progress: { color: '#087d81' },
});
