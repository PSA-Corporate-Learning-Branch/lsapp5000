/* Keep idle forms recoverable without discarding or automatically posting drafts. */
(function () {
    'use strict';

    const renewedMessage = 'Your session was renewed. Your changes have not been saved. Submit again to save them.';
    const failedMessage = 'Your session could not be renewed. Your changes have not been saved. Copy your draft before reloading this page.';
    let renewal = null;

    function refreshSession() {
        // Several stale forms can fail together; they should share one renewal.
        if (!renewal) {
            renewal = (async function () {
                const config = window.lsappSession;
                if (!config || !config.user) throw new Error(failedMessage);
                const response = await fetch(config.refreshUrl, {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'X-LSApp-User': config.user }
                });
                const data = await response.json();
                if (!response.ok) throw new Error(data.error || failedMessage);
                if (typeof data.csrf_token !== 'string' || !/^[a-f0-9]{64}$/.test(data.csrf_token)) {
                    throw new Error(failedMessage);
                }
                window.csrfToken = data.csrf_token;
                document.querySelectorAll('input[name="csrf_token"]').forEach(input => {
                    input.value = data.csrf_token;
                });
                document.querySelectorAll('[data-easymde-csrf]').forEach(element => {
                    element.setAttribute('data-easymde-csrf', data.csrf_token);
                });
            })().finally(() => { renewal = null; });
        }
        return renewal;
    }

    async function recoveryMessage() {
        try {
            await refreshSession();
            return renewedMessage;
        } catch (error) {
            // Network failures must explain that the draft is still unsaved.
            return error.message && error.message.includes('draft') ? error.message : failedMessage;
        }
    }

    function showMessage(message, form) {
        let alert = document.getElementById('session-recovery-message');
        if (!alert) {
            alert = document.createElement('div');
            alert.id = 'session-recovery-message';
            alert.className = 'alert alert-warning';
            alert.setAttribute('role', 'alert');
            alert.tabIndex = -1;
        }
        alert.textContent = message;
        const container = form || document.querySelector('main') || document.body;
        container.prepend(alert);
        alert.focus();
    }

    window.fetchWithCSRF = async function (url, options = {}) {
        const target = new URL(url, location.href);
        if (target.origin !== location.origin) throw new Error('CSRF requests must use the same origin.');
        const request = { ...options, method: (options.method || 'POST').toUpperCase() };
        if (!['GET', 'HEAD'].includes(request.method)) {
            request.headers = new Headers(options.headers || {});
            request.headers.set('X-CSRF-Token', window.csrfToken);
            if (options.body instanceof FormData) {
                options.body.set('csrf_token', window.csrfToken);
            } else if (typeof options.body === 'string' || options.body instanceof URLSearchParams) {
                const body = new URLSearchParams(options.body);
                body.set('csrf_token', window.csrfToken);
                request.body = body.toString();
            } else if (options.body && typeof options.body === 'object') {
                request.body = JSON.stringify({ ...options.body, csrf_token: window.csrfToken });
                request.headers.set('Content-Type', 'application/json');
            }
        }
        const response = await fetch(url, request);
        if (response.status === 403 && response.headers.get('X-LSApp-CSRF-Error') === '1') {
            // The server rejected this operation before writing. Refresh only
            // the token, then let the user explicitly submit their draft again.
            throw new Error(await recoveryMessage());
        }
        return response;
    };

    document.addEventListener('htmx:responseError', async function (event) {
        const xhr = event.detail.xhr;
        if (![401, 403].includes(xhr.status)) return;
        const element = event.detail.elt;
        const form = element instanceof Element ? element.closest('form') : null;
        const message = xhr.getResponseHeader('X-LSApp-CSRF-Error') === '1'
            ? await recoveryMessage()
            : 'Your changes have not been saved because your access could not be verified. Copy your draft before reloading this page.';
        showMessage(message, form);
    });
})();
