(() => {
    const root = document.querySelector('.profile-settings'); if (!root) return;
    let previewUrl;
    const clearPreview = () => { if (previewUrl) URL.revokeObjectURL(previewUrl); previewUrl = null; };
    root.querySelector('[data-photo-input]').addEventListener('change', (event) => {
        clearPreview(); const preview = root.querySelector('[data-photo-preview]'); preview.hidden = true;
        const file = event.target.files[0];
        if (file && ['image/jpeg','image/png','image/webp'].includes(file.type) && file.size <= 2097152) {
            previewUrl = URL.createObjectURL(file); preview.src = previewUrl; preview.hidden = false;
        }
    });
    root.querySelectorAll('[data-password-toggle]').forEach(button => button.addEventListener('click', () => {
        const input = document.getElementById(button.dataset.passwordToggle), reveal = input.type === 'password';
        input.type = reveal ? 'text' : 'password'; button.textContent = reveal ? 'Hide' : 'Show'; button.setAttribute('aria-pressed', String(reveal));
        button.setAttribute('aria-label', `${reveal ? 'Hide' : 'Show'} ${input.labels[0].textContent.toLowerCase()}`);
    }));
    root.querySelectorAll('[data-profile-form]').forEach(form => form.addEventListener('submit', event => {
        if (form.dataset.submitting) { event.preventDefault(); return; }
        form.dataset.submitting = '1'; form.querySelector('[type="submit"]').disabled = true;
    }));
    window.addEventListener('pagehide', clearPreview);
    window.addEventListener('pageshow', () => root.querySelectorAll('[data-profile-form]').forEach(form => { delete form.dataset.submitting; form.querySelector('[type="submit"]').disabled = false; }));
})();
