// What makes a computer at the restaurant hear a new order, on every dashboard page and on the till:
//  1. the loud bell (bell.js) for an order, a waiter call or a booking, whatever page is open. The order board, the
//     kitchen and the driver page have their own; there this only takes note, so leaving them rings nothing twice.
//  2. Web Push: once allowed, the browser shows a Windows notification even with EgHub closed (sw-dashboard), and a page
//     that is open but minimised is told at once instead of waiting for its slowed-down timer.
// Loaded by layouts.base when signed in on app.<domain>, never in an EgHub support session; the Android apps have their own push.
import { ringBell } from './bell';
import { inApp, store } from './native';

const meta = document.querySelector('meta[name="eg-desk"]');
if (meta && !inApp()) {
    const d = meta.dataset;
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const all = (selector) => [...document.querySelectorAll(selector)];

    // ---- 1. the bell ----
    const MUTED = 'eghub.alarm.muted'; // the same switch as the order board's alarm
    const HEARD = 'eghub.heard.' + d.user;
    const RINGS = 3;
    const RING_EVERY_MS = 5000;
    const FRESH_MS = 15 * 60000; // opening EgHub in the morning does not ring for last night
    const ownSound = !!document.querySelector('#board') || (!d.feed && !document.querySelector('[data-notifications]'));
    let audio = null;
    let ringing = null;

    const isMuted = () => { try { return localStorage.getItem(MUTED) === '1'; } catch { return false; } };
    function wake() {
        try {
            audio ??= new (window.AudioContext || window.webkitAudioContext)();
            return audio.state === 'suspended' ? audio.resume().catch(() => {}) : Promise.resolve();
        } catch { return Promise.resolve(); }
    }
    // a browser tab may sound only after the first tap; an installed app may from the start
    ['pointerdown', 'keydown'].forEach((e) => document.addEventListener(e, wake, { once: true, passive: true }));

    function quiet() {
        clearInterval(ringing);
        ringing = null;
    }
    async function ring() {
        if (isMuted()) return;
        await Promise.race([wake(), new Promise((r) => setTimeout(r, 400))]);
        if (audio?.state !== 'running') return;
        quiet();
        let left = RINGS;
        const once = () => {
            if (isMuted() || left-- <= 0) return quiet();
            ringBell(audio);
        };
        once();
        ringing = setInterval(once, RING_EVERY_MS);
    }

    /** The bell's list as the server sent it: rings once for what this browser has not heard yet. */
    function hear(data) {
        const now = Date.parse(data.now);
        const loud = (data.items || []).filter((i) => i.ring).map((i) => ({ key: i.key, at: Date.parse(i.at) }));
        const heard = store.get(HEARD);
        const fresh = heard ? loud.filter((i) => i.at >= heard.at && !heard.keys.includes(i.key) && now - i.at < FRESH_MS) : [];
        const at = Math.max(heard?.at ?? now, ...loud.map((i) => i.at));
        store.set(HEARD, { at, keys: loud.filter((i) => i.at === at).map((i) => i.key) });
        if (fresh.length && !ownSound) ring();
    }
    window.addEventListener('eg-bell', (e) => hear(e.detail));
    document.querySelector('[data-bell]')?.addEventListener('click', quiet);

    all('[data-bell-mute]').forEach((button) => {
        const draw = () => {
            button.textContent = isMuted() ? button.dataset.off : button.dataset.on;
            button.setAttribute('aria-pressed', isMuted() ? 'false' : 'true');
        };
        button.addEventListener('click', (e) => {
            e.stopPropagation();
            try { localStorage.setItem(MUTED, isMuted() ? '0' : '1'); } catch {}
            draw();
            if (isMuted()) quiet();
            else wake().then(() => audio && ringBell(audio, 1));
        });
        draw();
    });

    // the till has no bell in its header: it asks for the list itself
    if (d.feed && !document.querySelector('[data-notifications]')) {
        let timer = null;
        const poll = async () => {
            try {
                const res = await fetch(d.feed, { headers: { Accept: 'application/json' } });
                if (res.ok) hear(await res.json());
            } catch {}
            clearTimeout(timer);
            timer = setTimeout(poll, 20000);
        };
        window.addEventListener('eg-push-arrived', poll);
        poll();
    }

    // ---- 2. notifications of the computer ----
    const SENT = 'eg-web-push-sent';
    const OFF = 'eg-web-push-off';
    const LATER = 'eg-web-push-later';
    const REFRESH_MS = 6 * 3600e3;
    const supported = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

    const post = (url, body, keepalive = false) => fetch(url, {
        method: 'POST', keepalive, credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
        body: JSON.stringify(body),
    });
    const bytes = (key) => Uint8Array.from(atob(key.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0));
    const same = (a, b) => a && a.length === b.length && a.every((x, i) => x === b[i]);

    function deviceName() {
        const ua = navigator.userAgent;
        const browser = /Edg\//.test(ua) ? 'Edge' : /Firefox\//.test(ua) ? 'Firefox' : /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : '';
        const system = /Windows/.test(ua) ? 'Windows' : /Android/.test(ua) ? 'Android' : /iPhone|iPad/.test(ua) ? 'iPhone' : /Mac OS/.test(ua) ? 'Mac' : /Linux/.test(ua) ? 'Linux' : '';
        return [browser, system].filter(Boolean).join(' · ') || null;
    }

    async function subscribe() {
        const registration = await navigator.serviceWorker.ready;
        const answer = await fetch(d.web, { headers: { Accept: 'application/json' } });
        if (!answer.ok) throw new Error(answer.status);
        const key = bytes((await answer.json()).key);
        let sub = await registration.pushManager.getSubscription();
        if (sub && !same(new Uint8Array(sub.options.applicationServerKey || []), key)) {
            await sub.unsubscribe();
            sub = null;
        }
        sub ??= await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key });
        const { endpoint, keys } = sub.toJSON();
        const saved = await post(d.web, { endpoint, p256dh: keys.p256dh, auth: keys.auth, device: deviceName() });
        if (!saved.ok) throw new Error(saved.status);
        store.set(SENT, { endpoint, user: d.user, at: Date.now() });
        return endpoint;
    }

    function state() {
        if (!supported) return 'none';
        if (Notification.permission === 'denied') return 'blocked';
        return Notification.permission === 'granted' && !store.get(OFF) && store.get(SENT)?.user === d.user ? 'on' : 'off';
    }
    function draw(failed = false) {
        const now = state();
        all('[data-desk-state]').forEach((el) => { el.hidden = el.dataset.deskState !== now; });
        all('[data-desk-card]').forEach((el) => { el.hidden = false; }); // the Android apps never get here
        all('[data-desk-failed]').forEach((el) => { el.hidden = !failed; });
        const later = store.get(LATER);
        all('[data-desk-banner]').forEach((el) => { el.hidden = now !== 'off' || !!store.get(OFF) || (later && Date.now() - later < 7 * 86400e3); });
    }

    async function test() {
        const res = await post(d.webTest, { endpoint: store.get(SENT)?.endpoint || '' });
        if (!res.ok) throw new Error(res.status);
    }
    const busy = (selector, work) => all(selector).forEach((button) => button.addEventListener('click', async () => {
        button.disabled = true;
        let failed = false;
        try { await work(); } catch (e) { failed = true; console.warn('notifications', e); }
        button.disabled = false;
        draw(failed);
    }));
    busy('[data-desk-on]', async () => {
        if (await Notification.requestPermission() !== 'granted') return;
        store.set(OFF, null);
        await subscribe();
        await test();
    });
    busy('[data-desk-test]', test);
    busy('[data-desk-off]', async () => {
        const last = store.get(SENT);
        store.set(OFF, true);
        store.set(SENT, null);
        if (last?.endpoint) await post(d.unregister, { token: last.endpoint });
    });
    all('[data-desk-later]').forEach((b) => b.addEventListener('click', () => { store.set(LATER, Date.now()); draw(); }));

    if (supported) {
        navigator.serviceWorker.addEventListener('message', (e) => {
            if (e.data?.type === 'eg-push') window.dispatchEvent(new CustomEvent('eg-push-arrived'));
        });
        const last = store.get(SENT);
        if (Notification.permission === 'granted' && !store.get(OFF) && !(last?.user === d.user && Date.now() - last.at < REFRESH_MS)) {
            subscribe().then(() => draw()).catch(() => {});
        }
        // signing out: this computer stops hearing for this account
        document.querySelectorAll('form[action$="/logout"]').forEach((form) => form.addEventListener('submit', () => {
            const sent = store.get(SENT);
            if (sent?.endpoint) {
                post(d.unregister, { token: sent.endpoint }, true).catch(() => {});
                store.set(SENT, null);
            }
        }));
    }
    draw();
}
