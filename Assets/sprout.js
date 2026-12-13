(() => {
    // One submit per form: a double tap on a care button posts once. The pressed button stays enabled until the
    // browser has read its value.
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!form.matches?.('.sprout form[method=post]')) return;
        if (form.dataset.busy) {
            event.preventDefault();
            return;
        }
        form.dataset.busy = '1';
        setTimeout(() => form.querySelectorAll('button').forEach(button => { button.disabled = true; }));
    });

    // Coming back through the history cache shows usable forms again.
    addEventListener('pageshow', event => {
        if (!event.persisted) return;
        document.querySelectorAll('.sprout form[data-busy]').forEach(form => {
            delete form.dataset.busy;
            form.querySelectorAll('button').forEach(button => { button.disabled = false; });
        });
    });

    // A re-rendered form with errors puts the cursor on the first field to fix.
    const ready = () => document.querySelector('.sprout [aria-invalid=true]')?.focus();
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ready);
    else ready();
})();
