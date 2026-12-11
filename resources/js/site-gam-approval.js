// Website approval progress: refreshes the server-rendered panel while the GAM setup runs.
const ACTIVE = new Set(['QUEUED', 'RUNNING']);

function watch(panel) {
    let delay = 4000;
    const tick = async () => {
        if (!ACTIVE.has(panel.dataset.status)) return;
        try {
            const response = await fetch(panel.dataset.url, { headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            if (!response.ok) throw new Error(String(response.status));
            const template = document.createElement('template');
            template.innerHTML = (await response.text()).trim();
            const next = template.content.querySelector('[data-gam-approval-progress]');
            if (!next) throw new Error('missing panel');
            if (!ACTIVE.has(next.dataset.status)) {
                // The site status and its decision forms changed too: reload the whole page once.
                window.location.reload();
                return;
            }
            panel.replaceWith(next);
            panel = next;
            delay = 4000;
        } catch {
            delay = Math.min(delay * 2, 60000);
        }
        window.setTimeout(tick, delay);
    };
    window.setTimeout(tick, delay);
}

document.querySelectorAll('[data-gam-approval-progress]').forEach(watch);

// Delegated so the copy button keeps working after the panel is replaced.
document.addEventListener('click', async (event) => {
    const button = event.target.closest?.('[data-gam-copy]');
    if (!button) return;
    const target = document.getElementById(button.dataset.gamCopy);
    if (!target) return;
    const original = button.textContent;
    try {
        await navigator.clipboard.writeText(target.textContent.trim());
        button.textContent = button.dataset.copiedLabel || 'Copied';
    } catch {
        const range = document.createRange();
        range.selectNodeContents(target);
        window.getSelection()?.removeAllRanges();
        window.getSelection()?.addRange(range);
    }
    window.setTimeout(() => { button.textContent = original; }, 1800);
});
