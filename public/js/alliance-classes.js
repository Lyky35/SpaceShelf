(function () {
    const root = document.getElementById('allianceclassselection');
    if (!root || root.dataset.ready) return;
    root.dataset.ready = '1';
    const config = window.allianceClassConfig, text = config.text, names = config.names;
    const status = root.querySelector('#alliance-class-status');
    let state = config.state, pending = null, busy = false, lastError = '';
    let serverOffset = state.server_time - Date.now() / 1000;
    const requestId = () => '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, c => (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16));
    function render() {
        const now = Math.floor(Date.now() / 1000 + serverOffset);
        status.textContent = state.class_id ? text.current.replace(':name', names[state.class_id]) : text.unselected;
        if (!state.can_manage) status.textContent += ' · ' + text.readonly;
        else if (state.vacation) status.textContent += ' · ' + text.vacation;
        else if (state.cooldown_until > now) status.textContent += ' · ' + text.available_at.replace(':time', new Date(state.cooldown_until * 1000).toLocaleString());
        else if (state.free_at && state.free_at > now) status.textContent += ' · ' + text.free_at.replace(':time', new Date(state.free_at * 1000).toLocaleString());
        if (lastError) status.textContent = lastError;
        root.querySelectorAll('[data-class-id]').forEach(card => {
            const id = Number(card.dataset.classId), active = state.class_id === id, quantity = Number(state.items[id] || 0);
            card.querySelector('.current-class').hidden = !active;
            card.querySelector('.class-stock').textContent = text.stock.replace(':count', quantity);
            card.querySelectorAll('button').forEach(button => {
                const action = button.dataset.action;
                button.hidden = action === 'free' && (!state.free_at || state.free_at > now) || action === 'use' && quantity === 0;
                button.disabled = busy || !state.can_manage || state.vacation || (action !== 'buy' && (active || state.cooldown_until > now)) || (action.startsWith('buy') && state.balance < state.price);
            });
        });
    }
    root.addEventListener('click', async event => {
        const button = event.target.closest('button.class-action');
        if (!button || button.disabled || busy) return;
        const classId = Number(button.closest('[data-class-id]').dataset.classId), action = button.dataset.action;
        const question = (action.startsWith('buy') ? text.confirm_pay : text.confirm_use).replace(':name', names[classId]).replace(':price', state.price.toLocaleString());
        if (!window.confirm(question)) return;
        const key = [action, classId, state.alliance_id, state.revision].join(':');
        if (!pending || pending.key !== key) pending = {key, request_id: requestId()};
        busy = true; lastError = ''; render();
        try {
            const response = await fetch(config.actionUrl, {method: 'POST', headers: {'Content-Type':'application/json', 'Accept':'application/json', 'X-CSRF-TOKEN':config.token}, body: JSON.stringify({request_id:pending.request_id, action, class_id:classId, alliance_id:state.alliance_id, revision:state.revision})});
            const result = await response.json();
            if (!response.ok) {
                if (response.status < 500) pending = null;
                throw new Error(result.message || text.failed);
            }
            const next = await fetch(config.stateUrl, {headers:{'Accept':'application/json'}});
            if (!next.ok) throw new Error(text.failed);
            state = await next.json();
            pending = null;
            serverOffset = state.server_time - Date.now() / 1000;
            busy = false; render();
        } catch (error) {
            busy = false; lastError = error.message || text.failed; render();
        }
    });
    render();
    const timer = setInterval(() => {
        if (!root.isConnected) clearInterval(timer);
        else if (!busy) render();
    }, 1000);
})();
