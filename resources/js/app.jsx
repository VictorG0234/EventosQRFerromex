import '../css/app.css';
import './bootstrap';

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { useEffect } from 'react';
import axios from 'axios';

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

function SessionKeepAlive({ children }) {
    useEffect(() => {
        const keepAliveInterval = 60 * 1000;
        const minimumPingInterval = 2 * 60 * 1000;
        const recentActivityWindow = 10 * 60 * 1000;
        let lastActivityAt = Date.now();
        let lastKeepAliveAt = Date.now();
        let requestInFlight = false;
        let sessionExpired = false;

        const refreshSession = async () => {
            if (
                requestInFlight ||
                sessionExpired ||
                document.visibilityState !== 'visible' ||
                Date.now() - lastKeepAliveAt < minimumPingInterval
            ) {
                return;
            }

            requestInFlight = true;

            try {
                const response = await fetch(route('session.keepalive'), {
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                    cache: 'no-store',
                });

                if (response.status === 401 || response.redirected) {
                    sessionExpired = true;
                } else if (!response.ok) {
                    console.warn(`Session keep-alive failed with status ${response.status}`);
                } else {
                    lastKeepAliveAt = Date.now();
                }
            } catch (error) {
                console.warn('Session keep-alive request failed', error);
            } finally {
                requestInFlight = false;
            }
        };

        const recordActivity = () => {
            lastActivityAt = Date.now();
            void refreshSession();
        };

        const timer = window.setInterval(() => {
            if (Date.now() - lastActivityAt <= recentActivityWindow) {
                void refreshSession();
            }
        }, keepAliveInterval);

        const activityEvents = ['pointerdown', 'keydown', 'scroll', 'touchstart'];
        activityEvents.forEach((eventName) => {
            window.addEventListener(eventName, recordActivity, { passive: true });
        });

        return () => {
            window.clearInterval(timer);
            activityEvents.forEach((eventName) => {
                window.removeEventListener(eventName, recordActivity);
            });
        };
    }, []);

    return <>{children}</>;
}

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.jsx`,
            import.meta.glob('./Pages/**/*.jsx'),
        ),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(
            <SessionKeepAlive>
                <App {...props} />
            </SessionKeepAlive>,
        );
    },
    progress: {
        color: '#4B5563',
    },
});

// Interceptor global para manejar errores CSRF
axios.interceptors.response.use(
    response => response,
    error => {
        if (error.response?.status === 419) {
            if (error.config?.skipSessionExpiredReload) {
                return Promise.reject(error);
            }

            // CSRF token mismatch - recargar página para obtener nuevo token
            alert('Tu sesión ha expirado. La página se recargará.');
            window.location.reload();
        }
        return Promise.reject(error);
    }
);
