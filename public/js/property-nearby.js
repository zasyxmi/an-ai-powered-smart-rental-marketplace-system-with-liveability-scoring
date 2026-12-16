export function initializeNearbyExplorer(root, request = fetch) {
    const form = root.querySelector('[data-nearby-search]');
    if (!form) return;
    const checks = [...form.querySelectorAll('input[name="categories[]"]')];
    const transportSearchCount = Number(root.dataset.transportSearchCount);
    const estimate = root.querySelector('[data-request-estimate]');
    const submit = form.querySelector('button[type="submit"]');
    const all = form.querySelector('[data-select-all]');
    const clear = form.querySelector('[data-clear-selection]');
    const status = root.querySelector('[data-search-status]');
    const results = root.querySelector('[data-search-results]');
    root.querySelector('[data-expand-results]')?.addEventListener('click', () => {
        results.querySelectorAll('.accordion-collapse').forEach(panel => {
            globalThis.bootstrap?.Collapse.getOrCreateInstance(panel, { toggle: false }).show();
        });
    });
    root.querySelector('[data-collapse-results]')?.addEventListener('click', () => {
        results.querySelectorAll('.accordion-collapse').forEach(panel => {
            globalThis.bootstrap?.Collapse.getOrCreateInstance(panel, { toggle: false }).hide();
        });
    });
    root.querySelector('[data-clear-results]')?.addEventListener('click', () => {
        results.innerHTML = '';
        status.textContent = 'Results cleared. Select categories, then detect.';
    });
    let busy = false;
    const update = () => {
        const transportSelected = checks.some(check => check.value === 'transportation' && check.checked);
        const calls = checks.filter(check => check.checked && check.value !== 'transportation').length + (transportSelected ? transportSearchCount : 0);
        if (estimate) estimate.textContent = `Estimated Google searches: ${calls}. Overlapping rail searches are shared.`;
        submit.disabled = busy || !calls;
        all.disabled = clear.disabled = busy;
        checks.forEach(check => { check.disabled = busy; });
        submit.textContent = busy ? 'Detecting…' : 'Detect Selected Facilities';
    };
    checks.forEach(check => check.addEventListener('change', update));
    all.addEventListener('click', () => { checks.forEach(check => { check.checked = true; }); update(); });
    clear.addEventListener('click', () => { checks.forEach(check => { check.checked = false; }); update(); });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        const categories = checks.filter(check => check.checked).map(check => check.value);
        if (!categories.length) { status.textContent = 'Select at least one category.'; return; }
        busy = true;
        update();
        results.innerHTML = '';
        status.textContent = 'Searching selected categories…';
        root.setAttribute('aria-busy', 'true');
        try {
            const response = await request(form.action, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': form.querySelector('input[name="_token"]').value },
                body: JSON.stringify({ categories }),
            });
            if (response.redirected) throw new Error('Please sign in again to search.');
            const data = await response.json();
            if (typeof data.html === 'string') {
                results.innerHTML = data.html;
                status.textContent = response.ok ? 'Search complete. Expand a category to view facilities.' : 'Search completed with errors. See category messages below.';
            } else if (response.status === 429) {
                status.textContent = 'Search limit reached. Please wait before trying again.';
            } else if (response.status === 401 || response.status === 403 || response.status === 419) {
                status.textContent = 'Please sign in with a verified customer account, then reload this page.';
            } else {
                status.textContent = data.errors ? Object.values(data.errors).flat().join(' ') : (data.message || 'Search failed. Please try again later.');
            }
        } catch {
            status.textContent = 'Unable to search. Check your connection and sign-in status, then try again.';
        } finally {
            busy = false;
            root.setAttribute('aria-busy', 'false');
            update();
        }
    });
    update();
}

if (typeof document !== 'undefined') {
    document.querySelectorAll('[data-customer-nearby]').forEach(root => initializeNearbyExplorer(root));
}
