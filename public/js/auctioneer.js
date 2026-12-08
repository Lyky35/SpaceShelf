(() => {
    'use strict';
    const config = window.spaceShelfAuction;
    const text = config.text;
    const el = id => document.getElementById('au-' + id);
    const lines = [...document.querySelectorAll('#auctioneer-page [data-resource]')];
    const weights = {metal: 2n, crystal: 3n, deuterium: 6n};
    const resources = Object.keys(weights);
    const draft = new Map();
    const number = n => BigInt(n).toLocaleString(config.locale);
    const positive = n => n < 0n ? 0n : n;
    const clock = timestamp => new Date(timestamp * 1000).toLocaleString(config.locale, {timeZone: state.timezone});
    const storageKey = 'spaceshelf:auction:' + config.user;
    const dialog = el('confirm');
    let state = config.state;
    let source = String(config.current);
    let expanded = false;
    let pending = null;
    let review = null;
    let busy = false;
    let fresh = true;
    let generation = 0;
    let inventoryGeneration = 0;
    let acceptedAt = Date.now();
    try { pending = JSON.parse(sessionStorage.getItem(storageKey)); } catch { /* Storage is optional. */ }

    const write = (id, value) => {
        const node = el(id);
        if (node.textContent !== String(value)) node.textContent = String(value);
    };
    const element = (tag, label) => {
        const node = document.createElement(tag);
        if (label != null) node.textContent = label;
        return node;
    };
    const notify = message => write('notice', message);
    const sourceById = id => state.sources.find(body => String(body.id) === String(id));
    const active = () => state.phase === 'open' && !state.vacation;
    const market = () => location.hash !== '#inventory';
    const uuid = () => {
        if (crypto.randomUUID) return crypto.randomUUID();
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 15) | 64;
        bytes[8] = (bytes[8] & 63) | 128;
        return [...bytes].map((v, i) => ([4, 6, 8, 10].includes(i) ? '-' : '') + v.toString(16).padStart(2, '0')).join('');
    };
    function remember(value) {
        pending = value;
        try {
            if (value) sessionStorage.setItem(storageKey, JSON.stringify(value));
            else sessionStorage.removeItem(storageKey);
        } catch { /* Keep the in-memory receipt for this tab. */ }
        el('retry').hidden = !value;
    }
    async function api(path, data) {
        const response = await fetch(config.base + path, {
            method: data ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store',
            headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': config.csrf},
            ...(data ? {body: JSON.stringify(data)} : {}),
        });
        const result = await response.json();
        if (!response.ok) throw Object.assign(new Error(result.message || text.network), {status: response.status, result});
        return result;
    }
    function totals() {
        let weighted = 0n;
        let valid = true;
        for (const [id, row] of draft) {
            const body = sourceById(id);
            for (const r of resources) {
                const value = row[r] || '0';
                if (!/^\d{1,16}$/.test(value)) { valid = false; continue; }
                const amount = BigInt(value);
                if (!body || amount > BigInt(body[r])) valid = false;
                weighted += weights[r] * amount;
            }
        }
        const mine = BigInt(state.round?.mine ?? 0);
        const minimum = BigInt(state.round?.minimum ?? 0);
        const points = weighted / 2n;
        return {weighted, mine, minimum, needed: positive(minimum - mine), points, after: mine + points,
            missing: positive(minimum - mine - points), valid};
    }
    function draftLabels() {
        return [...draft].flatMap(([id, row]) => {
            const amounts = resources.filter(r => row[r] && row[r] !== '0')
                .map(r => config.resources[r] + ' ' + (/^\d{1,16}$/.test(row[r]) ? number(row[r]) : row[r]));
            return amounts.length ? [(sourceById(id)?.label ?? text.source_invalid) + ' · ' + amounts.join(' / ')] : [];
        });
    }
    function renderDraft() {
        const t = totals();
        for (const [key, v] of Object.entries({mine:t.mine, minimum:t.minimum, needed:t.needed, draft:t.points, after:t.after, missing:t.missing})) {
            write(key, number(v));
        }
        const body = sourceById(source);
        const row = draft.get(source) || {};
        for (const line of lines) {
            const key = line.dataset.resource;
            const amount = line.querySelector('[data-amount]');
            const range = line.querySelector('[data-range]');
            const value = row[key] ?? '0';
            if (amount.value !== value) amount.value = value;
            line.querySelector('[data-balance]').textContent = number(body?.[key] ?? 0);
            range.max = body?.[key] ?? '0';
            range.value = value || '0';
            amount.setAttribute('aria-invalid', String(!/^\d{0,16}$/.test(value) || BigInt(/^\d{1,16}$/.test(value) ? value : 0) > BigInt(body?.[key] ?? 0)));
            for (const control of line.querySelectorAll('input,button')) control.disabled = !active() || !!pending || !body;
        }
        el('draft-lines').replaceChildren(...draftLabels().map(line => element('li', line)));
        el('bid').disabled = !fresh || !active() || !!pending || busy || !t.valid || !t.points || !!t.missing;
        el('clear').disabled = !!pending || busy;
        el('retry').hidden = !pending;
        el('retry').disabled = busy;
    }
    function render() {
        const round = state.round;
        let phase = state.phase;
        if (phase === 'open' && round.leading) phase = 'leading';
        else if (phase === 'open' && BigInt(round.mine)) phase = 'outbid';
        write('phase', text[phase]);
        el('figure').hidden = !round;
        el('facts').hidden = !round;
        el('won').hidden = !(phase === 'sold' && round?.leading);
        if (round) {
            el('image').src = round.item.image;
            el('figure').dataset.tier = round.item.tier;
            write('owned', text.owned + ' ' + number(round.owned));
            write('opening', number(round.opening));
            write('highest', round.seq ? number(round.highest) : '—');
            write('leader', round.leader ?? '—');
            write('count', round.seq);
        }
        write('name', round?.item.name ?? '');
        write('effect', round?.item.effect ?? '');
        write('time', state.phase === 'open' ? (round.minutes <= 5 ? text.soon : text.minutes.replace(':minutes', round.minutes))
            : state.phase === 'settling' ? text.settling : text.waiting + ' · ' + clock(state.next));
        write('clock', clock(state.now) + ' ' + (state.timezone_label ?? state.timezone));
        el('payment').hidden = !active();
        if (state.vacation) write('phase', text[phase] + ' · ' + text.vacation);
        const list = state.sources;
        if (!sourceById(source)) source = String(list[0]?.id ?? '');
        const select = el('source');
        if (select.options.length !== list.length || list.some((p, i) => select.options[i].value !== String(p.id) || select.options[i].text !== p.label)) {
            select.replaceChildren(...list.map(p => new Option(p.label, p.id)));
        }
        select.value = source;
        const history = state.history.map(h => element('li', clock(h.at) + ' · ' + h.name + ' · ' +
            (h.status === 'unsold' ? text.unsold : (h.winner ?? text.anonymous) + ' · ' + number(h.price))));
        el('history').replaceChildren(...(history.length ? history : [element('li', text.no_history)]));
        write('more', expanded ? text.less : text.more);
        el('more').hidden = !expanded && history.length < 3;
        renderDraft();
    }
    function update(next) {
        const changed = state.round?.id !== next.round?.id;
        const stale = changed || state.round?.seq !== next.round?.seq || next.phase !== 'open';
        if (review?.kind === 'bid' && stale && dialog.open) {
            dialog.close();
            notify(text.changed);
        }
        if (changed) draft.clear();
        state = next;
        acceptedAt = Date.now();
        fresh = true;
        render();
    }
    async function refresh() {
        const order = ++generation;
        try {
            const q = new URLSearchParams({history_limit: expanded ? 10 : 3});
            for (const id of new Set([source, ...draft.keys()])) if (id) q.append('source_ids[]', id);
            const next = await api('/state?' + q);
            if (order === generation) update(next);
            return order === generation;
        } catch {
            if (order === generation) { fresh = false; notify(text.network); renderDraft(); }
            return false;
        }
    }
    function input(key, value) {
        const row = draft.get(source) ?? {metal:'0', crystal:'0', deuterium:'0'};
        row[key] = value;
        draft.set(source, row);
        renderDraft();
    }
    for (const line of lines) {
        const r = line.dataset.resource;
        line.querySelector('[data-amount]').oninput = e => input(r, e.target.value);
        line.querySelector('[data-range]').oninput = e => input(r, e.target.value);
        line.querySelector('[data-max]').onclick = () => input(r, sourceById(source)[r]);
        line.querySelector('[data-fill]').onclick = () => {
            const t = totals();
            if (!t.valid) return;
            const current = BigInt(draft.get(source)?.[r] || 0);
            const additional = positive(t.needed * 2n - t.weighted);
            const amount = current + (additional + weights[r] - 1n) / weights[r];
            const max = BigInt(sourceById(source)[r]);
            input(r, String(amount > max ? max : amount));
        };
    }
    el('source').onchange = e => { source = e.target.value; renderDraft(); refresh(); };
    el('clear').onclick = () => { draft.clear(); renderDraft(); };
    el('more').onclick = () => { expanded = !expanded; refresh(); };
    function openDialog(kind, title, nodes) {
        review = {kind};
        write('dialog-title', title);
        el('review').replaceChildren(...nodes);
        el('submit').disabled = true;
        dialog.showModal();
    }
    el('bid').onclick = async () => {
        if (!(await refresh()) || el('bid').disabled) return;
        const t = totals();
        openDialog('bid', text.bid, [...draftLabels(), text.draft + ' ' + number(t.points),
            text.after + ' ' + number(t.after), text.warning].map(s => element('p', s)));
        const sources = [...draft].map(([id, row]) => ({planet_id: Number(id), ...Object.fromEntries(resources.map(r => [r, row[r] || '0']))}))
            .filter(row => resources.some(r => BigInt(row[r])));
        review.operation = {kind:'bid', path:'/rounds/' + state.round.id + '/bids', round:state.round.id,
            data:{request_id:uuid(), expected_seq:state.round.seq, sources}};
        el('submit').disabled = false;
    };
    async function loadInventory() {
        const order = ++inventoryGeneration;
        try {
            const items = await api('/inventory');
            if (order !== inventoryGeneration) return;
            const rows = items.map(item => {
                const row = element('li');
                const img = element('img');
                img.src = item.image;
                img.alt = '';
                const button = element('button', text.use);
                button.disabled = state.vacation || !!pending;
                button.onclick = () => useDialog(item).catch(error => notify(error.message));
                row.append(img, element('strong', item.name + ' ×' + number(item.quantity)), element('span', item.effect), button);
                return row;
            });
            el('items').replaceChildren(...(rows.length ? rows : [element('li', text.empty)]));
        } catch (error) { notify(error.message); }
    }
    async function useDialog(item) {
        const targets = element('select');
        targets.className = 'dropdownInitialized';
        targets.setAttribute('aria-label', text.target);
        const detail = element('p');
        const account = item.type === 'newtron';
        const bodies = state.sources.filter(p => !resources.includes(item.type) || p.type === 1);
        targets.replaceChildren(...(account ? [new Option(text.research, 0)] : bodies.map(p => new Option(p.label, p.id))));
        if (!account && bodies.some(p => p.id == config.current)) targets.value = String(config.current);
        openDialog('use', item.name, [element('p', item.effect), element('p', text.quantity + ' ' + item.quantity + ' → ' + (item.quantity - 1)), targets, detail]);
        const current = review;
        let serial = 0;
        async function preview() {
            const order = ++serial;
            el('submit').disabled = true;
            current.operation = null;
            if (!targets.options.length) { detail.textContent = text.source_invalid; return; }
            const params = {item_key:item.key, item_version:item.version, planet_id:targets.value};
            try {
                const p = await api('/inventory?' + new URLSearchParams(params));
                if (order !== serial || current !== review || !dialog.open) return;
                detail.textContent = 'seconds' in p ? text.seconds.replace(':seconds', number(p.seconds))
                    : text.expires + ' ' + clock(p.usable ? p.ends_at : p.current_end);
                if (!p.usable) detail.append(' · ' + text.target_changed);
                el('submit').disabled = !p.usable;
                if (p.usable) current.operation = {kind:'use', path:'/inventory/use', data:{...params, request_id:uuid(), token:p.token}};
            } catch (error) { if (order === serial) detail.textContent = error.message; }
        }
        targets.onchange = preview;
        await preview();
    }
    async function transmit(recover) {
        if (busy || !pending) return;
        busy = true;
        const op = pending;
        renderDraft();
        try {
            let result;
            if (recover && op.kind === 'bid') {
                try { result = await api('/bids/' + encodeURIComponent(op.data.request_id)); }
                catch (error) { if (error.status !== 404) throw error; }
            }
            if (!result) result = await api(op.path, op.data);
            remember(null);
            if (op.kind === 'bid') {
                if (op.round === state.round?.id) draft.clear();
                notify(text.received + ' · ' + number(result.total));
            } else {
                notify(text.applied + ' · ' + ('seconds' in result ? text.seconds.replace(':seconds', number(result.seconds)) : clock(result.ends_at)));
            }
        } catch (error) {
            if (error.status >= 400 && error.status < 500) remember(null);
            notify(error.message + (pending ? ' · ' + text.sync : ''));
        } finally {
            busy = false;
            await refresh();
            if (!market()) await loadInventory();
            renderDraft();
        }
    }
    dialog.querySelector('form').onsubmit = event => {
        event.preventDefault();
        const op = review?.operation;
        if (event.submitter?.value === 'submit' && op && !pending) {
            remember(op);
            dialog.close();
            transmit(false);
        } else dialog.close();
    };
    dialog.addEventListener('close', () => { review = null; });
    el('retry').onclick = () => transmit(true);
    function view() {
        el('market').hidden = !market();
        el('inventory').hidden = market();
        if (!market()) loadInventory();
    }
    window.addEventListener('hashchange', view);
    document.addEventListener('visibilitychange', () => {
        fresh = false;
        renderDraft();
        if (!document.hidden) refresh();
    });
    setInterval(() => { if (!document.hidden && market() && !busy) refresh(); }, 5000);
    setInterval(() => { if (!document.hidden) write('clock', clock(state.now + Math.floor((Date.now() - acceptedAt) / 1000)) + ' ' + (state.timezone_label ?? state.timezone)); }, 1000);
    render();
    view();
    if (pending) notify(text.sync);
})();
