// The SVG, table and inspector share server-formatted values and coordinates.
// Without JS the chart and daily values table remain available.
document.querySelectorAll('[data-earnings-chart]').forEach((chart) => {
    const canvas = chart.querySelector('[data-chart-canvas]');
    const guide = chart.querySelector('[data-chart-guide]');
    const dot = chart.querySelector('[data-chart-dot]');
    const inspector = chart.querySelector('[data-chart-inspector]');
    const reading = chart.querySelector('[data-chart-reading]');
    const previous = chart.querySelector('[data-chart-previous]');
    const next = chart.querySelector('[data-chart-next]');
    const latest = chart.querySelector('[data-chart-latest]');
    let points;
    try { points = JSON.parse(chart.dataset.points || '[]'); } catch { return; }
    if (!canvas || !inspector || points.length < 2) return;

    const day = new Intl.DateTimeFormat(chart.dataset.locale === 'ar' ? 'ar-EG-u-nu-latn' : 'en-US', {
        month: 'short', day: 'numeric', timeZone: 'UTC',
    });
    const last = points.map(point => point.y !== null).lastIndexOf(true);
    if (last < 0) return;
    const date = reading.querySelector('time');
    const amount = reading.querySelector('strong');
    const status = reading.querySelector('small');
    let selected = last;
    let readout = -1;

    const show = (index, announce = false) => {
        if (index === readout) return;
        readout = index;
        const point = points[index];
        const x = (index / (points.length - 1)) * 100;
        guide.hidden = false;
        guide.style.left = `${x}%`;
        dot.hidden = point.y === null;
        if (!dot.hidden) {
            dot.style.left = `${x}%`;
            dot.style.top = `${point.y}%`;
        }
        reading.setAttribute('aria-live', announce ? 'polite' : 'off');
        date.dateTime = point.d;
        date.textContent = day.format(new Date(`${point.d}T00:00:00Z`));
        amount.textContent = point.value;
        status.textContent = point.status;
        canvas.setAttribute('aria-valuenow', index + 1);
        canvas.setAttribute('aria-valuetext', [date.textContent, point.value, point.status].join(' · '));
    };
    const select = (index, announce = true) => {
        selected = Math.max(0, Math.min(points.length - 1, index));
        previous.setAttribute('aria-disabled', String(selected === 0));
        next.setAttribute('aria-disabled', String(selected === points.length - 1));
        show(selected, announce);
    };
    const indexAt = (event) => {
        const box = canvas.getBoundingClientRect();
        const ratio = Math.min(1, Math.max(0, (event.clientX - box.left) / box.width));
        return Math.round(ratio * (points.length - 1));
    };

    // Keep keyboard and tap selections pinned after moving the mouse away.
    canvas.addEventListener('pointermove', event => {
        if (event.pointerType === 'mouse') show(indexAt(event));
    });
    canvas.addEventListener('pointerleave', () => show(selected));
    canvas.addEventListener('click', event => select(indexAt(event)));
    canvas.addEventListener('keydown', event => {
        const steps = {
            ArrowLeft: selected - 1, ArrowDown: selected - 1,
            ArrowRight: selected + 1, ArrowUp: selected + 1,
            Home: 0, End: points.length - 1, Escape: last,
        };
        if (Object.hasOwn(steps, event.key)) {
            event.preventDefault();
            select(steps[event.key], false);
        }
    });
    previous.addEventListener('click', () => select(selected - 1));
    next.addEventListener('click', () => select(selected + 1));
    latest.addEventListener('click', () => select(last));
    canvas.setAttribute('role', 'slider');
    canvas.setAttribute('aria-valuemin', '1');
    canvas.setAttribute('aria-valuemax', String(points.length));
    select(last, false);
    inspector.hidden = latest.hidden = false;
});
