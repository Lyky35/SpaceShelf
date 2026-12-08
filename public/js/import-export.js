(() => {
    'use strict';
    const cfg = window.spaceShelfImport;
    const t = cfg.text, names = cfg.names;
    const el = id => document.getElementById('ie-' + id);
    const rows = [...document.querySelectorAll('.ie-resource')];
    const resources = ['metal', 'crystal', 'deuterium'];
    const weights = {metal: 2n, crystal: 3n, deuterium: 6n, honor: 200n};
    const number = new Intl.NumberFormat(cfg.locale);
    const fmt = value => number.format(BigInt(value));
    // A valid payment is bounded by the price. Keep large invalid drafts exact as well.
    const half = value => fmt(value / 2n) + (value % 2n ? number.format(0.5).slice(1) : '');
    const drafts = new Map();
    const storageKey = 'merchant-import:' + cfg.user;
    let state = cfg.state, source = Number(cfg.current), honor = '0';
    let pending = JSON.parse(sessionStorage.getItem(storageKey) || 'null');
    let busy = false, synced = false, timer, prepared;
    const body = () => state.sources.find(s => s.id === source);
    const blank = () => ({metal: '0', crystal: '0', deuterium: '0'});
    const selected = () => drafts.get(source) || blank();
    const read = text => /^\d{1,16}$/.test(text) ? BigInt(text) : null;
    const say = text => { el('notice').textContent = text; };
    const show = (id, visible) => { el(id).hidden = !visible; };
    const text = (id, value) => { el(id).textContent = value; };
    function lines(id, items) {
        el(id).replaceChildren(...items.map(value => Object.assign(document.createElement('li'), {textContent: value})));
    }

    function payment() {
        let total = 0n, smallest = 201n, valid = true;
        const summary = [], sources = [];
        function add(kind, amount, available) {
            const qty = read(amount);
            if (qty === null || qty > BigInt(available)) valid = false;
            if (qty > 0n) {
                total += qty * weights[kind];
                if (weights[kind] < smallest) smallest = weights[kind];
            }
            return qty;
        }
        for (const [id, draft] of drafts) {
            const planet = state.sources.find(s => s.id === id);
            const values = [];
            for (const kind of resources) {
                const qty = add(kind, draft[kind], planet?.[kind] || 0);
                if (qty > 0n) values.push(names[kind] + ' ' + fmt(qty));
            }
            if (values.length) {
                sources.push({planet_id: id, ...draft});
                summary.push((planet?.label || '#' + id) + ' · ' + values.join(' / '));
            }
        }
        const balance = BigInt(state.honor);
        const used = add('honor', honor, balance > 0n ? balance : 0n);
        if (used > 0n) summary.push(names.honor + ' ' + fmt(used) + ' · ' + t.balance_after + ' ' + fmt(balance - used));
        const delta = total - BigInt(state.offer?.price || 0) * 2n;
        return {total, delta, valid: valid && delta >= 0n && delta < smallest, sources, summary};
    }

    function renderPayment() {
        const locked = busy || !!pending || !synced;
        el('source').disabled = locked;
        for (const row of rows) {
            const kind = row.dataset.kind;
            const available = kind === 'honor' ? state.honor : (body()?.[kind] || '0');
            row.querySelector('[data-balance]').textContent = fmt(available);
            row.querySelector('input').value = kind === 'honor' ? honor : selected()[kind];
            row.querySelector('input').disabled = row.querySelector('button').disabled = locked || !state.buy;
        }
        const p = payment();
        lines('lines', p.summary);
        text('total', `${t.draft} ${half(p.total)} ${t.points}`);
        text('difference', p.delta < 0n ? `${t.missing} ${half(-p.delta)} ${t.points}` : p.delta ? `${t.excess} ${half(p.delta)} ${t.points}` : '');
        el('buy').disabled = locked || !state.buy || !p.valid;
        el('clear').disabled = locked || !state.buy;
    }

    function render() {
        const offer = state.offer, item = offer?.item;
        const locked = busy || !!pending || !synced;
        text('phase', t[state.phase]);
        el('next').dateTime = new Date(state.next * 1000).toISOString();
        text('next', new Intl.DateTimeFormat(cfg.locale, {month:'2-digit', day:'2-digit', hour:'2-digit', minute:'2-digit',
            hourCycle:'h23', timeZone:'Asia/Shanghai'}).format(state.next * 1000) + ' GMT+08:00');
        text('previous', state.previous ? `${t.previous} · ${state.previous.day} · ${state.previous.name}` : '');
        show('payment', state.phase === 'offered');
        show('reveal', Boolean(item));
        show('figure', Boolean(offer));
        show('retry', Boolean(pending) || (!synced && !busy));
        el('retry').disabled = busy;
        if (!offer) return;
        el('figure').dataset.tier = offer.tier;
        show('box', !item);
        show('image', Boolean(item));
        show('owned', Boolean(item));
        text('name', item?.name || offer.quality);
        text('effect', item?.effect || '');
        text('price', `${t.price} ${fmt(offer.price)} ${t.points}`);
        if (item) {
            el('image').src = item.image;
            text('owned', t.owned + ' ' + fmt(offer.owned));
            const opened = state.phase === 'opened';
            text('result-title', opened ? t.claim : cfg.inventory);
            show('inventory', !opened);
            ['remaining', 'funds', 'claim', 'reroll'].forEach(id => show(id, opened));
            text('remaining', t.remaining + ' ' + offer.remaining);
            const shortage = BigInt(offer.fee) - BigInt(state.dm);
            text('funds', `${names.dark_matter} ${fmt(state.dm)}` + (offer.remaining && shortage > 0n ? ` · ${t.short} ${fmt(shortage)}` : ''));
            text('reroll', `${t.reroll} · ${fmt(offer.fee)} ${names.dark_matter}`);
            el('reroll').disabled = locked || !state.reroll;
            el('claim').disabled = locked || !state.claim;
        } else {
            el('source').replaceChildren(...state.sources.map(s => new Option(s.label, s.id)));
            if (!body()) source = state.sources[0]?.id;
            el('source').value = source;
            renderPayment();
        }
    }

    async function api(path, payload) {
        const response = await fetch(cfg.base + path, {
            method: payload === undefined ? 'GET' : 'POST', credentials: 'same-origin', cache: 'no-store',
            headers: {'Accept':'application/json', 'Content-Type':'application/json', 'X-CSRF-TOKEN':cfg.csrf},
            body: payload === undefined ? undefined : JSON.stringify(payload)
        });
        const data = await response.json().catch(() => null);
        if (!response.ok || data === null) throw Object.assign(Error(data?.message || t.network), {status:response.status});
        return data;
    }
    async function sync() {
        const ids = [...new Set([Number(cfg.current), source, ...drafts.keys()])].filter(Boolean);
        const query = new URLSearchParams(ids.map(id => ['source_ids[]', id]));
        let fresh = await api('/state?' + query);
        if (fresh.phase === 'needs_offer') fresh = await api('/today', {});
        if (fresh.day !== state.day || fresh.offer?.id !== state.offer?.id) {
            drafts.clear();
            honor = '0';
        }
        if (el('dialog').open && (fresh.offer?.id !== state.offer?.id || fresh.offer?.revision !== state.offer?.revision ||
            fresh.honor !== state.honor || fresh.dm !== state.dm || fresh.vacation !== state.vacation)) {
            el('dialog').close();
            say(t.changed);
        }
        state = fresh;
        const planet = fresh.sources.find(s => s.id === Number(cfg.current));
        const ticker = window.resourcesBar;
        if (planet && ticker?.resources?.darkmatter) {
            for (const kind of resources) ticker.resources[kind].amount = Number(planet[kind]);
            ticker.resources.darkmatter.amount = Number(fresh.dm);
            window.darkMatter = Number(fresh.dm);
            window.honorScore = Number(fresh.honor);
            ticker.refresh();
        }
        synced = true;
        clearTimeout(timer);
        timer = setTimeout(refresh, Math.max(150, (state.next - state.now) * 1000));
        if (state.vacation) say(t.vacation);
    }

    async function refresh() {
        if (busy) return;
        busy = true;
        render();
        try { await sync(); }
        catch (e) { synced = false; say(e.message || t.network); }
        finally { busy = false; render(); }
    }

    function prepare(action) {
        if (busy || pending || !synced) return;
        const offer = state.offer;
        const p = payment();
        if (!state[action] || (action === 'buy' && !p.valid)) return;
        const payload = {expected_revision:offer.revision, request_id:crypto.randomUUID
            ? crypto.randomUUID() : '10000000-1000-4000-8000-100000000000'.replace(/[018]/g,
                c => (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16))};
        let details;
        if (action === 'buy') {
            Object.assign(payload, {sources:p.sources, honor});
            details = [...p.summary, el('total').textContent, el('difference').textContent].filter(Boolean);
        } else if (action === 'reroll') {
            details = [`${t.replace} · ${offer.item.name}`, `${names.dark_matter} −${fmt(offer.fee)}`,
                `${t.balance_after} ${fmt(BigInt(state.dm) - BigInt(offer.fee))}`, `${t.remaining} ${offer.remaining - 1}`];
        } else {
            details = [offer.item.name, offer.item.effect];
        }
        prepared = {id:offer.id, action, payload};
        text('title', t[action]);
        lines('review', details);
        el('dialog').showModal();
    }
    async function submit(recover) {
        if (busy || !pending) return;
        busy = true;
        render();
        let message;
        try {
            let receipt;
            if (recover) {
                try { receipt = await api('/receipts/' + pending.payload.request_id); }
                catch (e) { if (e.status !== 404) throw e; }
            }
            if (!receipt) receipt = await api(`/offers/${pending.id}/${pending.action}`, pending.payload);
            message = ['claim', 'auto_claim'].includes(receipt.action) ? t.claimed : t.opened;
            pending = null;
        } catch (e) {
            message = e.message || t.network;
            if ([403,404,409,422].includes(e.status)) pending = null;
        } finally {
            if (!pending) sessionStorage.removeItem(storageKey);
            try { await sync(); } catch { synced = false; }
            busy = false;
            render();
            say(message);
        }
    }
    for (const row of rows) {
        const kind = row.dataset.kind;
        const input = row.querySelector('input');
        function store(value) {
            if (kind === 'honor') honor = value;
            else drafts.set(source, {...selected(), [kind]:value});
            renderPayment();
        }
        input.oninput = () => store(input.value);
        input.onblur = () => { if (!input.value) store('0'); };
        row.querySelector('button').onclick = () => {
            const amount = read(input.value) || 0n;
            const needed = -payment().delta + amount * weights[kind];
            const maximum = BigInt(kind === 'honor' ? state.honor : body()?.[kind] || 0);
            const fill = needed > 0n ? (needed + weights[kind] - 1n) / weights[kind] : 0n;
            store(String(maximum < 0n ? 0n : fill > maximum ? maximum : fill));
        };
    }
    el('source').onchange = () => { source = Number(el('source').value); refresh(); };
    el('clear').onclick = () => { drafts.clear(); honor = '0'; renderPayment(); };
    for (const action of ['buy','reroll','claim']) el(action).onclick = () => prepare(action);
    el('cancel').onclick = () => el('dialog').close();
    el('submit').onclick = () => {
        if (busy || pending || !synced) return;
        pending = prepared;
        sessionStorage.setItem(storageKey, JSON.stringify(pending));
        el('dialog').close();
        submit(false);
    };
    el('retry').onclick = () => pending ? submit(true) : refresh();
    window.addEventListener('focus', refresh);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) refresh(); });
    render();
    if (pending) submit(true); else refresh();
})();
