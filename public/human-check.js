// Only action pages include this helper. The challenge document is loaded on demand.
(() => {
    const dialog = document.getElementById('human-dialog');
    const frameHost = dialog.querySelector('.human-frame');
    let verified = dialog.dataset.verified === 'yes';
    let pending;
    let frame;

    function ensure() {
        if (verified) return Promise.resolve(true);
        if (pending) return pending;
        pending = new Promise(resolve => {
            dialog.addEventListener('close', () => {
                frame.remove();
                frame = null;
                pending = null;
                resolve(verified);
            }, { once: true });
        });
        frame = document.createElement('iframe');
        frame.title = 'Google reCAPTCHA verification';
        frame.referrerPolicy = 'no-referrer';
        frame.src = dialog.dataset.url;
        frameHost.append(frame);
        dialog.showModal();
        return pending;
    }

    window.addEventListener('message', event => {
        if (dialog.open && frame && event.origin === window.location.origin
            && event.source === frame.contentWindow && event.data === 'tracks:human-verified') {
            verified = true;
            dialog.close();
        }
    });

    // Resume through the normal submit path: HTML validation, CSRF, and any
    // destructive-action confirmation still run. Cancel leaves the form intact.
    document.addEventListener('submit', async event => {
        const form = event.target;
        if (verified || !form.matches('form[data-human-check]')) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        if (pending) return;
        const submitter = event.submitter;
        if (await ensure() && form.isConnected) form.requestSubmit(submitter ?? undefined);
    }, true);

    window.tracksHuman = { ensure, forget() { verified = false; } };
})();
