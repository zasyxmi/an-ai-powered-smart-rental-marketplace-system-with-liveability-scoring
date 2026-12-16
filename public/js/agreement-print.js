(() => {
    document.querySelectorAll('[data-print-agreement]').forEach(button => {
        button.addEventListener('click', () => window.print());
    });
})();
