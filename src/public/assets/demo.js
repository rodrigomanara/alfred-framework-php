// Interactive demo for /demo (App/resources/views/demo/index.twig).
// Loaded as an external file because the CSP (script-src 'self') forbids inline scripts.
// Responses are written with textContent only, never innerHTML.
(() => {
    'use strict';

    let token = null;

    const out = (name) => document.querySelector(`[data-output="${name}"]`);

    const show = async (name, response) => {
        const text = await response.text();
        let body = text;
        try { body = JSON.stringify(JSON.parse(text), null, 2); } catch (_) { /* not JSON */ }
        const headers = ['Content-Type', 'Location', 'WWW-Authenticate', 'Retry-After', 'Set-Cookie']
            .filter((h) => response.headers.get(h))
            .map((h) => `${h}: ${response.headers.get(h)}`)
            .join('\n');
        out(name).textContent = `HTTP ${response.status} ${response.statusText}\n${headers}\n\n${body}`.trim();
    };

    const fail = (name, error) => { out(name).textContent = `Request failed: ${error}`; };

    const json = (method, url, data, headers = {}) => fetch(url, {
        method,
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json', ...(data ? { 'Content-Type': 'application/json' } : {}), ...headers },
        body: data ? JSON.stringify(data) : undefined,
    });

    const bearer = () => (token ? { Authorization: `Bearer ${token}` } : {});

    const on = (selector, event, handler) => {
        const el = document.querySelector(selector);
        if (el) el.addEventListener(event, (e) => { e.preventDefault(); handler(e.currentTarget); });
    };

    on('[data-demo="hello"]', 'submit', async (form) => {
        const name = new FormData(form).get('name') || 'stranger';
        try { await show('hello', await fetch(`/hello/${encodeURIComponent(name)}`)); } catch (e) { fail('hello', e); }
    });

    on('[data-demo="post-create"]', 'submit', async (form) => {
        const title = new FormData(form).get('title');
        try { await show('rest', await json('POST', '/api/posts', { title, published: true })); } catch (e) { fail('rest', e); }
    });

    on('[data-demo="post-list"]', 'click', async () => {
        try { await show('rest', await json('GET', '/api/posts?per_page=5')); } catch (e) { fail('rest', e); }
    });

    on('[data-demo="graphql"]', 'submit', async (form) => {
        const query = new FormData(form).get('query');
        try { await show('graphql', await json('POST', '/api/graphql', { query })); } catch (e) { fail('graphql', e); }
    });

    on('[data-demo="token"]', 'submit', async (form) => {
        const data = new FormData(form);
        const payload = {
            email: data.get('email') || 'demo@example.com',
            password: data.get('password') || 'password123',
            device_name: 'demo page',
            abilities: data.get('read_only') ? ['tasks:read'] : ['tasks:read', 'tasks:write'],
        };
        try {
            const response = await json('POST', '/api/auth/token', payload);
            const clone = response.clone();
            if (response.ok) token = (await clone.json()).token;
            await show('tokens', response);
        } catch (e) { fail('tokens', e); }
    });

    on('[data-demo="tasks-list"]', 'click', async () => {
        try { await show('tokens', await json('GET', '/api/tasks', null, bearer())); } catch (e) { fail('tokens', e); }
    });

    on('[data-demo="tasks-create"]', 'click', async () => {
        const task = { title: `Created from the demo at ${new Date().toLocaleTimeString()}` };
        try { await show('tokens', await json('POST', '/api/tasks', task, bearer())); } catch (e) { fail('tokens', e); }
    });

    on('[data-demo="tasks-anon"]', 'click', async () => {
        try { await show('tokens', await json('GET', '/api/tasks')); } catch (e) { fail('tokens', e); }
    });

    on('[data-demo="csrf"]', 'click', async () => {
        try {
            await show('csrf', await fetch('/logout', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'no_token=1',
            }));
        } catch (e) { fail('csrf', e); }
    });
})();
