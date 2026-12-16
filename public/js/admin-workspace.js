(() => {
    const root = document.querySelector('.admin-workspace');
    const toggle = root?.querySelector('[data-admin-collapse]');
    const sidebar = root?.querySelector('#admin-sidebar');
    if (!toggle || !sidebar) return;
    const desktop = window.matchMedia('(min-width: 992px)');
    const update = () => {
        const collapsed = desktop.matches && root.classList.contains('admin-sidebar-collapsed');
        toggle.setAttribute('aria-expanded', String(!collapsed));
        const label = collapsed ? 'Expand sidebar' : 'Collapse sidebar';
        toggle.setAttribute('aria-label', label); toggle.title = label;
        if (desktop.matches) window.bootstrap?.Offcanvas?.getInstance(sidebar)?.hide();
    };
    toggle.addEventListener('click', () => {
        if (!desktop.matches) return;
        root.classList.toggle('admin-sidebar-collapsed'); update();
    });
    desktop.addEventListener('change', update);
    update();
})();
