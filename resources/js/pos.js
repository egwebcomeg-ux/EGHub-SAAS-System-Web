// POS: item grid, ticket, takeaway/table, discount, payment with change, open orders, receipts and the
// customer-facing display (mirrored through BroadcastChannel). The server recomputes every amount.
import { canScanQr, planVouchers, scanQr } from './corporate-vouchers';
import { createOffline, NetworkError, printLocalReceipt } from './pos-offline';
import './kb-drawer';
import { bindPager, pagerButtons, pagerStatus } from './pager-call';
import { createNativePrinter } from './native-print';
import { createBrowserKitchenPrinter } from './browser-print';
import { quoteAt } from './delivery-geo';
import { loadGoogleMaps } from './gmaps';
import { charges } from './bill';

const dataEl = document.getElementById('pos-data');
if (dataEl) {
    const D = JSON.parse(dataEl.textContent);
    const T = JSON.parse(document.getElementById('pos-i18n').textContent);
    const $ = (s, r = document) => r.querySelector(s);
    const $$ = (s, r = document) => [...r.querySelectorAll(s)];
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
    const fmt = (n) => `${Math.round(n * 100) / 100} ${D.currency}`;
    const session = { csrf: $('meta[name="csrf-token"]').content };
    const items = Object.fromEntries(D.items.map((i) => [i.id, i]));
    const display = 'BroadcastChannel' in window ? new BroadcastChannel('eghub-pos') : null;
    const uuid = () => crypto.randomUUID?.() ?? 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
        const r = (crypto.getRandomValues(new Uint8Array(1))[0] & 15);
        return (c === 'x' ? r : (r & 3) | 8).toString(16);
    });

    const CC = D.mode === 'callcenter'; // call-center mode: delivery / pickup, caller lookup, no payment here
    let ccPoint = () => null; // the pinned customer location (set by the call-center map below)
    let resetPoint = () => {};
    let renderCc = () => {}; // call-center panel: steps, zone facts, summary line (set below)
    let resetCc = () => {};
    let goStep = () => {};
    let ccLookup = () => {}; // call center: look the caller up by the mobile typed (set below)
    let customerReset = () => {}; // POS: clears the name found for the mobile (set below)
    // a branch priced by distance (call center): the customer's place (pin) or a distance ring prices the delivery
    const DIST = CC && D.pricing?.method === 'distance';
    let ccDelivery = () => zones[$('[data-zone]')?.value] || null; // the delivery chosen: {name, fee, min, minutes}
    let ccDeliveryFields = () => ({}); // what the distance block adds to the order (pin or ring, address parts)
    const zones = Object.fromEntries((D.zones || []).map((z) => [z.id, z]));
    let state = { type: CC ? 'delivery' : 'takeaway', table: '', lines: [], category: 'all' };
    let lastOrderId = null;
    let lastOffline = null; // the last sale saved on this device while offline (printed from here)
    // offline mode (POS only): terminal, catalog and the sales made without internet, synced when it is back
    const off = !CC && D.tenant ? createOffline(D, session) : null;
    // inside the EgHub cashier app: the app's printers (receipt, kitchen per station); null in a browser
    const printer = !CC && D.printing ? createNativePrinter({
        tenant: D.tenant, csrf: () => session.csrf, printing: D.printing,
        urls: { jobs: D.urls.printJobs, release: D.urls.printRelease, queue: D.urls.printQueue }, texts: T.native || {},
    }) : null;
    // in a browser: this device may print the kitchen tickets of new orders (waiters' orders and the rest, as the owner chose)
    const browserKitchen = !CC && !printer && D.printing ? createBrowserKitchenPrinter({
        tenant: D.tenant, csrf: () => session.csrf, kitchenAuto: D.printing.kitchenAuto,
        urls: { jobs: D.urls.printJobs, queue: D.urls.printQueue, receipt: D.urls.receipt },
    }) : null;

    // every request of the screen: a lost connection throws NetworkError (with a readable message), a refusal Error
    async function api(url, body, method = 'POST') {
        if (off) {
            try {
                return await off.request(url, { method, body });
            } catch (e) {
                if (e instanceof NetworkError) e.message = T.noInternet;
                throw e;
            }
        }
        const res = await fetch(url, {
            method, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': session.csrf },
            body: body ? JSON.stringify(body) : undefined,
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw Object.assign(new Error(data.message || (data.errors ? Object.values(data.errors)[0][0] : res.status)), { status: res.status });
        return data;
    }
    const getJson = (url) => api(url, null, 'GET');
    // Money that moves once (a top-up, a gift card, a refund, a drawer movement): the request carries a one-time key,
    // kept until the server answers. When the answer is lost and the cashier presses again, the same key goes and the
    // server says it was already saved (409) instead of saving it twice (App\Http\Middleware\SubmitOnce).
    const onceKeys = new Map();
    async function apiOnce(url, body) {
        const signature = url + '|' + JSON.stringify(body);
        const key = onceKeys.get(signature) ?? uuid();
        onceKeys.set(signature, key);
        try {
            const data = await api(url, { ...body, _once: key });
            onceKeys.delete(signature);
            return data;
        } catch (e) {
            if (e.status === 409) onceKeys.delete(signature); // told it is saved: a next press is a new one
            throw e;
        }
    }

    // ---- menu grid ----
    function renderCats() {
        $('[data-cats]').innerHTML = [{ id: 'all', name: T.all }, ...D.categories].map((c) =>
            `<button type="button" data-cat="${c.id}" class="btn min-h-9 shrink-0 rounded-full px-4 ${String(state.category) === String(c.id) ? 'bg-navy-800 text-white' : 'bg-navy-50'}">${esc(c.name)}</button>`).join('');
    }
    function renderItems() {
        const q = $('[data-search]').value.trim().toLowerCase();
        const list = D.items.filter((i) => (state.category === 'all' || String(i.category) === String(state.category)) && (!q || i.name.toLowerCase().includes(q)));
        $('[data-items]').innerHTML = list.map((i) => `
            <button type="button" data-add="${i.id}" ${i.soldOut ? 'disabled' : ''}
                class="flex min-h-24 flex-col justify-between rounded-xl border border-navy-100 bg-white p-3 text-start shadow-sm active:scale-[.98] disabled:opacity-40">
                <span class="font-bold leading-snug">${esc(i.name)}</span>
                <span class="text-sm font-extrabold text-brand-700">${i.soldOut ? esc(T.soldOut) : fmt(i.price)}</span>
            </button>`).join('');
    }
    $('[data-cats]').addEventListener('click', (e) => {
        const b = e.target.closest('[data-cat]');
        if (!b) return;
        state.category = b.dataset.cat;
        renderCats();
        renderItems();
    });
    $('[data-search]').addEventListener('input', renderItems);

    // ---- options dialog ----
    const optDialog = $('[data-options-dialog]');
    let optItem = null;
    function openOptions(item) {
        optItem = item;
        $('[data-options-title]').textContent = item.name;
        $('[data-line-notes]').value = '';
        // an option is one chip: the whole chip is the target and the chosen one is filled, no radio or checkbox drawn
        $('[data-options-body]').innerHTML = item.groups.map((g) => `
            <fieldset><legend class="mb-2 flex flex-wrap items-center gap-2 text-sm font-extrabold text-navy-700">${esc(g.name)}
                ${g.required ? `<span class="badge bg-brand-100 text-brand-700">${esc(T.required)}</span>` : ''}
                ${g.type !== 'single' && g.max ? `<span class="text-xs font-semibold text-navy-500">${esc(T.chooseUpTo.replace('__N__', g.max))}</span>` : ''}</legend>
            <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">${g.options.map((o) => `
                <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-xl border border-navy-100 px-3 py-2 text-sm font-semibold ring-brand-500 has-[:checked]:border-brand-600 has-[:checked]:bg-brand-50 has-[:checked]:text-brand-800 has-[:disabled]:cursor-not-allowed has-[:disabled]:opacity-40 has-[:focus-visible]:ring-2">
                    <input type="${g.type === 'single' ? 'radio' : 'checkbox'}" name="g${g.id}" value="${o.id}" data-opt data-group="${g.id}" ${o.soldOut ? 'disabled' : ''} ${g.type === 'single' && o.default && !o.soldOut ? 'checked' : ''} class="peer sr-only">
                    <span class="min-w-0 flex-1 leading-snug">${esc(o.name)}</span>
                    ${o.price ? `<span class="shrink-0 text-xs font-bold text-navy-500" dir="ltr">+${o.price}</span>` : ''}
                    <span class="hidden shrink-0 font-extrabold text-brand-700 peer-checked:inline" aria-hidden="true">✓</span>
                </label>`).join('')}</div></fieldset>`).join('');
        optPrice();
        optDialog.showModal();
    }
    // the price of the item with what is ticked so far, on the "Add" button
    function optPrice() {
        const ids = $$('[data-opt]:checked', optDialog).map((i) => Number(i.value));
        const extra = optItem.groups.flatMap((g) => g.options).filter((o) => ids.includes(o.id)).reduce((sum, o) => sum + Number(o.price || 0), 0);
        $('[data-options-price]').textContent = fmt(Number(optItem.price) + extra);
    }
    optDialog.addEventListener('change', (e) => {
        const input = e.target.closest('[data-opt]');
        if (!input) return;
        const g = optItem.groups.find((x) => x.id === Number(input.dataset.group));
        if (input.type === 'checkbox' && g.max && $$(`[data-group="${g.id}"]:checked`, optDialog).length > g.max) input.checked = false;
        optPrice();
    });
    $('[data-options-add]').addEventListener('click', () => {
        const ids = $$('[data-opt]:checked', optDialog).map((i) => Number(i.value));
        const missing = optItem.groups.find((g) => g.required && !g.options.some((o) => ids.includes(o.id)));
        if (missing) return alert(T.pickRequired.replace('__G__', missing.name));
        addLine(optItem, ids, $('[data-line-notes]').value.trim());
        optDialog.close();
    });

    function addLine(item, optionIds = [], notes = '') {
        const same = state.lines.find((l) => l.item_id === item.id && l.notes === notes && l.option_ids.join() === optionIds.join());
        if (same) same.qty++;
        else state.lines.push({ item_id: item.id, option_ids: optionIds, qty: 1, notes });
        render();
    }
    $('[data-items]').addEventListener('click', (e) => {
        const b = e.target.closest('[data-add]');
        if (!b) return;
        const item = items[b.dataset.add];
        item.groups.length ? openOptions(item) : addLine(item);
    });

    // ---- ticket ----
    const unit = (l) => {
        const item = items[l.item_id];
        return item.price + item.groups.flatMap((g) => g.options).filter((o) => l.option_ids.includes(o.id)).reduce((s, o) => s + o.price, 0);
    };
    function totals() {
        const subtotal = state.lines.reduce((s, l) => s + unit(l) * l.qty, 0);
        const raw = Number($('[data-discount]')?.value || 0);
        const staff = Math.round(Math.min(subtotal, $('[data-discount-kind]')?.value === 'percent' ? subtotal * raw / 100 : raw) * 100) / 100;
        // the voucher's discount as the server priced it for this exact cart (re-checked when the cart changes)
        const voucher = state.coupon && state.coupon.key === couponKey(staff) ? Math.min(subtotal - staff, state.coupon.off) : 0;
        const discount = staff + voucher;
        const { service, tax } = charges(subtotal - discount, state.type === 'dine_in', D);
        const zone = CC && state.type === 'delivery' ? ccDelivery() : null;
        const delivery = zone ? zone.fee : 0;
        return { subtotal, staff, voucher, discount: Math.round(discount * 100) / 100, service, tax, delivery, zone, total: subtotal - discount + service + tax + delivery };
    }

    // ---- voucher / coupon code (loyalty vouchers, campaign coupons): checked by the server, never priced here ----
    const phoneValue = () => $('[data-customer-phone]')?.value.trim() || '';
    function couponKey(staff) {
        return JSON.stringify([state.lines, phoneValue(), staff]);
    }
    function couponInfo(text, ok) {
        const info = $('[data-coupon-info]');
        if (!info) return;
        info.textContent = text || '';
        info.classList.toggle('hidden', !text);
        info.classList.toggle('text-emerald-700', !!ok);
        info.classList.toggle('text-red-600', !ok);
    }
    let couponTimer = null;
    async function applyCoupon(code) {
        if (!D.urls.coupon) return;
        code = (code || '').trim().toUpperCase();
        if (!code) { state.coupon = null; couponInfo(''); render(); return; }
        if (!state.lines.length) return;
        const staff = totals().staff;
        const key = couponKey(staff);
        try {
            const r = await api(D.urls.coupon, { coupon: code, items: state.lines, customer_phone: phoneValue() || null, discount: staff });
            state.coupon = { code: r.code, off: r.discount, key };
            couponInfo(`${r.code} · ${r.label} · −${fmt(r.discount)}`, true);
        } catch (e) {
            state.coupon = null;
            couponInfo(e.message, false);
        }
        render();
    }
    $('[data-coupon-apply]')?.addEventListener('click', () => applyCoupon($('[data-coupon]').value));
    $('[data-coupon]')?.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); applyCoupon(e.target.value); } });
    $('[data-customer-phone]')?.addEventListener('change', () => { if (state.coupon) applyCoupon(state.coupon.code); });
    // the cart changed under an applied voucher: price it again for the new cart
    function recheckCoupon() {
        if (!state.coupon || state.coupon.key === couponKey(totals().staff)) return;
        clearTimeout(couponTimer);
        couponTimer = setTimeout(() => (state.lines.length ? applyCoupon(state.coupon.code) : ((state.coupon = null), couponInfo(T.voucherRemoved, false), render())), 400);
    }
    function render() {
        $$('[data-type]').forEach((b) => {
            const on = b.dataset.type === state.type;
            b.classList.toggle('bg-navy-800', on);
            b.classList.toggle('text-white', on);
            b.classList.toggle('bg-navy-50', !on);
        });
        $('[data-table-box]')?.classList.toggle('hidden', state.type !== 'dine_in');
        $('[data-delivery-box]')?.classList.toggle('hidden', state.type !== 'delivery');
        $('[data-lines]').innerHTML = state.lines.length ? state.lines.map((l, i) => {
            const item = items[l.item_id];
            const opts = item.groups.flatMap((g) => g.options).filter((o) => l.option_ids.includes(o.id)).map((o) => o.name).join('، ');
            return `<li class="flex items-center gap-2 py-2">
                <div class="min-w-0 flex-1"><div class="font-semibold">${esc(item.name)}</div>
                    ${opts ? `<div class="text-xs text-navy-500">${esc(opts)}</div>` : ''}${l.notes ? `<div class="text-xs text-brand-700">${esc(l.notes)}</div>` : ''}</div>
                <button type="button" class="grid size-10 shrink-0 place-items-center rounded-lg md:size-9 ${l.notes ? 'bg-brand-50 text-brand-700' : 'text-navy-500 hover:bg-navy-50'}" data-line-note="${i}" title="${esc(T.addNote)}" aria-label="${esc(T.addNote)}">📝</button>
                <div class="flex items-center rounded-lg border border-navy-100">
                    <button type="button" class="size-10 md:size-9" data-step="-1" data-i="${i}">−</button><b class="w-6 text-center">${l.qty}</b>
                    <button type="button" class="size-10 md:size-9" data-step="1" data-i="${i}">+</button></div>
                <div class="w-16 text-end text-sm font-bold">${Math.round(unit(l) * l.qty * 100) / 100}</div>
            </li>`;
        }).join('') : `<li class="py-10 text-center text-sm text-navy-500">${esc(T.empty)}</li>`;
        const t = totals();
        const row = (label, v, cls = '') => `<div class="flex justify-between ${cls}"><span>${esc(label)}</span><span>${fmt(v)}</span></div>`;
        $('[data-totals]').innerHTML = (t.discount || t.service || t.tax || t.delivery ? row(T.subtotal, t.subtotal) : '')
            + (t.staff ? row(T.discount, -t.staff, 'text-emerald-700') : '')
            + (t.voucher ? row(T.voucher.replace('__C__', state.coupon.code), -t.voucher, 'text-emerald-700') : '') + (t.service ? row(T.service, t.service) : '')
            + (t.tax ? row(T.tax, t.tax) : '') + (t.delivery ? row(T.deliveryFee, t.delivery) : '') + row(T.total, t.total, 'text-lg font-extrabold');
        if (CC) renderCc(t);
        // phones: the bar under the menu shows how many items the order has and its total
        const bar = $('[data-ticket-bar]');
        if (bar) {
            $('[data-ticket-count]', bar).textContent = state.lines.reduce((n, l) => n + l.qty, 0);
            $('[data-ticket-total]', bar).textContent = fmt(t.total);
        }
        display?.postMessage({ lines: state.lines.map((l) => ({ name: items[l.item_id].name, qty: l.qty, amount: unit(l) * l.qty })), totals: t, currency: D.currency });
        syncExtras();
        recheckCoupon();
    }
    // ---- notes, discount, voucher (POS): folded behind their chips until used; a filled one stays open ----
    const extraOpen = new Set();
    const extraFilled = {
        notes: () => !!$('[data-notes]').value.trim(),
        discount: () => Number($('[data-discount]')?.value || 0) > 0,
        coupon: () => !!($('[data-coupon]')?.value.trim() || state.coupon),
    };
    function syncExtras() {
        $$('[data-extra]').forEach((chip) => {
            const key = chip.dataset.extra;
            if (extraFilled[key]()) extraOpen.add(key);
            const open = extraOpen.has(key);
            $(`[data-extra-panel="${key}"]`).classList.toggle('hidden', !open);
            chip.setAttribute('aria-expanded', open);
            chip.classList.toggle('bg-brand-50', open);
            chip.classList.toggle('text-brand-700', open);
            chip.classList.toggle('bg-navy-50', !open);
        });
    }
    $$('[data-extra]').forEach((chip) => chip.addEventListener('click', () => {
        const key = chip.dataset.extra;
        // a second tap folds it again, unless something is written in it
        if (extraOpen.has(key) && !extraFilled[key]()) extraOpen.delete(key);
        else extraOpen.add(key);
        syncExtras();
        if (extraOpen.has(key)) {
            const field = $(`[data-extra-panel="${key}"] input`);
            field.focus();
            field.select();
        }
    }));
    $('[data-notes]').addEventListener('input', syncExtras);
    // ---- a note on one item (any item, with options or not): it rides with that line to the kitchen and the receipt ----
    const noteDialog = $('[data-note-dialog]');
    let noteLine = null;
    function openNote(i) {
        noteLine = state.lines[i];
        $('[data-note-item]').textContent = items[noteLine.item_id].name;
        $('[data-note-input]').value = noteLine.notes || '';
        noteDialog.showModal();
        $('[data-note-input]').focus();
    }
    function saveNote() {
        if (!noteLine) return;
        noteLine.notes = $('[data-note-input]').value.trim().slice(0, 200);
        // the same item with the same options and the same note is one line
        const twin = state.lines.find((l) => l !== noteLine && l.item_id === noteLine.item_id && l.notes === noteLine.notes && l.option_ids.join() === noteLine.option_ids.join());
        if (twin) {
            twin.qty += noteLine.qty;
            state.lines.splice(state.lines.indexOf(noteLine), 1);
        }
        noteLine = null;
        noteDialog.close();
        render();
    }
    $('[data-note-save]').addEventListener('click', saveNote);
    $('[data-note-input]').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); saveNote(); } });
    $('[data-lines]').addEventListener('click', (e) => {
        const n = e.target.closest('[data-line-note]');
        if (n) return openNote(Number(n.dataset.lineNote));
        const b = e.target.closest('[data-step]');
        if (!b) return;
        const l = state.lines[Number(b.dataset.i)];
        l.qty += Number(b.dataset.step);
        if (l.qty < 1) state.lines.splice(Number(b.dataset.i), 1);
        render();
    });
    $$('[data-type]').forEach((b) => b.addEventListener('click', () => { state.type = b.dataset.type; render(); }));
    if (!CC) {
        $('[data-table]').innerHTML += D.tables.map((t) => `<option value="${t.id}">${esc(T.table.replace('__N__', t.name))}</option>`).join('');
        $('[data-table]').addEventListener('change', (e) => (state.table = e.target.value));
    }
    $('[data-discount]')?.addEventListener('input', render);
    $('[data-discount-kind]')?.addEventListener('change', render);
    $('[data-clear]').addEventListener('click', () => { if (state.lines.length && confirm(T.clearAsk)) reset(); });

    // one id per ticket until it is placed: a second tap, or a retry after an error, is the same sale to the server
    let ticketUuid = uuid();
    // one request at a time: the send and pay buttons wait for the answer
    let submitting = false;
    async function submitOnce(buttons, work) {
        if (submitting) return;
        submitting = true;
        buttons.forEach((b) => b && (b.disabled = true));
        try {
            await work();
        } finally {
            submitting = false;
            buttons.forEach((b) => b && (b.disabled = false));
        }
    }

    function reset() {
        ticketUuid = uuid();
        state = { ...state, lines: [], table: '', coupon: null };
        if ($('[data-table]')) $('[data-table]').value = '';
        if ($('[data-coupon]')) $('[data-coupon]').value = '';
        couponInfo('');
        ['[data-customer-name]', '[data-customer-phone]', '[data-notes]', '[data-phone2]', '[data-zone]', '[data-address]', '[data-address-label]']
            .forEach((sel) => { if ($(sel)) $(sel).value = ''; });
        if (CC) {
            resetPoint();
            state.type = 'delivery';
            resetCc();
        }
        customerReset();
        if ($('[data-discount]')) $('[data-discount]').value = 0;
        extraOpen.clear();
        render();
    }

    function payload(pay, clientUuid = ticketUuid) {
        const p = {
            client_uuid: clientUuid, type: state.type, table_id: state.type === 'dine_in' ? Number(state.table) || null : null,
            items: state.lines, discount: totals().staff, pay: pay || null,
            customer_name: $('[data-customer-name]').value.trim(), customer_phone: $('[data-customer-phone]').value.trim(), notes: $('[data-notes]').value.trim(),
        };
        if (CC) {
            p.phone_2 = $('[data-phone2]').value.trim();
            p.channel = document.querySelector('[data-cc-channel]:checked')?.value || 'callcenter';
        }
        if (state.coupon) p.coupon = state.coupon.code;
        if (CC && state.type === 'delivery') {
            Object.assign(p, { zone_id: DIST ? null : Number($('[data-zone]').value) || null, address: $('[data-address]').value.trim(), address_label: $('[data-address-label]').value.trim() });
            if (ccPoint()) Object.assign(p, { lat: ccPoint()[0], lng: ccPoint()[1] });
            if (DIST) Object.assign(p, ccDeliveryFields());
        }
        return p;
    }
    function canSubmit() {
        if (!state.lines.length) return false;
        if (state.type === 'dine_in' && !state.table) { alert(T.chooseTable); return false; }
        if (!CC && D.requirePhone && !phoneValue()) { setTicket(true); alert(T.phoneRequired); $('[data-customer-phone]').focus(); return false; }
        if (CC) {
            if (!$('[data-customer-phone]').value.trim()) { goStep('customer', true); alert(T.phoneFirst); $('[data-customer-phone]').focus(); return false; }
            if (state.type === 'delivery') {
                const t = totals();
                if (!t.zone) { goStep('delivery'); alert(DIST ? (ccPoint() ? T.outsideArea : T.choosePlace) : T.chooseZone); return false; }
                if (!$('[data-address]').value.trim()) { goStep('delivery'); alert(T.enterAddress); $('[data-address]').focus(); return false; }
                if (t.zone.min > 0 && t.subtotal - t.discount < t.zone.min) { alert(T.minOrder.replace('__A__', fmt(t.zone.min))); return false; }
            }
        }
        return true;
    }

    // ---- call center: caller card, saved addresses, delivery zone, steps ----
    if (CC) {
        const panel = $('[data-cc-panel]');
        const zoneSel = $('[data-zone]');
        zoneSel.innerHTML += D.zones.map((z) => `<option value="${z.id}">${esc(z.name)} · ${fmt(z.fee)}${z.minutes ? ' · ' + esc(T.minutes.replace('__N__', z.minutes)) : ''}</option>`).join('');
        zoneSel.addEventListener('change', render);
        let saved = [];

        // ---- manual zones: the main area, then its street / sub-area (as the guest picks it on the menu) ----
        const rootSel = $('[data-zone-root]');
        const subSel = $('[data-zone-sub]');
        const kidsOf = (id) => D.zones.filter((z) => z.parent === id);
        // a sub-area whose main area is not offered on its own is listed with the main areas
        const roots = D.zones.filter((z) => !z.parent || !zones[z.parent]);
        const facts = (z) => [T.zoneFee.replace('__A__', fmt(z.fee)), z.min > 0 ? T.zoneMin.replace('__A__', fmt(z.min)) : '', z.minutes ? T.zoneTime.replace('__N__', z.minutes) : '']
            .filter(Boolean).join(' · ');
        if (rootSel) {
            rootSel.innerHTML += roots.map((z) => {
                const kids = kidsOf(z.id).length;
                return `<option value="${z.id}" title="${kids ? esc(T.streets.replace('__N__', kids)) : ''}">${esc(z.parent ? z.name : z.short)}${kids ? '' : ' · ' + fmt(z.fee)}</option>`;
            }).join('');
        }
        function fillSub(rootId, selected = '') {
            if (!subSel) return;
            const kids = rootId ? kidsOf(rootId) : [];
            subSel.innerHTML = `<option value="">${esc(T.chooseStreet)}</option>`
                + kids.map((z) => `<option value="${z.id}">${esc(z.short)} · ${fmt(z.fee)}${z.min > 0 ? ' · ' + esc(T.zoneMin.replace('__A__', fmt(z.min))) : ''}</option>`).join('');
            subSel.disabled = !kids.length;
            subSel.classList.toggle('hidden', !!rootId && !kids.length);
            rootSel.classList.toggle('col-span-2', !!rootId && !kids.length);
            subSel.value = selected;
        }
        // keeps the two pickers in step with the zone that is sent (picked from a saved address or the map)
        function syncPickers() {
            if (!rootSel) return;
            const z = zones[zoneSel.value];
            const rootId = z ? (z.parent && zones[z.parent] ? z.parent : z.id) : null;
            rootSel.value = rootId || '';
            fillSub(rootId, z && rootId !== z.id ? String(z.id) : '');
        }
        function setZone(id) {
            zoneSel.value = id || '';
            syncPickers();
            render();
        }
        rootSel?.addEventListener('change', () => {
            const id = Number(rootSel.value) || null;
            fillSub(id);
            // an area without streets is the zone itself; otherwise wait for the street
            zoneSel.value = id && !kidsOf(id).length ? id : '';
            render();
            if (id && kidsOf(id).length) subSel.focus();
        });
        subSel?.addEventListener('change', () => {
            zoneSel.value = subSel.value || '';
            render();
        });

        // ---- map: pin the customer, the zone whose drawn area contains the pin is chosen ----
        let point = null;
        let map = null;
        let marker = null;
        const inside = ([lat, lng], poly) => {
            let hit = false;
            for (let i = 0, j = poly.length - 1; i < poly.length; j = i++) {
                const [yi, xi] = poly[i];
                const [yj, xj] = poly[j];
                if ((xi > lng) !== (xj > lng) && lat < ((yj - yi) * (lng - xi)) / (xj - xi) + yi) hit = !hit;
            }
            return hit;
        };
        // sub-areas first: the most specific zone wins
        const drawn = D.zones.filter((z) => z.polygon && z.polygon.length >= 3).sort((a, b) => b.sub - a.sub);
        function setPoint(p, pickZone = true) {
            point = p;
            if (DIST) return distPoint(p, pickZone);
            const pinned = $('[data-pinned]');
            pinned.textContent = p ? '📍 ✓ ' + T.pinnedOnMap : '';
            pinned.classList.toggle('hidden', !p);
            $('[data-map-toggle]').classList.toggle('ring-2', !!p);
            $('[data-map-toggle]').classList.toggle('ring-emerald-500', !!p);
            if (!map) return;
            if (marker) marker.remove();
            marker = p ? L.marker(p).addTo(map) : null;
            if (p && pickZone) {
                const zone = drawn.find((z) => inside(p, z.polygon));
                if (zone) setZone(zone.id); else alert(T.outside);
            }
        }
        $('[data-map-toggle]').addEventListener('click', () => {
            const box = $('[data-cc-map]');
            box.classList.toggle('hidden');
            if (DIST) {
                $('[data-map-toggle]').setAttribute('aria-pressed', box.classList.contains('hidden') ? 'false' : 'true');
                $('[data-map-hint]')?.classList.toggle('hidden', box.classList.contains('hidden'));
                return map?.invalidateSize();
            }
            if (map || !window.L || box.classList.contains('hidden')) return;
            map = L.map(box).setView(drawn[0]?.polygon[0] || [30.0444, 31.2357], 12);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(map);
            drawn.forEach((z) => L.polygon(z.polygon, { color: '#0A2540', weight: 1, fillOpacity: 0.08 }).bindTooltip(z.name).addTo(map));
            if (drawn.length) map.fitBounds(drawn.flatMap((z) => z.polygon));
            map.on('click', (e) => setPoint([+e.latlng.lat.toFixed(6), +e.latlng.lng.toFixed(6)]));
            setPoint(point, false);
            if (point) map.setView(point, 15);
        });

        // ---- priced by distance: the customer's place on the map (draggable pin from the branch), the typed address
        // with live suggestions (saved / previous addresses first, then the geocoder), or a rough distance ring ----
        const ringSel = $('[data-ring]');
        const dist = { parts: null, autoText: '', seq: 0, timer: 0, cache: new Map(), results: [] };
        const pricing = DIST ? { method: 'distance', center: D.pricing.center, rings: D.pricing.rings } : null;
        const kmText = (d) => T.kmAway.replace('__K__', (Math.round(d * 10) / 10).toFixed(1));
        const ringText = (r) => T.upTo.replace('__K__', String(Math.round(r.km * 10) / 10));
        function distQuote() {
            if (point) {
                const q = quoteAt(pricing, [], point[0], point[1], kmText);
                return q ? { name: q.name, fee: q.fee, min: q.min, minutes: q.eta, km: q.km } : null;
            }
            const r = ringSel && ringSel.value !== '' ? D.pricing.rings[Number(ringSel.value)] : null;
            return r ? { name: ringText(r), fee: r.fee, min: r.min, minutes: r.eta, km: null, ring: true } : null;
        }
        if (DIST) {
            ccDelivery = distQuote;
            ccDeliveryFields = () => (point ? { address_parts: dist.parts || undefined } : { ring: ringSel.value !== '' ? Number(ringSel.value) : null, address_parts: dist.parts || undefined });
        }
        // the address line from the geocoder's parts: «شارع البحر، عمارة 12، قسم أول طنطا»
        const lineOf = (r) => [r.street, r.house_number ? T.building.replace('__N__', r.house_number) : '', r.area].filter(Boolean).join('، ') || r.label || '';
        function fillAddress(text, parts) {
            const box = $('[data-address]');
            // the agent's own words are never overwritten; the line we filled ourselves follows the pin
            if (text && (!box.value.trim() || box.value.trim() === dist.autoText)) {
                box.value = text;
                dist.autoText = text;
            }
            dist.parts = parts;
        }
        let reverseTimer = 0;
        let reverseSeq = 0;
        function reverseFill(p) {
            clearTimeout(reverseTimer);
            if (!D.urls.geoReverse || !D.geocoder) return;
            reverseTimer = setTimeout(async () => {
                const seq = ++reverseSeq;
                const url = new URL(D.urls.geoReverse, location.href);
                url.searchParams.set('lat', p[0]);
                url.searchParams.set('lng', p[1]);
                url.searchParams.set('map', D.gmaps ? 'google' : 'osm');
                const r = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' }).then((x) => (x.ok ? x.json() : null)).catch(() => null);
                if (!r || seq !== reverseSeq || point !== p || !r.found) return;
                fillAddress(lineOf(r), { street: r.street || undefined, building: r.house_number || undefined, area: r.area || r.city || undefined });
                render();
            }, 600);
        }
        function distPoint(p, lookUp) {
            if (ringSel && p) ringSel.value = '';
            const pinned = $('[data-pinned]');
            pinned.textContent = p ? '📍 ✓ ' + T.pinnedOnMap : '';
            pinned.classList.toggle('hidden', !p);
            if (map) {
                if (p && !marker) {
                    marker = L.marker(p, { draggable: true, autoPan: true, title: T.customerPin }).addTo(map);
                    marker.on('dragend', () => {
                        const ll = marker.getLatLng();
                        point = [+ll.lat.toFixed(6), +ll.lng.toFixed(6)];
                        distPoint(point, true);
                    });
                } else if (p) {
                    marker.setLatLng(p);
                } else if (marker) {
                    marker.remove();
                    marker = null;
                }
            }
            if (p && lookUp) reverseFill(p);
            render();
        }
        // the whole delivery area in view: the branch and its last ring
        function fitDist() {
            const last = D.pricing.rings[D.pricing.rings.length - 1];
            if (map && D.pricing.center && last) map.fitBounds(L.latLng(D.pricing.center).toBounds(last.km * 2000), { padding: [8, 8] });
        }
        function initDistMap() {
            const box = $('[data-cc-map]');
            if (!DIST || map || !window.L || !box) return;
            const center = D.pricing.center || [30.0444, 31.2357];
            map = L.map(box).setView(center, 14);
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(map);
            if (D.pricing.center) {
                // the rings around the branch, the last one is where delivery stops
                [...D.pricing.rings].reverse().forEach((r, i, all) => L.circle(center, {
                    radius: r.km * 1000, color: i === 0 ? '#0A2540' : '#64748b', weight: i === 0 ? 2 : 1, dashArray: i === 0 ? null : '4 4',
                    fillOpacity: i === all.length - 1 ? 0.06 : 0.03, interactive: false,
                }).addTo(map));
                L.circleMarker(center, { radius: 8, color: '#fff', weight: 3, fillColor: '#0A2540', fillOpacity: 1 })
                    .bindTooltip(D.branchName || T.restaurant, { permanent: false }).addTo(map);
                fitDist();
            }
            map.on('click', (e) => { point = [+e.latlng.lat.toFixed(6), +e.latlng.lng.toFixed(6)]; distPoint(point, true); });
            if (point) { distPoint(point, false); map.setView(point, 16); }
        }
        ringSel?.addEventListener('change', () => {
            if (ringSel.value !== '' && point) { point = null; distPoint(null, false); }
            render();
        });

        // «اكتب عنوان العميل»: after a pause (3+ letters) or Enter; the same words are asked once per screen
        const qBox = $('[data-addr-q]');
        const resultsBox = $('[data-addr-results]');
        function showResults(html) {
            resultsBox.innerHTML = html;
            resultsBox.classList.toggle('hidden', !html);
            qBox.setAttribute('aria-expanded', html ? 'true' : 'false');
        }
        const sourceIcon = { saved: '⭐', previous: '🕘', map: '📍' };
        function resultRow(r, i) {
            const d = r.delivery;
            const facts = r.outside ? `<span class="font-bold text-red-600">${esc(T.outsideShort)}</span>`
                : `${d.km != null ? `<span>${esc(T.km.replace('__K__', (Math.round(d.km * 10) / 10).toFixed(1)))}</span> · ` : ''}<b class="text-navy-900">${esc(fmt(d.fee))}</b>${d.min > 0 ? ` · <span>${esc(T.zoneMin.replace('__A__', fmt(d.min)))}</span>` : ''}`;
            return `<button type="button" role="option" class="flex min-h-12 w-full items-start gap-2 border-b border-navy-50 px-3 py-2 text-start last:border-0 ${r.outside ? 'cursor-not-allowed bg-navy-50/60 text-navy-400' : 'hover:bg-brand-50 focus:bg-brand-50'}" data-addr-pick="${i}" ${r.outside ? 'aria-disabled="true"' : ''}>
                <span class="mt-0.5 shrink-0" aria-hidden="true">${sourceIcon[r.source] || '📍'}</span>
                <span class="min-w-0 flex-1"><span class="block truncate text-sm font-bold" dir="auto">${esc(r.label)}</span>
                    <span class="block text-xs ${r.outside ? '' : 'text-navy-600'}">${r.source !== 'map' ? esc(r.source === 'saved' ? T.savedAddress : T.previousAddress) + ' · ' : ''}${facts}</span></span>
            </button>`;
        }
        async function suggest(more = false) {
            const q = qBox.value.trim();
            clearTimeout(dist.timer);
            if (q.length < 3 || !D.urls.geoSuggest) return showResults('');
            const key = q.toLowerCase() + '|' + phoneValue() + '|' + (more ? 1 : 0);
            const seq = ++dist.seq;
            let r = dist.cache.get(key);
            if (!r) {
                showResults(`<p class="p-3 text-sm text-navy-500">${esc(T.searching)}</p>`);
                const url = new URL(D.urls.geoSuggest, location.href);
                url.searchParams.set('q', q.slice(0, 100));
                url.searchParams.set('map', D.gmaps ? 'google' : 'osm');
                if (phoneValue()) url.searchParams.set('phone', phoneValue());
                if (more) url.searchParams.set('more', '1');
                r = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' }).then((x) => (x.ok ? x.json() : null)).catch(() => null);
                if (r?.ok) dist.cache.set(key, r);
            }
            if (seq !== dist.seq) return;
            dist.results = r?.results || [];
            const moreBtn = D.geocoder && r && !r.searched
                ? `<button type="button" class="flex min-h-11 w-full items-center gap-2 px-3 text-sm font-bold text-brand-700 hover:bg-brand-50" data-addr-more>🔎 ${esc(T.searchMap)}</button>` : '';
            if (!r) return showResults(`<p class="p-3 text-sm text-red-600">${esc(T.searchFailed)}</p>`);
            if (!dist.results.length) {
                return showResults(`<p class="p-3 text-sm text-navy-600">${esc(r.ok ? T.searchNone : T.searchFailed)}</p>${moreBtn}`);
            }
            showResults(dist.results.map(resultRow).join('') + moreBtn);
        }
        function pickResult(r) {
            if (!r || r.outside) return;
            showResults('');
            const p = [r.lat, r.lng];
            point = p;
            const parts = { street: r.street || undefined, building: r.house_number || undefined, area: r.area || r.city || undefined };
            if (r.text) {
                // a known address: its own line, kept as it was typed then
                $('[data-address]').value = r.text;
                dist.autoText = r.text;
                dist.parts = parts;
                if (r.address_label) $('[data-address-label]').value = r.address_label;
            } else {
                fillAddress(lineOf(r), parts);
            }
            distPoint(p, false);
            map?.setView(p, 17);
            qBox.value = r.label;
        }
        if (DIST && qBox) {
            qBox.addEventListener('input', () => {
                clearTimeout(dist.timer);
                if (qBox.value.trim().length < 3) return showResults('');
                dist.timer = setTimeout(() => suggest(false), 700);
            });
            qBox.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') { e.preventDefault(); suggest(true); }
                if (e.key === 'Escape') showResults('');
                if (e.key === 'ArrowDown') { e.preventDefault(); $('[data-addr-pick]:not([aria-disabled])', resultsBox)?.focus(); }
            });
            resultsBox.addEventListener('click', (e) => {
                if (e.target.closest('[data-addr-more]')) return suggest(true);
                const b = e.target.closest('[data-addr-pick]');
                if (b) pickResult(dist.results[Number(b.dataset.addrPick)]);
            });
            document.addEventListener('click', (e) => { if (!e.target.closest('[data-addr-search]')) showResults(''); });
            initDistMap();
        }
        // on Google the map library comes after the page: the distance map starts once it is in
        if (D.gmaps) loadGoogleMaps(D.gmaps).then(() => { if (DIST) initDistMap(); }).catch(() => {});

        // ---- saved addresses: one tap fills the zone (or the pin), the address and its name ----
        const pick = (a) => {
            $('[data-address]').value = a.text;
            $('[data-address-label]').value = a.label || '';
            if (DIST) {
                dist.autoText = a.text;
                dist.parts = a.parts || null;
                if (ringSel) ringSel.value = '';
                point = a.lat != null ? [a.lat, a.lng] : null;
                distPoint(point, false);
                if (point) map?.setView(point, 16);
                // an old address without its pin: look its words up
                else if (qBox) { qBox.value = a.text; suggest(false); }
                return;
            }
            setPoint(a.lat != null ? [a.lat, a.lng] : null, false);
            setZone(a.zone_id);
        };
        const savedName = (a) => (DIST ? a.zone || '' : zones[a.zone_id].name);
        const savedTitle = (a) => (DIST ? (a.label || T.savedAddress) : (a.label || zones[a.zone_id].short));
        function renderAddresses() {
            $('[data-addresses-box]').classList.toggle('hidden', !saved.length);
            const text = $('[data-address]').value.trim();
            $('[data-addresses]').innerHTML = saved.map((a, i) => {
                const on = (DIST ? (a.lat == null || (point && point[0] === a.lat && point[1] === a.lng)) : String(a.zone_id) === zoneSel.value) && a.text === text;
                const price = DIST && a.delivery ? ' · ' + fmt(a.delivery.fee) : DIST && a.outside ? ' · ' + T.outsideShort : '';
                return `<button type="button" class="flex min-h-11 min-w-0 max-w-full flex-col items-start rounded-xl border px-3 py-1.5 text-start ${on ? 'border-brand-600 bg-brand-50 ring-1 ring-brand-600' : 'border-navy-100 bg-white hover:border-navy-300'}" data-pick-address="${i}" aria-pressed="${on}" title="${esc(a.text)}">
                    <span class="text-sm font-bold">📍 ${esc(savedTitle(a))}${esc(price)}</span>
                    <span class="max-w-56 truncate text-xs text-navy-500">${savedName(a) ? esc(savedName(a)) + ' · ' : ''}${esc(a.text)}</span>
                </button>`;
            }).join('');
        }
        $('[data-addresses]').addEventListener('click', (e) => {
            const b = e.target.closest('[data-pick-address]');
            if (b) pick(saved[Number(b.dataset.pickAddress)]);
        });
        $('[data-address]').addEventListener('input', () => render());

        // ---- the caller: look up by mobile; a known caller collapses to a card with "edit" ----
        const showSearch = (on) => {
            $('[data-caller-search]').classList.toggle('hidden', !on);
            $('[data-customer-fields]').classList.toggle('hidden', !on);
        };
        function callerCard(c) {
            const last = c.orders[0];
            const chips = [
                c.orders_count ? T.ordersCount.replace('__N__', c.orders_count) : T.firstOrder,
                last ? T.lastOrder.replace('__W__', last.date).replace('__T__', last.total + ' ' + D.currency) : '',
                c.tier ? '⭐ ' + c.tier : '',
                ...(c.loyalty || []).map((l) => '🎟 ' + l.title + ' · ' + T.stamps.replace('__N__', l.stamps).replace('__O__', l.of) + (l.rewards ? ' · ' + T.rewards.replace('__N__', l.rewards) : '')),
                c.balance > 0 ? '💳 ' + T.balance.replace('__A__', fmt(c.balance)) : '',
            ].filter(Boolean);
            const phones = [c.phone, $('[data-phone2]').value.trim()].filter(Boolean);
            return `<div class="rounded-2xl border border-navy-100 bg-white p-3 shadow-sm" data-caller-card>
                <div class="flex items-start gap-3">
                    <div class="grid size-11 shrink-0 place-items-center rounded-full bg-navy-800 text-lg font-extrabold text-white" aria-hidden="true">${esc((c.name || '#').trim().charAt(0))}</div>
                    <div class="min-w-0 flex-1">
                        <div class="truncate text-base font-extrabold">${esc(c.name || T.noName)}</div>
                        <div class="flex flex-wrap gap-x-3 text-sm text-navy-500">${phones.map((x) => `<span dir="ltr">${esc(x)}</span>`).join('')}</div>
                    </div>
                    ${c.whatsapp ? `<a href="${esc(c.whatsapp)}" target="eghub-whatsapp" rel="noopener" class="btn-ghost min-h-11 shrink-0 px-3 text-sm text-emerald-700" data-caller-whatsapp>WhatsApp</a>` : ''}
                    <button type="button" class="btn-ghost min-h-11 shrink-0 px-3 text-sm" data-caller-edit>${esc(T.edit)}</button>
                </div>
                <div class="mt-2 flex flex-wrap gap-1.5">${chips.map((x) => `<span class="rounded-full bg-navy-50 px-2.5 py-1 text-xs font-semibold text-navy-700">${esc(x)}</span>`).join('')}</div>
                ${c.notes ? `<div class="mt-2 rounded-xl bg-brand-50 px-3 py-2 text-sm font-semibold text-brand-700">⚠ ${esc(c.notes)}</div>` : ''}
                ${c.orders.length ? `<details class="mt-1 text-xs"><summary class="flex min-h-11 cursor-pointer items-center font-semibold text-navy-600">${esc(T.previousOrders)}</summary>
                    <ul class="space-y-1 text-navy-600">${c.orders.map((o) => `<li>#${o.number} · ${esc(o.date)} · ${esc(o.type)} · ${esc(o.total)} · ${esc(o.status)}</li>`).join('')}</ul></details>` : ''}
            </div>`;
        }
        $('[data-caller]').addEventListener('click', (e) => {
            if (!e.target.closest('[data-caller-edit]')) return;
            showSearch(true);
            e.target.closest('[data-caller-edit]').remove();
            $('[data-customer-name]').focus();
        });
        async function lookup() {
            const phone = $('[data-customer-phone]').value.trim();
            if (!phone) return;
            const box = $('[data-caller]');
            box.classList.remove('hidden');
            try {
                const res = await fetch(D.urls.lookup + '?phone=' + encodeURIComponent(phone), { headers: { Accept: 'application/json' } });
                const c = await res.json();
                if (!res.ok) throw new Error(c.message || res.status);
                $('[data-customer-phone]').value = c.phone;
                if (!c.found) {
                    saved = [];
                    renderAddresses();
                    box.innerHTML = `<p class="rounded-xl bg-emerald-50 px-3 py-2 text-sm font-bold text-emerald-800">${esc(T.newCaller)}</p>`;
                    showSearch(true);
                    $('[data-customer-name]').focus();
                    render();
                    return;
                }
                $('[data-customer-name]').value = c.name || '';
                $('[data-phone2]').value = c.phone_2 || '';
                box.innerHTML = callerCard(c);
                showSearch(false);
                // addresses in zones this branch still serves; by distance every address (priced when it has its pin)
                saved = DIST ? c.addresses.filter((a) => a.text && !a.outside) : c.addresses.filter((a) => zones[a.zone_id]);
                renderAddresses();
                if (saved[0] && state.type === 'delivery') pick(saved[0]); else render();
                goStep('delivery');
            } catch (err) {
                box.innerHTML = `<p class="rounded-xl bg-red-50 px-3 py-2 text-sm font-bold text-red-700">${esc(err.message)}</p>`;
            }
        }
        ccPoint = () => point;
        ccLookup = lookup;
        // the agent's channel (phone call / WhatsApp) stays picked for the next order on this computer
        try {
            const kept = localStorage.getItem('eghub-cc-channel');
            const radio = kept && document.querySelector(`[data-cc-channel][value="${kept}"]`);
            if (radio) radio.checked = true;
        } catch {}
        document.querySelectorAll('[data-cc-channel]').forEach((r) => r.addEventListener('change', () => { try { localStorage.setItem('eghub-cc-channel', r.value); } catch {} }));
        resetPoint = () => setPoint(null, false);
        $('[data-lookup]').addEventListener('click', lookup);
        $('[data-customer-phone]').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); lookup(); } });
        $('[data-customer-name]').addEventListener('input', () => render());

        // ---- steps on narrower screens (customer → delivery → order); both zones show side by side from 1280px ----
        let step = 'customer';
        goStep = (s, focus = false) => {
            step = s;
            panel.dataset.ccStep = s;
            $$('[data-cc-tab]').forEach((b) => {
                const on = b.dataset.ccTab === s;
                b.setAttribute('aria-selected', on ? 'true' : 'false');
                b.classList.toggle('bg-white', on);
                b.classList.toggle('text-navy-900', on);
                b.classList.toggle('shadow-sm', on);
                b.classList.toggle('text-navy-600', !on);
            });
            $('[data-cc-setup]').classList.toggle('max-xl:hidden', s === 'order');
            $('[data-cc-order]').classList.toggle('max-xl:hidden', s !== 'order');
            $('[data-cc-pane="customer"]').classList.toggle('max-xl:hidden', s !== 'customer');
            $('[data-cc-pane="delivery"]').classList.toggle('max-xl:hidden', s !== 'delivery');
            $('[data-cc-footer-summary]').classList.toggle('hidden', s === 'order');
            if (focus && s === 'customer') $('[data-customer-phone]').focus();
            // the map was laid out while its pane was hidden
            if (DIST && s === 'delivery') setTimeout(() => { map?.invalidateSize(); if (point) map?.setView(point, 16); else fitDist(); }, 0);
        };
        $$('[data-cc-tab]').forEach((b) => b.addEventListener('click', () => goStep(b.dataset.ccTab)));
        $$('[data-cc-next]').forEach((b) => b.addEventListener('click', () => goStep(b.dataset.ccNext)));
        $$('[data-cc-goto]').forEach((b) => b.addEventListener('click', () => goStep(b.dataset.ccGoto)));

        renderCc = (t) => {
            const delivery = state.type === 'delivery';
            $('[data-pickup-note]').classList.toggle('hidden', delivery);
            // the chosen zone: fee, minimum and time inline, and how far below the minimum the order is
            const z = delivery ? t.zone : null;
            $('[data-zone-facts]').classList.toggle('hidden', !delivery);
            const outside = DIST && !z && !!point;
            $('[data-zone-facts]').classList.toggle('ring-red-300', outside);
            $('[data-zone-facts]').innerHTML = z
                ? `<b class="text-navy-900">${esc(z.name)}</b><span>${esc(facts(z))}</span>`
                : outside ? `<b class="text-red-700">⛔ ${esc(T.outsideArea)}</b>`
                    : `<span class="text-navy-500">${esc(DIST ? (D.pricing.ready ? T.pickPlace : T.distanceNotReady) : T.pickArea)}</span>`;
            const left = z && z.min > 0 ? z.min - (t.subtotal - t.discount) : 0;
            ['[data-min-warning]', '[data-min-warning-footer]'].forEach((sel) => {
                const warn = $(sel);
                warn.textContent = left > 0 ? '⚠ ' + T.belowMin.replace('__M__', fmt(z.min)).replace('__S__', fmt(left)) : '';
                warn.classList.toggle('hidden', !(left > 0));
            });
            // one line that says who and where, above the order lines (and in the footer on the other steps)
            const name = $('[data-customer-name]').value.trim();
            const phone = $('[data-customer-phone]').value.trim();
            const who = name || phone ? `👤 <b>${esc(name || phone)}</b>${name && phone ? ` <span class="text-navy-500" dir="ltr">${esc(phone)}</span>` : ''}` : `<span class="text-amber-700">👤 ${esc(T.noCustomer)}</span>`;
            const where = !delivery ? `🛍 <b>${esc(T.pickup)}</b>${D.branchName ? ' · ' + esc(D.branchName) : ''}`
                : z ? `<span class="truncate">🛵 <b>${esc(T.delivery)}</b> · ${esc(z.name)}</span><span class="shrink-0 font-bold">· ${esc(fmt(z.fee))}</span>`
                    : `<span class="font-bold text-amber-700">🛵 ${esc(T.delivery)} · ${esc(outside ? T.outsideShort : DIST ? T.noPlace : T.noArea)}</span>`;
            $$('[data-cc-summary]').forEach((el) => { el.innerHTML = `<div class="truncate">${who}</div><div class="flex min-w-0 gap-1 overflow-hidden whitespace-nowrap"><span class="flex min-w-0 gap-1">${where}</span></div>`; });
            const count = state.lines.reduce((n, l) => n + l.qty, 0);
            $$('[data-cc-count]').forEach((el) => { el.textContent = count; });
            $('[data-send-total]').textContent = fmt(t.total);
            // the step badges turn into a check once the step has what the order needs
            const done = { customer: !!phone, delivery: !delivery || (!!z && !!$('[data-address]').value.trim()), order: count > 0 };
            $$('[data-cc-tab]').forEach((b, i) => {
                const num = $('[data-cc-tab-num]', b);
                num.textContent = done[b.dataset.ccTab] ? '✓' : ['١', '٢', '٣'][i];
                num.classList.toggle('bg-emerald-600', done[b.dataset.ccTab]);
                num.classList.toggle('text-white', done[b.dataset.ccTab]);
                num.classList.toggle('bg-white', !done[b.dataset.ccTab]);
                num.classList.toggle('ring-1', !done[b.dataset.ccTab]);
            });
            renderAddresses();
        };
        resetCc = () => {
            saved = [];
            $('[data-caller]').classList.add('hidden');
            $('[data-caller]').innerHTML = '';
            showSearch(true);
            if ($('[data-address-more]')) $('[data-address-more]').open = false;
            if (DIST) {
                dist.parts = null;
                dist.autoText = '';
                if (qBox) qBox.value = '';
                if (ringSel) ringSel.value = '';
                showResults('');
                fitDist();
            } else {
                $('[data-cc-map]').classList.add('hidden');
            }
            syncPickers();
            goStep('customer');
        };
        goStep('customer');
    }

    // ---- POS: the customer's mobile (required by the restaurant): the name of a known customer, or "new" ----
    if (!CC && $('[data-customer-box]')) {
        const info = $('[data-customer-info]');
        const show = (text, tone) => {
            info.textContent = text || '';
            info.classList.toggle('hidden', !text);
            info.classList.toggle('bg-emerald-50', tone === 'ok');
            info.classList.toggle('text-emerald-800', tone === 'ok');
            info.classList.toggle('bg-navy-50', tone === 'new');
            info.classList.toggle('text-navy-700', tone === 'new');
            info.classList.toggle('bg-red-50', tone === 'error');
            info.classList.toggle('text-red-700', tone === 'error');
        };
        let asked = '';
        async function findCustomer() {
            const phone = phoneValue();
            if (!phone || phone === asked || (off && !off.online)) return;
            asked = phone;
            try {
                const c = await getJson(D.urls.customer + '?phone=' + encodeURIComponent(phone));
                $('[data-customer-phone]').value = asked = c.phone;
                if (c.found) {
                    show('👤 ' + (c.name || T.noName), 'ok');
                    if (c.name && !$('[data-customer-name]').value.trim()) $('[data-customer-name]').value = c.name;
                } else {
                    show(T.newCaller, 'new');
                    $('[data-customer-name]').focus();
                }
            } catch (e) {
                asked = '';
                show(e.message, 'error');
            }
        }
        $('[data-customer-lookup]').addEventListener('click', findCustomer);
        $('[data-customer-phone]').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); findCustomer(); } });
        $('[data-customer-phone]').addEventListener('change', findCustomer);
        $('[data-customer-phone]').addEventListener('input', () => { if (phoneValue() !== asked) show(''); });
        customerReset = () => { asked = ''; show(''); };
    }

    // ---- POS ⇄ call center: the order on screen goes along (delivery is taken on the call-center screen) ----
    const HANDOFF = 'eghub-pos-handoff';
    function handOff(url) {
        try {
            sessionStorage.setItem(HANDOFF, JSON.stringify({
                at: Date.now(), lines: state.lines, notes: $('[data-notes]').value.trim(),
                customer_name: $('[data-customer-name]').value.trim(), customer_phone: phoneValue(),
            }));
        } catch {}
        location.href = url;
    }
    $('[data-to-delivery]')?.addEventListener('click', () => handOff(D.urls.delivery));
    $('[data-to-cashier]')?.addEventListener('click', (e) => { e.preventDefault(); handOff(e.currentTarget.href); });
    function takeHandOff() {
        let cart = null;
        try {
            cart = JSON.parse(sessionStorage.getItem(HANDOFF) || 'null');
            sessionStorage.removeItem(HANDOFF);
        } catch {}
        if (!cart || Date.now() - cart.at > 30 * 60000) return;
        state.lines = (cart.lines || []).filter((l) => items[l.item_id]).map((l) => ({ item_id: l.item_id, qty: l.qty, option_ids: l.option_ids || [], notes: l.notes || '' }));
        $('[data-notes]').value = cart.notes || '';
        $('[data-customer-name]').value = cart.customer_name || '';
        $('[data-customer-phone]').value = cart.customer_phone || '';
        if (cart.customer_phone) {
            if (CC) ccLookup(); else $('[data-customer-lookup]')?.click();
        }
    }

    // ---- send / pay ----
    const doneDialog = $('[data-done-dialog]');
    // ---- the receipt's link on WhatsApp (wa.me: the guest's mobile when known, else pick the chat) ----
    let lastShare = null;
    function shareReceipt(o) {
        const text = T.shareText.replace('__R__', o.ref).replace('__U__', o.share);
        const digits = String(o.phone || '').replace(/\D/g, '');
        const intl = digits ? (digits.startsWith('20') ? digits : '20' + digits.replace(/^0/, '')) : '';
        window.open('https://wa.me/' + intl + '?text=' + encodeURIComponent(text), '_blank', 'noopener');
    }
    $('[data-share-wa]')?.addEventListener('click', () => { if (lastShare) shareReceipt(lastShare); });

    // At the POS the "done" window closes by itself after a few seconds, so the next order starts without a tap; a touch
    // or a key inside it keeps it open (printing and WhatsApp stay in "Orders & refunds"). The call center keeps it
    // open: the agent reads the number to the caller.
    const doneNew = $('[data-done-new]');
    const doneNewLabel = doneNew?.textContent.trim() || '';
    let doneTimer = null;
    function stopDoneTimer() {
        clearInterval(doneTimer);
        doneTimer = null;
        if (doneNew) doneNew.textContent = doneNewLabel;
    }
    function openDone(seconds = 6) {
        stopDoneTimer();
        doneDialog.showModal();
        if (CC || !doneNew) return;
        let left = seconds;
        doneNew.textContent = `${doneNewLabel} (${left})`;
        doneTimer = setInterval(() => {
            left--;
            if (left <= 0) return doneDialog.close();
            doneNew.textContent = `${doneNewLabel} (${left})`;
        }, 1000);
    }
    doneDialog.addEventListener('close', stopDoneTimer);
    ['pointerdown', 'keydown'].forEach((type) => doneDialog.addEventListener(type, stopDoneTimer));

    function done(order, status) {
        lastOrderId = order.id;
        lastOffline = null;
        lastShare = order.receipt_url ? { ref: '#' + order.number, share: order.receipt_url, phone: order.phone || '' } : null;
        $('[data-share-wa]')?.classList.toggle('hidden', !lastShare);
        $('[data-done-number]').textContent = '#' + order.number;
        $('[data-done-status]').textContent = status;
        reset();
        refreshOpen();
        const receiptPrints = !!printer && printer.receiptAuto && (status === T.paid || !!order.paid);
        openDone(receiptPrints ? 3 : 6);
        if (printer) {
            // the cashier app prints by itself: the receipt once paid (setting), the kitchen tickets of the new order
            if (receiptPrints) printer.printOrder(order.id, ['receipt']);
            printer.poll();
        }
        browserKitchen?.poll();
    }
    // data-print: customer (the receipt), kitchen (the ticket) or both in one go
    $$('[data-print]').forEach((b) => b.addEventListener('click', () => {
        const copy = b.dataset.print;
        if (lastOffline) return printLocalReceipt(lastOffline, D.receiptHeader, T, copy === 'both' ? 'both' : copy === 'kitchen');
        if (printer && lastOrderId) {
            const mine = printer.printers().map((p) => p.role);
            const roles = copy === 'customer' ? ['receipt'] : copy === 'kitchen' ? printer.kitchenRoles()
                : ['receipt', ...printer.kitchenRoles()].filter((r) => !mine.length || mine.includes(r)); // both: the printers this device has
            return printer.printOrder(lastOrderId, roles, { reprint: true });
        }
        if (lastOrderId) window.open(D.urls.receipt.replace('__ID__', lastOrderId) + (copy === 'customer' ? '' : '?copy=' + copy), '_blank', 'width=420,height=700');
    }));

    // no "send" button when the waiter takes the money first (D.payFirst): the order goes with its payment
    $('[data-send]')?.addEventListener('click', (e) => submitOnce([e.currentTarget], async () => {
        if (!canSubmit()) return;
        if (off && !off.online) return alert(T.offSend);
        try { done(await api(D.urls.order, payload(null)), CC ? T.placed : T.sent); } catch (err) { alert(err.message); }
    }));

    const payDialog = $('[data-pay-dialog]');
    let payTarget = null; // null = current ticket, else {id,total} of an open order
    let method = 'cash';
    // corporate vouchers on this payment: [{id, code, serial, company, balance, mode, expiresSort, approval}], and the
    // guest's mobile when they were found by it (linked vouchers go with the mobile, never with the paper code)
    let corp = { vouchers: [], phone: null };
    const payTotal = () => (payTarget ? payTarget.total : totals().total);
    // earliest expiry first, until the order is covered (same rule as the server); single-use vouchers lose the rest
    const corpPlan = () => planVouchers(corp.vouchers, payTotal());
    const payDue = () => (corp.vouchers.length ? corpPlan().rest : payTotal());
    function renderQuick() {
        const total = payDue();
        const round = (n) => Math.ceil(total / n) * n;
        $('[data-quick]').innerHTML = [...new Set([Math.ceil(total), round(50), round(100), round(200)])]
            .map((v) => `<button type="button" class="btn-ghost min-h-9 px-3" data-quick-v="${v}">${v}</button>`).join('');
    }
    let corpReset = () => {};
    function openPay(target) {
        payTarget = target;
        const total = target ? target.total : totals().total;
        $('[data-pay-total]').textContent = fmt(total);
        $('[data-tendered]').value = '';
        $('[data-change]').textContent = '';
        $('[data-pay-error]').classList.add('hidden');
        if ($('[data-credit-phone]')) {
            $('[data-credit-phone]').value = target ? '' : $('[data-customer-phone]').value.trim();
            $('[data-credit-info]').textContent = T.enterPhone;
        }
        corpReset();
        split = null;
        renderSplit();
        renderQuick();
        setMethod('cash');
        payDialog.showModal();
    }
    function setMethod(m) {
        method = m;
        $$('[data-method]').forEach((b) => {
            b.classList.toggle('ring-2', b.dataset.method === m);
            b.classList.toggle('ring-brand-500', b.dataset.method === m);
        });
        $('[data-cash-box]').classList.toggle('hidden', m !== 'cash' && !(split || []).some((p) => p.method === 'cash'));
        if (split) renderSplit();
        $('[data-credit-box]')?.classList.toggle('hidden', m !== 'credit');
        if (m === 'credit') $('[data-credit-phone]').value ? creditLookup() : $('[data-credit-phone]').focus();
        showWalletFee();
    }

    // ---- paying from the guest's prepaid balance: show it before confirming ----
    async function creditLookup() {
        const phone = $('[data-credit-phone]').value.trim();
        const info = $('[data-credit-info]');
        if (!phone) { info.textContent = T.enterPhone; return; }
        try {
            const c = await getJson(D.urls.walletLookup + '?phone=' + encodeURIComponent(phone));
            $('[data-credit-phone]').value = c.phone;
            const total = payTarget ? payTarget.total : totals().total;
            info.innerHTML = !c.found ? `<span class="text-red-600">${esc(T.noWallet)}</span>`
                : `${esc(c.name || c.phone)} · ${esc(T.balance.replace('__A__', fmt(c.balance)))}`
                    + (c.balance + 0.001 < total ? `<div class="mt-1 text-red-600">${esc(T.notEnough.replace('__A__', fmt(c.balance)))}</div>` : '');
        } catch (e) {
            info.innerHTML = `<span class="text-red-600">${esc(e.message)}</span>`;
        }
    }
    $('[data-credit-lookup]')?.addEventListener('click', creditLookup);
    $('[data-credit-phone]')?.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); creditLookup(); } });
    $$('[data-method]').forEach((b) => b.addEventListener('click', () => setMethod(b.dataset.method)));
    // ---- split payment: several methods for one order (cash + card + InstaPay …); what is left goes on the chosen method ----
    let split = null; // null = one method; else [{method, amount}]
    const splitSum = () => Math.round((split || []).reduce((s, p) => s + p.amount, 0) * 100) / 100;
    const splitRest = () => Math.max(0, Math.round((payDue() - splitSum()) * 100) / 100);
    // the cash the guest hands over covers the cash parts (and the rest, when it goes on cash)
    const cashDue = () => (split ? split.filter((p) => p.method === 'cash').reduce((s, p) => s + p.amount, 0) + (method === 'cash' ? splitRest() : 0) : payDue());
    // ---- the mobile wallet's fee (D.walletFee %) goes on top of what the wallet pays; the server adds the same ----
    const walletFeeOf = (amount) => (D.walletFee > 0 && amount > 0.004 ? Math.round(amount * D.walletFee) / 100 : 0);
    const walletPaid = () => (split ? split.filter((p) => p.method === 'wallet').reduce((s, p) => s + p.amount, 0) + (method === 'wallet' ? splitRest() : 0) : method === 'wallet' ? payDue() : 0);
    function showWalletFee() {
        const box = $('[data-wallet-fee]');
        const fee = walletFeeOf(walletPaid());
        box.classList.toggle('hidden', !fee);
        box.textContent = fee ? T.walletFeeDue.replace('__F__', fmt(fee)).replace('__T__', fmt(payDue() + fee)) : '';
    }
    function renderSplit() {
        const box = $('[data-split-box]');
        if (!box) return;
        box.classList.toggle('hidden', !split);
        $('[data-split-toggle]').setAttribute('aria-pressed', split ? 'true' : 'false');
        $('[data-split-toggle]').classList.toggle('ring-2', !!split);
        $('[data-method="credit"]')?.classList.toggle('hidden', !!split);
        showWalletFee();
        if (!split) return;
        $('[data-split-list]').innerHTML = split.map((p, i) => `<li class="flex items-center justify-between gap-2 py-1.5">
            <span class="font-semibold">${esc(T.methods[p.method] || p.method)}</span>
            <span class="flex items-center gap-1"><b>${fmt(p.amount)}</b><button type="button" class="grid size-11 place-items-center rounded-lg text-red-600 hover:bg-red-50" data-split-remove="${i}" aria-label="${esc(T.remove)}">×</button></span></li>`).join('');
        const rest = splitRest();
        $('[data-split-rest]').textContent = rest > 0.004 ? T.splitRest.replace('__A__', fmt(rest)).replace('__M__', T.methods[method] || method) : T.splitDone;
        $('[data-split-amount]').placeholder = rest > 0 ? String(rest) : '';
        showChange();
    }
    $('[data-split-toggle]')?.addEventListener('click', () => {
        split = split ? null : [];
        if (split && method === 'credit') setMethod('cash');
        renderSplit();
        if (split) $('[data-split-amount]').focus();
    });
    function addSplitPart() {
        const rest = splitRest();
        const amount = Math.round(Math.min(rest, Number($('[data-split-amount]').value || rest)) * 100) / 100;
        if (!(amount > 0) || !T.methods[method]) return;
        split.push({ method, amount });
        $('[data-split-amount]').value = '';
        renderSplit();
    }
    $('[data-split-add]')?.addEventListener('click', addSplitPart);
    $('[data-split-amount]')?.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); addSplitPart(); } });
    $('[data-split-list]')?.addEventListener('click', (e) => {
        const b = e.target.closest('[data-split-remove]');
        if (b) { split.splice(Number(b.dataset.splitRemove), 1); renderSplit(); }
    });
    /** the parts to send (null = one method): the rest goes on the chosen method; cash keeps what was handed over */
    function splitParts() {
        if (!split || !split.length) return null;
        const parts = split.map((p) => ({ ...p }));
        const rest = splitRest();
        if (rest > 0.004) parts.push({ method, amount: rest });
        const tendered = $('[data-tendered]').value;
        const cash = parts.find((p) => p.method === 'cash');
        if (cash && tendered !== '') cash.tendered = Math.max(0, Number(tendered) - parts.filter((p) => p.method === 'cash' && p !== cash).reduce((s, p) => s + p.amount, 0));
        return parts;
    }

    function showChange() {
        const total = cashDue();
        const diff = Number($('[data-tendered]').value || 0) - total;
        $('[data-change]').textContent = $('[data-tendered]').value === '' ? '' : diff >= 0 ? T.change.replace('__A__', fmt(diff)) : T.short.replace('__A__', fmt(-diff));
        $('[data-change]').className = 'text-lg font-bold ' + (diff >= 0 ? 'text-emerald-700' : 'text-red-600');
    }
    $('[data-tendered]').addEventListener('input', showChange);
    $('[data-quick]').addEventListener('click', (e) => {
        const b = e.target.closest('[data-quick-v]');
        if (b) { $('[data-tendered]').value = b.dataset.quickV; showChange(); }
    });
    $('[data-pay]')?.addEventListener('click', () => { if (canSubmit()) openPay(null); });
    $('[data-pay-confirm]').addEventListener('click', (e) => submitOnce([e.currentTarget], () => confirmPay()));
    // the exact amount in cash, in one tap (F3): no payment window; change, card, wallet and vouchers stay behind "Pay"
    $('[data-pay-cash]')?.addEventListener('click', (e) => submitOnce([e.currentTarget], async () => {
        if (!canSubmit()) return;
        const saleUuid = ticketUuid;
        const fail = (text) => alert(text);
        $('[data-tendered]').value = ''; // an amount left in the payment window is not this sale's
        if (off && !off.online) return sellOffline('cash', false, saleUuid, fail);
        try {
            done(await api(D.urls.order, payload('cash', saleUuid)), T.paid);
        } catch (err) {
            // the connection dropped on the way: keep it offline under the same id (the server saves it once)
            if (err instanceof NetworkError && off) return sellOffline('cash', false, saleUuid, fail);
            fail(err.message);
        }
    }));
    async function confirmPay() {
        const err = $('[data-pay-error]');
        err.classList.add('hidden');
        const creditPhone = method === 'credit' ? $('[data-credit-phone]').value.trim() : '';
        if (method === 'credit' && !creditPhone) { err.textContent = T.enterPhone; err.classList.remove('hidden'); return; }
        // corporate vouchers pay first; the method chosen pays the rest (or "corporate" when they cover it all)
        const vouchers = corp.vouchers.map((v) => (v.code ? { code: v.code, approval: v.approval || null } : { id: v.id, approval: v.approval || null }));
        const extra = vouchers.length ? { vouchers, voucher_phone: corp.phone } : {};
        const parts = vouchers.length && corpPlan().rest <= 0.004 ? null : splitParts();
        if (parts && parts.some((p) => !T.methods[p.method])) { err.textContent = T.splitMethods; err.classList.remove('hidden'); return; }
        const single = parts ? [...new Set(parts.map((p) => p.method))] : [];
        const payMethod = vouchers.length && corpPlan().rest <= 0.004 ? 'corporate' : parts ? (single.length > 1 ? 'split' : single[0]) : method;
        if (parts) extra.payments = parts;
        if (vouchers.length && payMethod === 'credit') { err.textContent = T.corpNoCredit; err.classList.remove('hidden'); return; }
        const saleUuid = ticketUuid;
        const fail = (text) => { err.textContent = text; err.classList.remove('hidden'); };
        // no internet: the sale is kept on this device and synced later (cash, card, InstaPay, mobile wallet only)
        if (off && !off.online && !payTarget) return sellOffline(payMethod, vouchers.length > 0, saleUuid, fail, parts);
        try {
            if (payTarget) {
                const r = await api(D.urls.pay.replace('__ID__', payTarget.id), { method: payMethod, phone: creditPhone || null, ...extra });
                payDialog.close();
                $('[data-open-dialog]').close();
                done({ id: payTarget.id, number: payTarget.number, receipt_url: r.receipt_url, phone: r.phone }, T.paid);
            } else {
                if (creditPhone) $('[data-customer-phone]').value = creditPhone;
                const order = await api(D.urls.order, { ...payload(payMethod, saleUuid), ...extra });
                payDialog.close();
                done(order, T.paid);
            }
        } catch (e) {
            // the connection dropped on the way: keep it offline under the same id (the server saves it once)
            if (e instanceof NetworkError && off && !payTarget) return sellOffline(payMethod, vouchers.length > 0, saleUuid, fail, parts);
            fail(e.message);
        }
    }

    // ---- a sale made offline: priced from the catalog kept on the device, numbered OFF-{terminal}-{n} ----
    const r2 = (n) => Math.round(n * 100) / 100;
    async function sellOffline(payMethod, withVouchers, clientUuid, fail, parts = null) {
        if (withVouchers || payMethod === 'corporate') return fail(T.offNoVouchers);
        if (payMethod === 'credit') return fail(T.offNoCredit);
        if (!(parts ? parts.every((p) => D.offlineMethods.includes(p.method)) : D.offlineMethods.includes(payMethod))) return fail(T.offMethods);
        if (state.coupon) return fail(T.offNoCoupon);
        const blocked = off.blockReason(D.shift);
        if (blocked) return fail(T['offBlock_' + blocked] || T.noInternet);
        const all = D.items.flatMap((i) => i.groups.flatMap((g) => g.options.map((o) => ({ ...o, group: g.name }))));
        const lines = state.lines.map((l) => {
            const item = items[l.item_id];
            return {
                item_id: item.id, qty: l.qty, name: item.name, unit_price: r2(unit(l)), option_ids: l.option_ids, notes: l.notes || null,
                options: l.option_ids.map((id) => all.find((o) => o.id === id)).filter(Boolean).map((o) => ({ id: o.id, group: o.group, name: o.name, price: o.price })),
            };
        });
        const subtotal = r2(lines.reduce((sum, l) => sum + r2(l.unit_price * l.qty), 0));
        const discount = r2(Math.min(subtotal, totals().staff));
        const due = charges(subtotal - discount, state.type === 'dine_in', D);
        const service = r2(due.service);
        const tax = r2((subtotal - discount + service) * D.tax / 100); // on the rounded service, as the server re-checks it
        const total = r2(subtotal - discount + service + tax);
        const tendered = payMethod === 'cash' && $('[data-tendered]').value !== '' ? Number($('[data-tendered]').value) : null;
        const now = new Date().toISOString();
        const sale = {
            client_uuid: clientUuid, offline_ref: off.nextRef(), created_offline_at: now, offline_since: off.offlineSince() || now,
            shift_id: D.shift.id, type: state.type, table_id: state.type === 'dine_in' ? Number(state.table) || null : null, items: lines,
            customer_name: $('[data-customer-name]').value.trim(), customer_phone: $('[data-customer-phone]').value.trim(), notes: $('[data-notes]').value.trim(),
            discount, subtotal, service, tax, total, method: payMethod, tendered,
        };
        if (parts) {
            // the parts were taken from the displayed total: the last one absorbs any rounding difference
            const diff = Math.round((total - parts.reduce((s, p) => s + p.amount, 0)) * 100) / 100;
            parts[parts.length - 1].amount = Math.round((parts[parts.length - 1].amount + diff) * 100) / 100;
            sale.payments = parts;
        }
        // the mobile wallet's fee, on top of the total and on the wallet's part (the server checks it against its setting)
        const fee = walletFeeOf(parts ? parts.filter((p) => p.method === 'wallet').reduce((s, p) => s + p.amount, 0) : payMethod === 'wallet' ? total : 0);
        if (fee) {
            sale.payment_fee = fee;
            sale.total = r2(total + fee);
            const part = parts?.find((p) => p.method === 'wallet');
            if (part) part.amount = r2(part.amount + fee);
        }
        try {
            await off.queue({ client_uuid: clientUuid, offline_ref: sale.offline_ref, created_offline_at: now, total: sale.total, payload: sale });
        } catch {
            return fail(T.offSaveFailed);
        }
        payDialog.close();
        lastOrderId = null;
        lastOffline = { payload: sale };
        lastShare = null;
        $('[data-share-wa]')?.classList.add('hidden');
        $('[data-done-number]').textContent = sale.offline_ref;
        $('[data-done-status]').textContent = T.savedOffline;
        reset();
        openDone();
    }

    // ---- corporate vouchers: scan / type the code or the guest's mobile, refusals with their reason, exceptions ----
    if (D.corporate) {
        const box = $('[data-corp-panel]');
        const errBox = $('[data-corp-error]');
        const showErr = (text) => { errBox.textContent = text || ''; errBox.classList.toggle('hidden', !text); };
        let found = []; // the last lookup
        let lookupPhone = null;
        corpReset = () => {
            corp = { vouchers: [], phone: null };
            found = [];
            lookupPhone = null;
            $('[data-corp-query]').value = '';
            $('[data-corp-results]').innerHTML = '';
            showErr('');
            box.classList.add('hidden');
            renderCorp();
        };
        $('[data-corp-toggle]').addEventListener('click', () => {
            box.classList.toggle('hidden');
            if (!box.classList.contains('hidden')) $('[data-corp-query]').focus();
        });

        function renderCorp() {
            const applied = $('[data-corp-applied]');
            const due = $('[data-pay-due]');
            if (!corp.vouchers.length) {
                applied.classList.add('hidden');
                due.classList.add('hidden');
                $('[data-corp-count]').textContent = '';
                $('[data-methods]').classList.remove('opacity-40');
                return;
            }
            const plan = corpPlan();
            applied.classList.remove('hidden');
            applied.innerHTML = plan.lines.map((l, i) => `
                <div class="flex items-start justify-between gap-2 py-1">
                    <div><b dir="ltr">${esc(l.serial)}</b> · ${esc(l.company)}${l.approval ? ` <span class="badge bg-amber-100 text-amber-800">${esc(T.corpException)}</span>` : ''}
                        ${l.used <= 0 ? `<div class="text-xs text-navy-500">${esc(T.corpNotNeeded)}</div>` : ''}
                        ${l.lost > 0 ? `<div class="text-xs font-semibold text-amber-700">⚠ ${esc(T.corpLost.replace('__A__', fmt(l.lost)))}</div>` : ''}</div>
                    <div class="flex items-center gap-1"><b>${l.used > 0 ? '−' + fmt(l.used) : ''}</b>
                        <button type="button" class="grid size-11 place-items-center rounded-lg text-red-600 hover:bg-red-50" data-corp-remove="${l.id}" aria-label="${esc(T.remove)}">×</button></div>
                </div>`).join('');
            $('[data-corp-count]').textContent = String(corp.vouchers.length);
            due.classList.remove('hidden');
            due.innerHTML = plan.rest > 0.004 ? esc(T.corpRest.replace('__A__', fmt(plan.rest))) : `<span class="text-emerald-700">${esc(T.corpCovered)}</span>`;
            $('[data-methods]').classList.toggle('opacity-40', plan.rest <= 0.004);
            renderQuick();
            showChange();
            showWalletFee();
        }
        $('[data-corp-applied]').addEventListener('click', (e) => {
            const b = e.target.closest('[data-corp-remove]');
            if (!b) return;
            corp.vouchers = corp.vouchers.filter((v) => String(v.id) !== b.dataset.corpRemove);
            if (!corp.vouchers.some((v) => !v.code)) corp.phone = null;
            renderCorp();
            renderFound();
        });

        function renderFound() {
            const inUse = new Set(corp.vouchers.map((v) => v.id));
            $('[data-corp-results]').innerHTML = found.map((v, i) => `
                <li class="rounded-xl border ${v.ok ? 'border-emerald-200 bg-emerald-50/40' : 'border-navy-100'} p-3" data-corp-voucher="${esc(v.serial)}">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                            <div class="font-bold"><span dir="ltr">${esc(v.serial)}</span> · ${esc(v.company)}</div>
                            <div class="text-sm">${esc(T.corpBalance.replace('__B__', fmt(v.balance)).replace('__V__', fmt(v.value)))} · ${esc(v.modeLabel)}</div>
                            <div class="text-xs text-navy-500">${esc(T.corpUntil.replace('__D__', v.expires))}${v.linked ? ' · 🔒 ' + esc(v.linked) : ''}${v.pending ? ' · ⏳ ' + esc(v.pending) : ''}</div>
                        </div>
                        <div class="flex flex-wrap gap-1">
                            ${v.ok && !inUse.has(v.id) ? `<button type="button" class="btn-primary min-h-11 px-4" data-corp-use="${i}">${esc(T.corpUse)}</button>` : ''}
                            ${inUse.has(v.id) ? `<span class="badge bg-emerald-100 text-emerald-800">✓ ${esc(T.corpAdded)}</span>` : ''}
                            ${v.expired && !inUse.has(v.id) ? `<button type="button" class="btn-ghost min-h-11 px-3 text-amber-800" data-corp-exception="${i}">${esc(T.corpAskException)}</button>` : ''}
                            ${v.pending && lookupPhone ? `<button type="button" class="btn-ghost min-h-11 px-3" data-corp-confirm="${i}">${esc(T.corpConfirmLink)}</button>` : ''}
                            ${v.code && !v.linked && v.ok ? `<button type="button" class="btn-ghost min-h-11 px-3" data-corp-link="${i}">${esc(T.corpLink)}</button>` : ''}
                        </div>
                    </div>
                    ${v.reason ? `<div class="mt-2 rounded-lg ${v.ok ? 'bg-emerald-50 text-emerald-800' : v.expired ? 'bg-amber-50 text-amber-800' : 'bg-red-50 text-red-700'} px-2 py-1 text-sm font-semibold" data-corp-reason>${esc(v.reason)}</div>` : ''}
                    ${v.ok && v.mode === 'single' && v.balance > payTotal() + 0.004 ? `<div class="mt-2 text-xs font-semibold text-amber-700">⚠ ${esc(T.corpSingleWarn.replace('__A__', fmt(v.balance - payTotal())))}</div>` : ''}
                </li>`).join('');
        }

        async function lookup(raw) {
            const query = (raw ?? $('[data-corp-query]').value).trim();
            showErr('');
            if (!query) return;
            try {
                const r = await api(D.urls.corporateCheck, { query, total: payTotal() });
                lookupPhone = r.by === 'phone' ? r.phone : null;
                found = r.vouchers.map((v) => (r.by === 'code' ? { ...v, code: v.code } : { ...v, code: null }));
                if (r.by === 'phone' && !found.length) showErr(T.corpNoneForPhone);
                renderFound();
                // a single good voucher scanned / typed goes straight onto the payment
                if (r.by === 'code' && found.length === 1 && found[0].ok) use(0);
                $('[data-corp-query]').value = '';
            } catch (e) {
                found = [];
                renderFound();
                showErr(e.message);
            }
        }
        function use(i, approval = null) {
            const v = found[i];
            if (!v || corp.vouchers.some((x) => x.id === v.id)) return;
            if (!v.code) {
                if (corp.phone && corp.phone !== lookupPhone) corp.vouchers = corp.vouchers.filter((x) => x.code);
                corp.phone = lookupPhone;
            }
            corp.vouchers.push({ id: v.id, code: v.code, serial: v.serial, company: v.company, balance: v.balance, mode: v.mode, expiresSort: v.expiresSort, approval });
            renderCorp();
            renderFound();
        }
        $('[data-corp-check]').addEventListener('click', () => lookup());
        $('[data-corp-query]').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); lookup(); } });
        $('[data-corp-results]').addEventListener('click', async (e) => {
            const useBtn = e.target.closest('[data-corp-use]');
            if (useBtn) return use(Number(useBtn.dataset.corpUse));
            const exc = e.target.closest('[data-corp-exception]');
            if (exc) return openException(Number(exc.dataset.corpException));
            const link = e.target.closest('[data-corp-link], [data-corp-confirm]');
            if (!link) return;
            const v = found[Number(link.dataset.corpLink ?? link.dataset.corpConfirm)];
            const phone = link.dataset.corpConfirm !== undefined ? lookupPhone : (prompt(T.corpLinkAsk, $('[data-customer-phone]').value.trim()) || '').trim();
            if (!phone) return;
            try {
                await api(D.urls.corporateLink, v.code ? { code: v.code, phone, total: payTotal() } : { id: v.id, phone, total: payTotal() });
                corp.vouchers = corp.vouchers.filter((x) => x.id !== v.id);
                await lookup(phone); // from now on it goes with the mobile
            } catch (err) {
                showErr(err.message);
            }
        });

        // camera scan where the browser can read QR codes (same as the loyalty counter); a USB scanner types into the field
        if (canScanQr()) {
            const scan = $('[data-corp-scan]');
            const video = $('[data-corp-video]');
            let stop = null;
            scan.classList.remove('hidden');
            scan.addEventListener('click', async () => {
                if (stop) { stop(); stop = null; return; }
                stop = await scanQr(video, (code) => { stop = null; lookup(code); }, () => { stop = null; showErr(T.corpNoCamera); });
            });
            payDialog.addEventListener('close', () => { stop?.(); stop = null; });
        }

        // ---- exception after expiry: a manager approves here (signed in) or with their PIN on this device ----
        const excDialog = $('[data-corp-exception-dialog]');
        let excIndex = null;
        function openException(i) {
            excIndex = i;
            const v = found[i];
            $('[data-exc-voucher]').textContent = `${v.serial} · ${v.company} · ${v.reason}`;
            $('[data-exc-reason]').value = '';
            if ($('[data-exc-pin]')) $('[data-exc-pin]').value = '';
            $('[data-exc-error]').classList.add('hidden');
            excDialog.showModal();
            $('[data-exc-reason]').focus();
        }
        $('[data-exc-confirm]').addEventListener('click', async (e) => {
            const v = found[excIndex];
            const err = $('[data-exc-error]');
            err.classList.add('hidden');
            const body = { reason: $('[data-exc-reason]').value.trim() };
            if (!D.corporateApprove) {
                body.approver_id = Number($('[data-exc-manager]')?.value) || null;
                body.pin = $('[data-exc-pin]')?.value || '';
            }
            const btn = e.currentTarget;
            btn.disabled = true;
            try {
                const r = await api(D.urls.corporateException.replace('__ID__', v.id), body);
                excDialog.close();
                found[excIndex] = { ...v, ok: true, expired: false, reason: T.corpApprovedBy.replace('__N__', r.approver) };
                use(excIndex, r.token);
            } catch (ex) {
                err.textContent = ex.message;
                err.classList.remove('hidden');
            } finally {
                btn.disabled = false;
            }
        });
    }

    // ---- wallet: top-up and gift cards (taken through the open shift, like a sale) ----
    if (D.walletManage) {
        const pick = (attr, value) => $$(`[${attr}]`).forEach((b) => {
            b.classList.toggle('ring-2', b.getAttribute(attr) === value);
            b.classList.toggle('ring-brand-500', b.getAttribute(attr) === value);
        });
        const show = (el, text) => { el.textContent = text; el.classList.toggle('hidden', !text); };

        const topup = $('[data-topup-dialog]');
        let topupMethod = 'cash';
        $('[data-topup-open]').addEventListener('click', () => {
            ['[data-topup-phone]', '[data-topup-name]', '[data-topup-amount]'].forEach((s) => ($(s).value = ''));
            ['[data-topup-info]', '[data-topup-error]', '[data-topup-done]'].forEach((s) => show($(s), ''));
            topupMethod = 'cash';
            pick('data-topup-method', 'cash');
            topup.showModal();
            $('[data-topup-phone]').focus();
        });
        async function topupLookup() {
            const phone = $('[data-topup-phone]').value.trim();
            if (!phone) return;
            try {
                const c = await getJson(D.urls.walletLookup + '?phone=' + encodeURIComponent(phone));
                $('[data-topup-phone]').value = c.phone;
                if (c.found && c.name) $('[data-topup-name]').value = c.name;
                show($('[data-topup-info]'), c.found ? `${c.name || c.phone} · ${T.balance.replace('__A__', fmt(c.balance))}` : T.newGuest);
            } catch (e) {
                show($('[data-topup-info]'), e.message);
            }
        }
        $('[data-topup-lookup]').addEventListener('click', topupLookup);
        $('[data-topup-phone]').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); topupLookup(); } });
        $$('[data-topup-quick]').forEach((b) => b.addEventListener('click', () => ($('[data-topup-amount]').value = b.dataset.topupQuick)));
        $$('[data-topup-method]').forEach((b) => b.addEventListener('click', () => { topupMethod = b.dataset.topupMethod; pick('data-topup-method', topupMethod); }));
        $('[data-topup-confirm]').addEventListener('click', async (e) => {
            const btn = e.currentTarget;
            show($('[data-topup-error]'), '');
            show($('[data-topup-done]'), '');
            if (!$('[data-topup-phone]').value.trim()) return show($('[data-topup-error]'), T.enterPhone);
            if (!(Number($('[data-topup-amount]').value) > 0)) return show($('[data-topup-error]'), T.enterAmount);
            btn.disabled = true;
            try {
                const r = await apiOnce(D.urls.topup, {
                    phone: $('[data-topup-phone]').value.trim(), name: $('[data-topup-name]').value.trim(),
                    amount: Number($('[data-topup-amount]').value), method: topupMethod,
                });
                $('[data-topup-amount]').value = '';
                const done = $('[data-topup-done]');
                done.innerHTML = `${esc(T.topupDone.replace('__A__', fmt(r.balance)))} · <a href="${esc(r.receipt)}" target="_blank" class="underline" data-slip>${esc(T.printSlip)}</a>`;
                done.classList.remove('hidden');
                show($('[data-topup-info]'), `${r.name || r.phone} · ${T.balance.replace('__A__', fmt(r.balance))}`);
            } catch (err) {
                show($('[data-topup-error]'), err.message);
            } finally {
                btn.disabled = false;
            }
        });

        const gift = $('[data-gift-dialog]');
        let giftMethod = 'cash';
        $('[data-gift-open]').addEventListener('click', () => {
            ['[data-gift-amount]', '[data-gift-phone]', '[data-gift-message]'].forEach((s) => ($(s).value = ''));
            show($('[data-gift-error]'), '');
            giftMethod = 'cash';
            pick('data-gift-method', 'cash');
            gift.showModal();
            $('[data-gift-amount]').focus();
        });
        $$('[data-gift-quick]').forEach((b) => b.addEventListener('click', () => ($('[data-gift-amount]').value = b.dataset.giftQuick)));
        $$('[data-gift-method]').forEach((b) => b.addEventListener('click', () => { giftMethod = b.dataset.giftMethod; pick('data-gift-method', giftMethod); }));
        $('[data-gift-confirm]').addEventListener('click', async (e) => {
            const btn = e.currentTarget;
            show($('[data-gift-error]'), '');
            if (!(Number($('[data-gift-amount]').value) > 0)) return show($('[data-gift-error]'), T.enterAmount);
            btn.disabled = true;
            const win = window.open('about:blank', '_blank', 'width=420,height=700'); // opened on the tap so it is not blocked
            try {
                const r = await apiOnce(D.urls.giftSell, {
                    amount: Number($('[data-gift-amount]').value), method: giftMethod,
                    recipient_phone: $('[data-gift-phone]').value.trim() || null, message: $('[data-gift-message]').value.trim() || null,
                });
                if (win) win.location = r.print; else window.open(r.print, '_blank');
                gift.close();
            } catch (err) {
                win?.close();
                show($('[data-gift-error]'), err.message);
            } finally {
                btn.disabled = false;
            }
        });
    }

    // ---- open (unpaid) orders ----
    async function refreshOpen() {
        try {
            const { orders } = await getJson(D.urls.open);
            $('[data-open-count]').textContent = orders.length;
            $('[data-open-list]').innerHTML = orders.length ? orders.map((o) => `
                <li class="flex items-center justify-between gap-3 py-3">
                    <div><b>#${o.number}</b> · ${esc(o.table ? T.table.replace('__N__', o.table) : T.takeaway)}
                        <div class="text-xs text-navy-500">${esc(o.status)} · ${esc(o.time)}</div></div>
                    <div class="flex items-center gap-2"><b>${fmt(o.total)}</b>
                        <button type="button" class="btn-primary min-h-9 px-3" data-pay-open='${JSON.stringify({ id: o.id, number: o.number, total: o.total })}'>${esc(T.pay)}</button></div>
                </li>`).join('') : `<li class="py-8 text-center text-navy-500">${esc(T.noOpen)}</li>`;
        } catch {}
    }
    $('[data-open-orders]').addEventListener('click', () => { refreshOpen(); $('[data-open-dialog]').showModal(); });
    $('[data-open-list]').addEventListener('click', (e) => {
        const b = e.target.closest('[data-pay-open]');
        if (b) openPay(JSON.parse(b.dataset.payOpen));
    });

    $('[data-customer-display]').addEventListener('click', () => {
        window.open(D.urls.display, 'eghub-display', 'width=900,height=600');
        setTimeout(render, 800);
    });

    // phones: the ticket is a sheet over the menu, opened from the bottom bar
    const ticket = $('[data-ticket]');
    const ticketBackdrop = $('[data-ticket-backdrop]');
    const setTicket = (open) => {
        ticket?.toggleAttribute('data-open', open);
        ticketBackdrop?.toggleAttribute('data-open', open);
        $('[data-ticket-open]')?.setAttribute('aria-expanded', open ? 'true' : 'false');
    };
    $('[data-ticket-open]')?.addEventListener('click', () => setTicket(true));
    $$('[data-ticket-close]').forEach((b) => b.addEventListener('click', () => setTicket(false)));
    ticketBackdrop?.addEventListener('click', () => setTicket(false));

    // ---- offline mode: status bar, terminal of this device, sync log ----
    if (off) {
        const net = $('[data-net]');
        const banner = $('[data-offline-banner]');
        const syncBtn = $('[data-sync-open]');
        const fmtTime = (iso) => new Date(iso).toLocaleTimeString('ar-EG', { hour: 'numeric', minute: '2-digit' });
        function renderNet() {
            const pending = off.pending().length;
            const refused = off.log.filter((e) => e.status === 'refused').length;
            net.textContent = off.online ? T.online : T.offline;
            net.className = 'badge min-h-9 px-3 ' + (off.online ? 'bg-emerald-100 text-emerald-800' : 'bg-red-600 text-white');
            net.dataset.state = off.online ? 'online' : 'offline';
            syncBtn.classList.toggle('hidden', !off.log.length && off.online);
            $('[data-sync-count]').textContent = off.syncing && pending ? T.syncing : refused ? T.refusedCount.replace('__N__', refused) : T.pendingCount.replace('__N__', pending);
            syncBtn.classList.toggle('bg-amber-100', pending > 0 && !refused);
            syncBtn.classList.toggle('bg-red-100', refused > 0);
            const blocked = off.online ? null : off.blockReason(D.shift);
            banner.classList.toggle('hidden', off.online);
            banner.textContent = off.online ? '' : blocked ? T['offBlock_' + blocked] : T.offlineBanner.replace('__H__', D.offlineHours);
            banner.classList.toggle('bg-red-50', !!blocked);
            banner.classList.toggle('text-red-800', !!blocked);
            // what cannot work without internet is switched off, with a short note in the payment window
            $$('[data-method="credit"], [data-corp-toggle], [data-coupon-apply], [data-topup-open], [data-gift-open], [data-send]').forEach((b) => { b.disabled = !off.online; });
            $('[data-pay-offline]')?.classList.toggle('hidden', off.online);
            const t = off.terminal();
            $('[data-terminal-label]').textContent = t ? `${t.code} · ${t.name}` : T.pickTerminal;
            $('[data-terminal-open]').classList.toggle('ring-2', !t && D.terminals.length > 0);
            if ($('[data-sync-dialog]').open) renderLog();
        }
        const statusLabel = (e) => ({ pending: T.stPending, synced: T.stSynced, refused: T.stRefused, resolved: T.stResolved })[e.status] || e.status;
        function renderLog() {
            $('[data-sync-list]').innerHTML = off.log.length ? off.log.map((e) => `
                <li class="py-3" data-sync-entry="${esc(e.offline_ref)}">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div><b dir="ltr">${esc(e.offline_ref)}</b>${e.number ? ` → <b>#${e.number}</b>` : ''} · ${fmt(e.total)} <span class="text-xs text-navy-500">${esc(fmtTime(e.created_offline_at))}</span></div>
                        <span class="badge ${e.status === 'synced' ? 'bg-emerald-100 text-emerald-800' : e.status === 'refused' ? 'bg-red-100 text-red-700' : e.status === 'resolved' ? 'bg-navy-100 text-navy-700' : 'bg-amber-100 text-amber-800'}">${esc(statusLabel(e))}</span>
                    </div>
                    ${e.number ? `<div class="text-xs text-navy-500">${esc(T.wasRef.replace('__N__', e.number).replace('__R__', e.offline_ref))}${e.review ? ' · ⚠ ' + esc(T.needsReview) : ''}</div>` : ''}
                    ${e.error && e.status !== 'synced' ? `<div class="mt-1 rounded-lg bg-red-50 px-2 py-1 text-sm font-semibold text-red-700">${esc(e.error)}</div>` : ''}
                    ${e.resolved_note ? `<div class="mt-1 text-xs text-navy-500">${esc(e.resolved_note)}</div>` : ''}
                    ${e.status === 'refused' ? `<div class="mt-2 flex gap-2"><button type="button" class="btn-ghost min-h-11 px-3" data-sync-retry="${esc(e.client_uuid)}">${esc(T.retry)}</button>
                        <button type="button" class="btn-ghost min-h-11 px-3" data-sync-resolve="${esc(e.client_uuid)}">${esc(T.markResolved)}</button></div>` : ''}
                </li>`).join('') : `<li class="py-8 text-center text-navy-500">${esc(T.noQueued)}</li>`;
        }
        syncBtn.addEventListener('click', () => { renderLog(); $('[data-sync-dialog]').showModal(); });
        $('[data-sync-now]').addEventListener('click', () => off.ping().then(() => off.sync()));
        $('[data-sync-list]').addEventListener('click', (e) => {
            const retry = e.target.closest('[data-sync-retry]');
            if (retry) return off.retry(retry.dataset.syncRetry);
            const res = e.target.closest('[data-sync-resolve]');
            if (res && confirm(T.resolveAsk)) off.resolve(res.dataset.syncResolve, prompt(T.resolveNote) || '');
        });

        // ---- this device's terminal ----
        const termDialog = $('[data-terminal-dialog]');
        function renderTerminals() {
            const mine = off.terminal();
            $('[data-terminal-list]').innerHTML = D.terminals.length ? D.terminals.map((t) => `
                <li class="flex items-center justify-between gap-2 py-2">
                    <div><span class="badge bg-navy-800 text-white" dir="ltr">${esc(t.code)}</span> <b>${esc(t.name)}</b>
                        ${mine && mine.id === t.id ? `<span class="badge bg-emerald-100 text-emerald-800">${esc(T.thisDevice)}</span>` : t.claimed ? `<span class="text-xs text-navy-500">${esc(T.otherDevice)}</span>` : ''}</div>
                    ${mine && mine.id === t.id ? '' : `<button type="button" class="btn-primary min-h-11 px-4" data-claim="${t.id}" data-claimed="${t.claimed ? 1 : 0}">${esc(T.useTerminal)}</button>`}
                </li>`).join('') : `<li class="py-6 text-center text-navy-500">${esc(T.noTerminals)}</li>`;
        }
        $('[data-terminal-open]').addEventListener('click', () => { renderTerminals(); $('[data-terminal-error]').classList.add('hidden'); termDialog.showModal(); });
        $('[data-terminal-list]').addEventListener('click', async (e) => {
            const b = e.target.closest('[data-claim]');
            if (!b) return;
            const err = $('[data-terminal-error]');
            err.classList.add('hidden');
            const takeover = b.dataset.claimed === '1';
            if (takeover && !confirm(T.takeoverAsk)) return;
            try {
                const r = await api(D.urls.claim.replace('__ID__', b.dataset.claim), { takeover, device: navigator.userAgent.slice(0, 120) });
                off.setTerminal(r);
                D.terminals = D.terminals.map((t) => (t.id === r.id ? { ...t, claimed: true } : t));
                termDialog.close();
            } catch (ex) {
                err.textContent = ex.message;
                err.classList.remove('hidden');
            }
        });

        // ---- the catalog: refreshed while online, read back from the device when the page opened offline ----
        function applyCatalog(c) {
            if (!c) return;
            ['items', 'categories', 'tables', 'terminals', 'service', 'tax', 'shift', 'offlineHours', 'receiptHeader'].forEach((k) => { if (k in c) D[k] = c[k]; });
            Object.keys(items).forEach((k) => delete items[k]);
            D.items.forEach((i) => { items[i.id] = i; });
            state.lines = state.lines.filter((l) => items[l.item_id]);
            renderCats();
            renderItems();
            render();
            renderNet();
        }
        async function refreshCatalog() {
            try {
                applyCatalog(await off.refreshCatalog());
            } catch {}
        }
        off.onChange(renderNet);
        (async () => {
            const saved = await off.loadCatalog();
            if (saved && saved.fetchedAt > D.generatedAt) applyCatalog(saved);
            if (await off.ping()) {
                off.saveShell();
                refreshCatalog();
            }
            off.start();
            renderNet();
        })();
        setInterval(() => { if (off.online) refreshCatalog(); }, 5 * 60000);
        renderNet();
    }

    // ---- held tickets ("تعليق"): on the server for every terminal of the branch, on the device while offline ----
    let refreshHolds = async () => {};
    if (!CC && $('[data-hold]')) {
        const holdDialog = $('[data-hold-dialog]');
        const holdsDialog = $('[data-holds-dialog]');
        let holds = [];
        const cartNow = () => ({
            type: state.type, table: state.table || null, lines: state.lines.map((l) => ({ ...l })),
            customer_name: $('[data-customer-name]').value.trim(), customer_phone: $('[data-customer-phone]').value.trim(), notes: $('[data-notes]').value.trim(),
            discount: Number($('[data-discount]')?.value || 0), discount_kind: $('[data-discount-kind]')?.value || 'amount',
        });
        $('[data-hold]').addEventListener('click', () => {
            if (!state.lines.length) return;
            const table = D.tables.find((x) => String(x.id) === String(state.table));
            $('[data-hold-label]').value = state.type === 'dine_in' && table ? T.table.replace('__N__', table.name) : $('[data-customer-name]').value.trim();
            $('[data-hold-error]').classList.add('hidden');
            holdDialog.showModal();
            $('[data-hold-label]').focus();
        });
        async function holdNow() {
            const label = $('[data-hold-label]').value.trim();
            const err = $('[data-hold-error]');
            if (!label) { err.textContent = T.holdName; err.classList.remove('hidden'); return; }
            const body = { label, total: Math.round(totals().total * 100) / 100, cart: cartNow() };
            const local = () => off?.saveLocalHold({ id: 'L' + uuid(), ...body, count: state.lines.reduce((n, l) => n + l.qty, 0), time: new Date().toISOString(), local: true });
            try {
                if (off && !off.online) await local();
                else await api(D.urls.holdsStore, body);
            } catch (e) {
                if (!(e instanceof NetworkError) || !off) { err.textContent = e.message; err.classList.remove('hidden'); return; }
                await local();
            }
            holdDialog.close();
            reset();
            refreshHolds();
        }
        $('[data-hold-confirm]').addEventListener('click', holdNow);
        $('[data-hold-label]').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); holdNow(); } });

        refreshHolds = async () => {
            let server = [];
            if (!off || off.online) {
                try { server = (await getJson(D.urls.holds)).holds; } catch {}
            }
            const local = off ? (await off.localHolds()).map((h) => ({ ...h, time: new Date(h.time).toLocaleTimeString('ar-EG', { hour: 'numeric', minute: '2-digit' }) })) : [];
            holds = [...local, ...server];
            $('[data-holds-count]').textContent = holds.length;
            $('[data-holds-list]').innerHTML = holds.length ? holds.map((h, i) => `
                <li class="flex items-center justify-between gap-3 py-3" data-held="${esc(h.label)}">
                    <div class="min-w-0"><b>${esc(h.label)}</b>${h.local ? ` <span class="badge bg-amber-100 text-amber-800">${esc(T.onThisDevice)}</span>` : ''}
                        <div class="text-xs text-navy-500">${esc(T.itemsCount.replace('__N__', h.count))} · ${esc(h.time)}${h.by ? ' · ' + esc(h.by) : ''}${h.terminal ? ' · ' + esc(h.terminal) : ''}</div></div>
                    <div class="flex shrink-0 items-center gap-2"><b>${fmt(h.total)}</b>
                        <button type="button" class="btn-primary min-h-11 px-4" data-resume="${i}">${esc(T.resume)}</button>
                        ${D.canDiscardHold || h.local ? `<button type="button" class="grid size-11 place-items-center rounded-lg text-red-600 hover:bg-red-50" data-discard="${i}" aria-label="${esc(T.discard)}" title="${esc(T.discard)}">🗑</button>` : ''}</div>
                </li>`).join('') : `<li class="py-8 text-center text-navy-500">${esc(T.noHolds)}</li>`;
        };
        function applyCart(cart) {
            state.type = cart.type === 'dine_in' ? 'dine_in' : 'takeaway';
            state.table = cart.table ? String(cart.table) : '';
            if ($('[data-table]')) $('[data-table]').value = state.table;
            state.lines = (cart.lines || []).filter((l) => items[l.item_id]).map((l) => ({ item_id: l.item_id, qty: l.qty, option_ids: l.option_ids || [], notes: l.notes || '' }));
            state.coupon = null;
            $('[data-customer-name]').value = cart.customer_name || '';
            $('[data-customer-phone]').value = cart.customer_phone || '';
            $('[data-notes]').value = cart.notes || '';
            if ($('[data-discount]')) $('[data-discount]').value = cart.discount || 0;
            if ($('[data-discount-kind]')) $('[data-discount-kind]').value = cart.discount_kind || 'amount';
            render();
        }
        $('[data-holds-open]').addEventListener('click', async () => { await refreshHolds(); holdsDialog.showModal(); });
        $('[data-holds-list]').addEventListener('click', async (e) => {
            const resume = e.target.closest('[data-resume]');
            const discard = e.target.closest('[data-discard]');
            const h = holds[Number((resume || discard)?.dataset.resume ?? (resume || discard)?.dataset.discard)];
            if (!h) return;
            try {
                if (resume) {
                    if (state.lines.length && !confirm(T.replaceAsk)) return;
                    if (h.local) {
                        await off.deleteLocalHold(h.id);
                        applyCart(h.cart);
                    } else {
                        applyCart((await api(D.urls.holdsResume.replace('__ID__', h.id), {})).cart);
                    }
                    holdsDialog.close();
                } else if (confirm(T.discardAsk)) {
                    if (h.local) await off.deleteLocalHold(h.id);
                    else await api(D.urls.holdsDiscard.replace('__ID__', h.id), {});
                }
            } catch (ex) {
                alert(ex.message);
            }
            refreshHolds();
        });
        refreshHolds();
    }

    // ---- the printers of the EgHub cashier app: a printer per role, a test page, kitchen tickets on this device ----
    if (printer && $('[data-printers-open]')) {
        const dlg = $('[data-printers-dialog]');
        const N = T.native || {};
        const typeLabel = { bluetooth: 'Bluetooth', usb: 'USB', lan: 'LAN', sunmi: 'Sunmi' };
        function renderPrinters() {
            const printers = printer.printers();
            const byRole = Object.fromEntries(printers.filter((p) => p.role).map((p) => [p.role, p]));
            $('[data-printers-roles]').innerHTML = Object.entries(printer.roles()).map(([role, label]) => {
                const p = byRole[role];
                return `<li class="flex flex-wrap items-center justify-between gap-2 py-3">
                    <div class="min-w-0"><b>${esc(label)}</b>
                        <div class="text-xs text-navy-500">${p ? esc(p.name) + ' · ' + esc(typeLabel[p.type] || p.type) + ' · ' + esc(p.width) + 'mm' : esc(N.noPrinter)}</div></div>
                    <div class="flex shrink-0 gap-1">
                        <button type="button" class="btn-ghost min-h-11 px-3" data-printer-choose="${esc(role)}">${esc(p ? N.change : N.choose)}</button>
                        ${p ? `<button type="button" class="btn-ghost min-h-11 px-3" data-printer-test="${esc(role)}">${esc(N.test)}</button>` : ''}
                    </div></li>`;
            }).join('');
            const kitchen = $('[data-printers-kitchen]');
            kitchen.checked = printer.deviceKitchen();
            $('[data-printers-kitchen-row]').classList.toggle('hidden', !D.printing.kitchenAuto);
        }
        $('[data-printers-open]').classList.remove('hidden');
        $('[data-printers-open]').addEventListener('click', () => { renderPrinters(); dlg.showModal(); });
        $('[data-printers-roles]').addEventListener('click', (e) => {
            const c = e.target.closest('[data-printer-choose]');
            if (c) { printer.choose(c.dataset.printerChoose); setTimeout(renderPrinters, 600); return; }
            const t = e.target.closest('[data-printer-test]');
            if (t) printer.test(t.dataset.printerTest);
        });
        $('[data-printers-kitchen]').addEventListener('change', (e) => { printer.setDeviceKitchen(e.target.checked); printer.poll(); });
        // the app is shown again (back from its own printer picker): refresh the list
        document.addEventListener('visibilitychange', () => { if (!document.hidden && dlg.open) renderPrinters(); });
    }

    // ---- in a browser: the same dialog holds only "this device prints the kitchen tickets" and how to print silently ----
    if (browserKitchen && $('[data-printers-open]')) {
        const dlg = $('[data-printers-dialog]');
        const kitchen = $('[data-printers-kitchen]');
        $('[data-printers-roles]').classList.add('hidden');
        $('[data-printers-app-help]')?.classList.add('hidden');
        $('[data-printers-browser-help]')?.classList.remove('hidden');
        $('[data-printers-open]').classList.remove('hidden');
        $('[data-printers-open]').addEventListener('click', () => { kitchen.checked = browserKitchen.enabled(); dlg.showModal(); });
        kitchen.addEventListener('change', (e) => browserKitchen.setEnabled(e.target.checked));
    }

    // ---- recent paid orders: find by number or OFF-K1-3, reprint, share, refund with a manager's OK ----
    if (!CC && $('[data-orders-open]')) {
        const ordersDialog = $('[data-orders-dialog]');
        const refundDialog = $('[data-refund-dialog]');
        let recent = [];
        let target = null;
        let returning = {}; // order item id => quantity coming back
        const r2m = (n) => Math.round(n * 100) / 100;
        async function loadRecent() {
            const list = $('[data-orders-list]');
            try {
                recent = (await getJson(D.urls.recent + '?q=' + encodeURIComponent($('[data-orders-q]').value.trim()))).orders;
            } catch (e) {
                list.innerHTML = `<li class="py-8 text-center text-red-600">${esc(e.message)}</li>`;
                return;
            }
            list.innerHTML = recent.length ? recent.map((o, i) => `
                <li class="flex flex-wrap items-center justify-between gap-2 py-3" data-recent="${o.number}">
                    <div class="min-w-0"><b>${esc(o.ref)}</b>
                        ${o.refund_status ? `<span class="badge ${o.refund_status === 'full' ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-800'}">${esc(o.refund_status === 'full' ? T.refundedFull : T.refundedPart.replace('__A__', fmt(o.refunded)))}</span>` : ''}
                        <div class="text-xs text-navy-500">${esc(o.time)} · ${esc(o.method)} · ${fmt(o.total)}</div>
                        ${o.pager && T.pager ? pagerStatus(o.pager, T.pager) + pagerButtons({ ...o.pager, print: null }, T.pager, o.id) : ''}</div>
                    <div class="flex shrink-0 gap-1">
                        <button type="button" class="btn-ghost min-h-11 px-3" data-recent-print="${i}" title="${esc(T.printReceipt)}" aria-label="${esc(T.printReceipt)}">🖨</button>
                        ${D.share ? `<button type="button" class="btn-ghost min-h-11 px-3" data-recent-share="${i}" title="${esc(T.shareWhatsApp)}" aria-label="${esc(T.shareWhatsApp)}">📲</button>` : ''}
                        ${o.refund_status !== 'full' ? `<button type="button" class="btn-ghost min-h-11 px-3 text-red-700" data-recent-refund="${i}">↩ ${esc(T.refund)}</button>` : ''}
                    </div>
                </li>`).join('') : `<li class="py-8 text-center text-navy-500">${esc(T.noOrdersFound)}</li>`;
        }
        $('[data-orders-open]').addEventListener('click', () => {
            if (off && !off.online) return alert(T.noInternet);
            $('[data-orders-q]').value = '';
            loadRecent();
            ordersDialog.showModal();
            $('[data-orders-q]').focus();
        });
        let searchTimer = null;
        $('[data-orders-q]').addEventListener('input', () => { clearTimeout(searchTimer); searchTimer = setTimeout(loadRecent, 300); });
        bindPager($('[data-orders-list]'), () => loadRecent());
        $('[data-orders-list]').addEventListener('click', (e) => {
            const p = e.target.closest('[data-recent-print]');
            if (p && printer) return printer.printOrder(recent[Number(p.dataset.recentPrint)].id, ['receipt'], { reprint: true });
            if (p) return window.open(recent[Number(p.dataset.recentPrint)].receipt, '_blank', 'width=420,height=700');
            const s = e.target.closest('[data-recent-share]');
            if (s) return shareReceipt(recent[Number(s.dataset.recentShare)]);
            const r = e.target.closest('[data-recent-refund]');
            if (r) openRefund(recent[Number(r.dataset.recentRefund)]);
        });

        const isFull = () => $('[data-refund-mode]:checked')?.value === 'full';
        function refundAmount() {
            if (!target) return 0;
            if (isFull()) return r2m(target.total - target.refunded);
            return r2m(target.items.reduce((s, i) => s + r2m(i.unit * (returning[i.id] || 0) * target.factor), 0));
        }
        function renderRefund() {
            const full = isFull();
            $('[data-refund-lines]').classList.toggle('hidden', full);
            $('[data-refund-lines]').innerHTML = target.items.map((i) => `
                <li class="flex items-center justify-between gap-2 py-2 ${i.left ? '' : 'opacity-40'}">
                    <div class="min-w-0"><div class="font-semibold">${esc(i.name)}</div><div class="text-xs text-navy-500">${esc(T.leftOf.replace('__L__', i.left).replace('__Q__', i.qty))}</div></div>
                    <div class="flex items-center rounded-lg border border-navy-100">
                        <button type="button" class="size-11" data-refund-step="-1" data-id="${i.id}" ${i.left ? '' : 'disabled'}>−</button><b class="w-7 text-center">${returning[i.id] || 0}</b>
                        <button type="button" class="size-11" data-refund-step="1" data-id="${i.id}" ${i.left ? '' : 'disabled'}>+</button></div>
                </li>`).join('');
            $('[data-refund-amount]').textContent = fmt(refundAmount());
            const asPaid = $('[data-refund-method] option[value=""]');
            asPaid.disabled = !full;
            if (!full && $('[data-refund-method]').value === '') $('[data-refund-method]').value = D.offlineMethods.includes(target.paid_by) ? target.paid_by : 'cash';
            $('[data-refund-method] option[value="credit"]').disabled = !target.customer;
            $('[data-refund-corporate]').classList.toggle('hidden', !(target.corporate > 0));
        }
        function openRefund(o) {
            target = o;
            returning = {};
            $('[data-refund-title]').textContent = o.ref + ' · ' + fmt(o.total);
            $('[data-refund-mode][value="full"]').checked = true;
            $('[data-refund-method]').value = '';
            $('[data-refund-reason]').value = '';
            if ($('[data-refund-pin]')) $('[data-refund-pin]').value = '';
            $('[data-refund-error]').classList.add('hidden');
            renderRefund();
            refundDialog.showModal();
        }
        $$('[data-refund-mode]').forEach((r) => r.addEventListener('change', renderRefund));
        $('[data-refund-lines]').addEventListener('click', (e) => {
            const b = e.target.closest('[data-refund-step]');
            if (!b) return;
            const item = target.items.find((i) => String(i.id) === b.dataset.id);
            returning[item.id] = Math.max(0, Math.min(item.left, (returning[item.id] || 0) + Number(b.dataset.refundStep)));
            renderRefund();
        });
        $('[data-refund-confirm]').addEventListener('click', async (e) => {
            const err = $('[data-refund-error]');
            err.classList.add('hidden');
            const body = {
                full: isFull(), method: $('[data-refund-method]').value || null, reason: $('[data-refund-reason]').value.trim(),
                lines: Object.entries(returning).filter(([, q]) => q > 0).map(([id, qty]) => ({ order_item_id: Number(id), qty })),
            };
            if (!D.canRefund) {
                body.approver_id = Number($('[data-refund-manager]')?.value) || null;
                body.pin = $('[data-refund-pin]')?.value || '';
            }
            const btn = e.currentTarget;
            btn.disabled = true;
            const win = window.open('about:blank', '_blank', 'width=420,height=700'); // opened on the tap so it is not blocked
            try {
                const r = await apiOnce(D.urls.refund.replace('__ID__', target.id), body);
                if (win) win.location = r.receipt; else window.open(r.receipt, '_blank');
                refundDialog.close();
                loadRecent();
            } catch (ex) {
                win?.close();
                err.textContent = ex.message;
                err.classList.remove('hidden');
            } finally {
                btn.disabled = false;
            }
        });
    }

    // ---- cash in / out of the drawer (float, expenses): goes on the open shift, the expected cash follows ----
    if ($('[data-cash-open]')) {
        const cashDialog = $('[data-cash-dialog]');
        const show = (sel, text) => { $(sel).textContent = text || ''; $(sel).classList.toggle('hidden', !text); };
        $('[data-cash-open]').addEventListener('click', () => {
            if (off && !off.online) return alert(T.noInternet);
            ['[data-cash-amount]', '[data-cash-reason]', '[data-cash-category]'].forEach((s) => { $(s).value = ''; });
            show('[data-cash-error]', '');
            show('[data-cash-done]', '');
            cashDialog.showModal();
            $('[data-cash-amount]').focus();
        });
        $('[data-cash-confirm]').addEventListener('click', async (e) => {
            show('[data-cash-error]', '');
            const amount = Number($('[data-cash-amount]').value);
            if (!(amount > 0)) return show('[data-cash-error]', T.enterAmount);
            if (!$('[data-cash-reason]').value.trim()) return show('[data-cash-error]', T.cashReason);
            const btn = e.currentTarget;
            btn.disabled = true;
            try {
                const r = await apiOnce(D.urls.cashMove, {
                    type: $('[data-cash-type]:checked').value, amount, reason: $('[data-cash-reason]').value.trim(), category: $('[data-cash-category]').value || null,
                });
                show('[data-cash-done]', r.expected_cash == null ? T.cashSavedBlind : T.cashSaved.replace('__A__', fmt(r.expected_cash)));
                $('[data-cash-amount]').value = '';
                $('[data-cash-reason]').value = '';
            } catch (ex) {
                show('[data-cash-error]', ex.message);
            } finally {
                btn.disabled = false;
            }
        });
    }

    // ---- keyboard: / search, F2 pay, F3 exact cash, F4 hold, F8 open orders, ? the shortcuts (Esc closes any window) ----
    const typing = (el) => el && (el.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(el.tagName));
    const anyDialogOpen = () => $$('dialog').some((d) => d.open);
    document.addEventListener('keydown', (e) => {
        if (e.key === 'F2') { e.preventDefault(); if (!anyDialogOpen()) $('[data-pay]')?.click(); return; }
        if (e.key === 'F3') { e.preventDefault(); if (!anyDialogOpen()) $('[data-pay-cash]')?.click(); return; }
        if (e.key === 'F4') { e.preventDefault(); if (!anyDialogOpen()) $('[data-hold]')?.click(); return; }
        if (e.key === 'F8') { e.preventDefault(); if (!anyDialogOpen()) $('[data-open-orders]')?.click(); return; }
        if (e.key === 'F9') { e.preventDefault(); if (!anyDialogOpen()) $('[data-orders-open]')?.click(); return; }
        if (typing(document.activeElement) || anyDialogOpen()) return;
        if (e.key === '/') { e.preventDefault(); $('[data-search]').focus(); }
        if (e.key === '?') { e.preventDefault(); $('[data-help-dialog]')?.showModal(); }
        if (e.key === 'Escape') setTicket(false);
    });
    $('[data-help-open]')?.addEventListener('click', () => $('[data-help-dialog]').showModal());
    // "More" in the top bar: it closes before the button's own window opens (capture), so the focus lands in that window
    $('[data-more-open]')?.addEventListener('click', () => $('[data-more-dialog]').showModal());
    $('[data-more-dialog]')?.addEventListener('click', (e) => {
        if (e.target.closest('button[type="button"]')) e.currentTarget.close();
    }, true);

    renderCats();
    renderItems();
    takeHandOff();
    render();
    refreshOpen();
    setInterval(() => { if (!off || off.online) { refreshOpen(); refreshHolds(); } }, 30000);
}
