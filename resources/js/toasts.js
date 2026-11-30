/* Flash confirmations appear as toasts. Errors stay inline on the page. */
document.querySelectorAll('[data-toast]').forEach((toast) => {
    const dismiss = () => {
        toast.classList.add('is-leaving');
        window.setTimeout(() => toast.remove(), 180);
    };
    toast.querySelector('[data-toast-close]')?.addEventListener('click', dismiss);
    // Keep toasts that carry a reference until the user closes them.
    if (toast.querySelector('small')) return;
    let timer = window.setTimeout(dismiss, 7000);
    toast.addEventListener('mouseenter', () => window.clearTimeout(timer));
    toast.addEventListener('focusin', () => window.clearTimeout(timer));
    toast.addEventListener('mouseleave', () => { timer = window.setTimeout(dismiss, 3000); });
});
