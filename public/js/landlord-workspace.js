(() => {
    const root = document.querySelector('.landlord-workspace');
    if (!root) return;
    root.querySelectorAll('[data-validation-errors]').forEach(section => {
        let errors;
        try { errors = JSON.parse(section.dataset.validationErrors); } catch { return; }
        Object.entries(errors).forEach(([key, messages], index) => {
            const parts = key.split('.');
            const name = parts[0] === 'images' ? 'images[]' : parts.length > 1 ? `${parts[0]}[${parts.slice(1).join('][')}]` : key;
            const input = Array.from(section.querySelectorAll('input, select, textarea')).find(field => field.name === name && field.type !== 'hidden');
            if (!input || input.parentElement.querySelector('.invalid-feedback')) return;
            input.classList.add('is-invalid');
            input.setAttribute('aria-invalid', 'true');
            const feedback = document.createElement('div');
            feedback.id = `listing-validation-${index}`;
            feedback.className = 'invalid-feedback';
            feedback.textContent = Array.isArray(messages) ? messages.join(' ') : String(messages);
            input.setAttribute('aria-describedby', `${input.getAttribute('aria-describedby') || ''} ${feedback.id}`.trim());
            input.insertAdjacentElement('afterend', feedback);
        });
    });
    root.querySelectorAll('[data-open-landlord-notifications]').forEach(link => link.addEventListener('click', event => {
        const bell = document.getElementById('payment-reminder-bell');
        if (!bell || !window.bootstrap) return;
        event.preventDefault();
        const sidebar = document.getElementById('landlord-sidebar');
        const openBell = () => { bell.focus(); window.bootstrap.Dropdown.getOrCreateInstance(bell).show(); };
        if (sidebar?.classList.contains('show')) {
            sidebar.addEventListener('hidden.bs.offcanvas', openBell, { once: true });
            window.bootstrap.Offcanvas.getOrCreateInstance(sidebar).hide();
        } else { openBell(); }
    }));
})();
