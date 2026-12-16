for (const avatar of document.querySelectorAll('[data-admin-user-avatar]')) {
    const reveal = () => avatar.classList.toggle('is-loaded', avatar.naturalWidth > 0);
    avatar.addEventListener('load', reveal, { once: true });
    if (avatar.complete) reveal();
}
