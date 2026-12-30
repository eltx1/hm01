/*
 * Command palette (Ctrl+K / ⌘K, or "/" outside a field).
 * Pages come from the sidebar the server already rendered for this user, so the
 * palette never shows a page the user cannot open. Publishers and websites come
 * from /search, which applies the same permissions and organization scoping.
 * Remote values are written with textContent only.
 */
const palette = document.querySelector('[data-command-palette]');

if (palette && typeof palette.showModal === 'function') {
    const input = palette.querySelector('[data-command-input]');
    const list = palette.querySelector('[data-command-results]');
    const searchUrl = palette.dataset.searchUrl;
    const triggers = [...document.querySelectorAll('[data-command-open]')];
    const mac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent || '');

    const pages = [];
    const seen = new Set();
    document.querySelectorAll('#control-navigation .navigation-links a').forEach((link) => {
        if (seen.has(link.href)) return;
        seen.add(link.href);
        pages.push({
            group: palette.dataset.labelPages || 'Pages',
            label: (link.querySelector('.navigation-text')?.textContent || link.textContent).trim(),
            hint: link.closest('[data-nav-group]')?.querySelector('.navigation-label span')?.textContent.trim() || '',
            url: link.href,
            icon: link.querySelector('svg'),
        });
    });
    const iconFor = (name) => (name ? palette.querySelector(`template[data-command-icon="${CSS.escape(name)}"]`)?.content.firstElementChild : null);

    let items = [];
    let active = 0;
    let remote = [];
    let timer = null;
    let controller = null;

    const normalize = (value) => String(value || '').toLocaleLowerCase().normalize('NFKD').replace(/[̀-ͯ]/g, '');
    const rank = (item, query) => {
        const label = normalize(item.label);
        if (label.startsWith(query)) return 0;
        if (label.split(/[\s&/·-]+/).some(word => word.startsWith(query))) return 1;
        if (label.includes(query)) return 2;
        if (normalize(item.hint).includes(query)) return 3;
        return -1;
    };

    const render = () => {
        const query = normalize(input.value.trim());
        const local = query
            ? pages.map(page => [page, rank(page, query)]).filter(([, score]) => score >= 0).sort((a, b) => a[1] - b[1]).map(([page]) => page).slice(0, 8)
            : pages.slice(0, 14);
        items = [...local, ...remote];
        active = Math.min(active, Math.max(items.length - 1, 0));
        list.replaceChildren();

        if (items.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'command-palette-empty';
            empty.setAttribute('role', 'presentation');
            empty.textContent = query.length >= 2
                ? (palette.dataset.labelEmpty || 'No matching page, publisher or website.')
                : (palette.dataset.labelHint || 'Type to search.');
            list.append(empty);
            input.removeAttribute('aria-activedescendant');
            return;
        }

        let group = null;
        items.forEach((item, index) => {
            if (item.group !== group) {
                group = item.group;
                const heading = document.createElement('li');
                heading.className = 'command-palette-group';
                heading.setAttribute('role', 'presentation');
                heading.textContent = group;
                list.append(heading);
            }
            const option = document.createElement('li');
            option.className = 'command-palette-item';
            option.id = `command-option-${index}`;
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', String(index === active));
            const link = document.createElement('a');
            link.href = item.url;
            link.tabIndex = -1;
            const icon = item.icon || iconFor(item.iconName);
            if (icon) link.append(icon.cloneNode(true));
            const label = document.createElement('span');
            label.textContent = item.label;
            link.append(label);
            if (item.hint) {
                const hint = document.createElement('small');
                hint.textContent = item.hint;
                link.append(hint);
            }
            link.addEventListener('mousemove', () => select(index, false));
            option.append(link);
            list.append(option);
        });
        input.setAttribute('aria-activedescendant', `command-option-${active}`);
    };

    const select = (index, scroll = true) => {
        if (index === active || items.length === 0) return;
        list.querySelector(`#command-option-${active}`)?.setAttribute('aria-selected', 'false');
        active = (index + items.length) % items.length;
        const option = list.querySelector(`#command-option-${active}`);
        option?.setAttribute('aria-selected', 'true');
        input.setAttribute('aria-activedescendant', `command-option-${active}`);
        if (scroll) option?.scrollIntoView({ block: 'nearest' });
    };

    const fetchRemote = () => {
        const query = input.value.trim();
        window.clearTimeout(timer);
        controller?.abort();
        if (query.length < 2 || !searchUrl) {
            remote = [];
            return;
        }
        timer = window.setTimeout(async () => {
            controller = new AbortController();
            try {
                const response = await window.fetch(searchUrl, {
                    method: 'POST',
                    body: new URLSearchParams({ q: query, _token: document.querySelector('meta[name="csrf-token"]').content }),
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    signal: controller.signal,
                });
                if (!response.ok || input.value.trim() !== query) return;
                const payload = await response.json();
                remote = (Array.isArray(payload.results) ? payload.results : [])
                    .filter(result => typeof result.url === 'string' && result.url.startsWith(window.location.origin))
                    .map(result => ({ group: String(result.group || 'Results'), label: String(result.label || ''), hint: String(result.hint || ''), url: result.url, iconName: String(result.icon || '') }));
                render();
            } catch {
                // Search is an enhancement; page results keep working offline.
            }
        }, 160);
    };

    const open = () => {
        if (palette.open) return;
        input.value = '';
        remote = [];
        active = 0;
        render();
        palette.showModal();
        input.focus();
    };

    triggers.forEach((trigger) => {
        trigger.hidden = false;
        trigger.addEventListener('click', open);
        const kbd = trigger.querySelector('kbd');
        if (kbd && mac) kbd.textContent = '⌘K';
    });

    input.addEventListener('input', () => {
        active = 0;
        remote = [];
        render();
        fetchRemote();
    });

    input.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowDown') { event.preventDefault(); select(active + 1); }
        else if (event.key === 'ArrowUp') { event.preventDefault(); select(active - 1); }
        else if (event.key === 'Home' && event.ctrlKey) { event.preventDefault(); select(0); }
        // A search field's first Escape only clears it; the palette closes at once instead.
        else if (event.key === 'Escape') { event.preventDefault(); palette.close(); }
        else if (event.key === 'Enter') {
            const item = items[active];
            if (!item) return;
            event.preventDefault();
            palette.close();
            window.location.assign(item.url);
        }
    });

    // A click on the backdrop (outside the dialog box) closes it.
    palette.addEventListener('click', (event) => {
        if (event.target === palette) palette.close();
    });

    document.addEventListener('keydown', (event) => {
        const typing = event.target instanceof HTMLElement && (event.target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(event.target.tagName));
        if ((event.key === 'k' || event.key === 'K') && (event.ctrlKey || event.metaKey) && !event.altKey) {
            event.preventDefault();
            if (palette.open) palette.close(); else open();
        } else if (event.key === '/' && !typing && !palette.open && !event.ctrlKey && !event.metaKey && !event.altKey) {
            event.preventDefault();
            open();
        }
    });
}
