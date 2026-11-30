/*
 * Hover and keyboard read-out for <x-earnings-chart>. The chart itself is a
 * server-rendered SVG; this only shows the value of the day under the pointer.
 */
document.querySelectorAll('[data-earnings-chart]').forEach((chart) => {
    const canvas = chart.querySelector('[data-chart-canvas]');
    const guide = chart.querySelector('[data-chart-guide]');
    const dot = chart.querySelector('[data-chart-dot]');
    const tip = chart.querySelector('[data-chart-tip]');
    let points;
    try { points = JSON.parse(chart.dataset.points || '[]'); } catch { points = []; }
    const top = Number(chart.dataset.top) || 1;
    if (!canvas || points.length < 2) return;

    const money = new Intl.NumberFormat('en-US', { style: 'currency', currency: chart.dataset.currency || 'USD' });
    const arabic = chart.dataset.locale === 'ar';
    const day = new Intl.DateTimeFormat(arabic ? 'ar-EG-u-nu-latn' : 'en-US', { weekday: 'short', month: 'short', day: 'numeric', timeZone: 'UTC' });
    let index = points.length - 1;

    const show = (next) => {
        index = Math.max(0, Math.min(points.length - 1, next));
        const point = points[index];
        const x = (index / (points.length - 1)) * 100;
        guide.hidden = false;
        guide.style.left = `${x}%`;
        tip.hidden = false;
        const date = document.createElement('span');
        date.textContent = day.format(new Date(`${point.d}T00:00:00Z`));
        const value = document.createElement('strong');
        value.textContent = point.v === null ? (chart.dataset.labelNone || 'No data') : money.format(point.v / 100);
        tip.replaceChildren(date, value);
        if (point.e && point.v !== null) {
            const note = document.createElement('small');
            note.textContent = chart.dataset.labelEstimated || 'Estimated';
            tip.append(note);
        }
        tip.style.left = `${x}%`;
        tip.classList.toggle('is-flipped', x > 70);
        tip.classList.toggle('is-start', x < 15);
        if (point.v === null) {
            dot.hidden = true;
        } else {
            dot.hidden = false;
            dot.style.left = `${x}%`;
            dot.style.top = `${100 - (Math.min(point.v, top) / top) * 96}%`;
        }
    };
    const hide = () => { guide.hidden = true; dot.hidden = true; tip.hidden = true; };

    canvas.addEventListener('pointermove', (event) => {
        const box = canvas.getBoundingClientRect();
        show(Math.round(((event.clientX - box.left) / box.width) * (points.length - 1)));
    });
    canvas.addEventListener('pointerleave', hide);
    canvas.addEventListener('focus', () => show(index));
    canvas.addEventListener('blur', hide);
    canvas.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowLeft') { event.preventDefault(); show(index - 1); }
        else if (event.key === 'ArrowRight') { event.preventDefault(); show(index + 1); }
        else if (event.key === 'Home') { event.preventDefault(); show(0); }
        else if (event.key === 'End') { event.preventDefault(); show(points.length - 1); }
        else if (event.key === 'Escape') hide();
    });
});
