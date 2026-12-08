(function () {
    const config = window.allianceSystemConfig, box = document.getElementById('alliance-system-result');
    if (!config || !box) return;
    let busy = false, pending = null, counterTimer = null;
    const uuid = () => '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, c => (c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> c / 4).toString(16));
    $(document).ajaxComplete(function (_event, xhr) {
        const state = xhr.responseJSON && xhr.responseJSON.system;
        if (!state) return;
        [['.spysystemlink', state.canSystemEspionage], ['.phalanxlink.btn_system_action', state.canSystemPhalanx]].forEach(([selector, available]) => {
            const button = document.querySelector(selector);
            if (!button) return;
            button.toggleAttribute('disabled', !available);
            button.setAttribute('aria-disabled', String(!available));
            const icon = button.querySelector('img');
            if (icon) icon.style.filter = available ? '' : 'grayscale(1)';
        });
    });
    document.addEventListener('click', async function (event) {
        const button = event.target.closest('.spysystemlink.btn_system_action, .phalanxlink.btn_system_action');
        if (!button) return;
        event.preventDefault(); event.stopImmediatePropagation();
        if (busy || button.hasAttribute('disabled')) return;
        const action = button.classList.contains('spysystemlink') ? 'espionage' : 'phalanx';
        if (!window.confirm(action === 'phalanx' ? config.text.confirm_scan : config.text.confirm_spy)) return;
        const galaxy = Number(document.getElementById('galaxy_input').value), system = Number(document.getElementById('system_input').value);
        const key = [action, galaxy, system, config.planetId].join(':');
        if (!pending || pending.key !== key) pending = {key, id:uuid()};
        busy = true; box.hidden = false; box.textContent = config.text.working;
        if (counterTimer) clearInterval(counterTimer);
        try {
            const response = await fetch(config.url, {method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':config.token}, body:JSON.stringify({action, galaxy, system, planet_id:config.planetId, request_id:pending.id})});
            const result = await response.json();
            if (!response.ok) {
                if (response.status < 500) pending = null;
                throw new Error(result.message || config.text.failed);
            }
            pending = null;
            if (action === 'phalanx') {
                box.innerHTML = result.content_html;
                const offset = result.server_time - Date.now() / 1000;
                const updateCounters = () => box.querySelectorAll('[data-arrival]').forEach(row => {
                    const seconds = Math.max(0, Number(row.dataset.arrival) - Math.floor(Date.now() / 1000 + offset));
                    row.querySelector('.scan-countdown').textContent = [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60].map(n => String(n).padStart(2, '0')).join(':');
                });
                updateCounters(); counterTimer = setInterval(updateCounters, 1000);
            } else {
                box.textContent = config.text.sent.replace(':count', result.sent);
                const list = document.createElement('ul');
                result.results.forEach(row => {
                    const item = document.createElement('li');
                    item.textContent = '[' + galaxy + ':' + system + ':' + row.position + '] ' + (row.success ? config.text.success : row.message || config.text.skipped);
                    list.appendChild(item);
                });
                box.appendChild(list);
            }
            if (typeof loadContentNew === 'function') loadContentNew(galaxy, system);
        } catch (error) { box.textContent = error.message || config.text.failed; }
        finally { busy = false; }
    }, true);
})();
