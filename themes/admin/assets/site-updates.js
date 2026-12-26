// Administration -> Updates with several sites: brings their databases up to
// date one after another, each in a request of its own. Without this script
// every site has its button, and cron does the rest.
document.addEventListener('DOMContentLoaded', async () => {
    const box = document.querySelector('[data-site-updates]');
    if (!box) {
        return;
    }

    const forms = [...box.querySelectorAll('form[data-site-update]')];
    if (forms.length > 0) {
        // Its number is out of date from the first site on; the rows say it all.
        box.querySelector('[data-site-open]')?.remove();
    }

    const show = (cell, text, kind, detail = '') => {
        const badge = document.createElement('span');
        badge.className = 'badge badge-' + kind;
        badge.textContent = text;
        cell.replaceChildren(badge);
        if (detail) {
            const small = document.createElement('small');
            small.textContent = detail;
            cell.append(document.createElement('br'), small);
        }
    };

    for (const form of forms) {
        const cell = form.closest('tr').querySelector('[data-site-state]');
        const button = form.querySelector('button');
        button.disabled = true;
        show(cell, box.dataset.labelRunning, 'pending');

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: { Accept: 'application/json' },
            });
            const result = await response.json();
            if (result.ok) {
                show(cell, box.dataset.labelDone, 'enabled');
                form.remove();
                continue;
            }
            show(cell, box.dataset.labelFailed, 'incompatible', result.message || box.dataset.noAnswer);
        } catch {
            show(cell, box.dataset.labelFailed, 'incompatible', box.dataset.noAnswer);
        }
        button.disabled = false;
    }
});
