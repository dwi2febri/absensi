import React from 'react';
import { createRoot } from 'react-dom/client';
import { createInertiaApp } from '@inertiajs/react';
import {ErrorResponseHandler} from './error-screen';
import AdminErrorBoundary from './admin-error-boundary';
import '../css/app.css';
import '../css/controls.css';

createInertiaApp({
    title: title => `${title} · SEMAR BKK Jateng`,
    resolve: async name => name === 'Login' ? (await import('./pages/Login')).default : (await import('./pages/Admin')).default,
    setup({ el, App, props }) { createRoot(el).render(<AdminErrorBoundary><ErrorResponseHandler><App {...props} /></ErrorResponseHandler></AdminErrorBoundary>); },
    progress: { color: '#087d81' },
});
