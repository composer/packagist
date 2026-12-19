// Looks up an audit log IP when an auditor asks for it, as IPinfo rate limits the lookups
document.addEventListener('click', async function (e) {
    const button = e.target.closest('[data-ip-info-url]');
    if (!button) {
        return;
    }

    const url = button.dataset.ipInfoUrl;
    // The IP is shown twice per row, in a column and under the details on small screens
    const buttons = document.querySelectorAll(`[data-ip-info-url="${CSS.escape(url)}"]`);
    buttons.forEach((el) => { el.disabled = true; });

    let text;
    try {
        const response = await fetch(url, {headers: {Accept: 'application/json'}, credentials: 'same-origin'});
        if (!response.ok) {
            throw new Error(response.statusText);
        }
        const {location} = await response.json();
        text = location ? `(${[location.country, location.asName].filter(Boolean).join(', ')})` : '(unknown)';
    } catch {
        buttons.forEach((el) => { el.disabled = false; el.title = 'The lookup failed, try again'; });

        return;
    }

    buttons.forEach((el) => {
        el.nextElementSibling.textContent = text;
        el.remove();
    });
});
