// Presentation only: the same sourced suggestions move into a native phone dialog.
(() => {
    const root = document.querySelector('[data-early-arrival-stays]');
    if (!root) return;
    const disclosure = root.querySelector('[data-hotel-disclosure]');
    const trigger = root.querySelector('[data-hotel-trigger]');
    const panel = root.querySelector('[data-hotel-panel]');
    const sheet = root.querySelector('[data-hotel-sheet]');
    if (!sheet || typeof sheet.showModal !== 'function') return;
    root.classList.add('is-enhanced');
    const host = sheet.querySelector('[data-hotel-sheet-body]');
    const closeButton = sheet.querySelector('[data-hotel-close]');
    const anchor = document.createComment('inline hotel suggestions');
    panel.before(anchor);
    document.body.append(sheet);
    const phone = window.matchMedia('(max-width:640px)');
    let previousOverflow = '';
    const close = () => { if (sheet.open) sheet.close(); };
    sheet.addEventListener('close', () => {
        anchor.after(panel);
        document.body.style.overflow = previousOverflow;
        if (phone.matches) trigger.setAttribute('aria-expanded', 'false');
        else trigger.removeAttribute('aria-expanded');
        if (trigger.getClientRects().length) trigger.focus({preventScroll:true});
    });
    trigger.addEventListener('click', event => {
        if (!phone.matches) return;
        event.preventDefault();
        host.append(panel);
        previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        sheet.showModal();
        host.scrollTop = 0;
        trigger.setAttribute('aria-expanded', 'true');
        closeButton.focus({preventScroll:true});
    });
    closeButton.addEventListener('click', close);
    sheet.addEventListener('keydown', event => {
        if (event.key !== 'Tab') return;
        const closedDetails = [...sheet.querySelectorAll('details:not([open])')];
        const controls = [...sheet.querySelectorAll('button:not([disabled]),a[href],summary,[tabindex]:not([tabindex="-1"])')]
            .filter(element => element.getClientRects().length && !closedDetails.some(details => details.contains(element) && details.querySelector('summary') !== element));
        const first = controls[0], last = controls[controls.length - 1];
        if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
        else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    });
    sheet.addEventListener('click', event => {
        const bounds = sheet.getBoundingClientRect();
        if (event.target === sheet && (event.clientY < bounds.top || event.clientY > bounds.bottom || event.clientX < bounds.left || event.clientX > bounds.right)) close();
    });
    const arrange = () => {
        close();
        if (!sheet.open) anchor.after(panel);
        disclosure.open = !phone.matches;
        if (phone.matches) { trigger.setAttribute('aria-haspopup','dialog'); trigger.setAttribute('aria-expanded','false'); }
        else { trigger.removeAttribute('aria-haspopup'); trigger.removeAttribute('aria-expanded'); }
    };
    arrange();
    phone.addEventListener('change', arrange);
    document.addEventListener('click', event => { if (event.target.closest('[data-day-tab]')) close(); });
    window.addEventListener('hashchange', close);
    window.addEventListener('beforeprint', () => { close(); anchor.after(panel); disclosure.open = true; });
    window.addEventListener('afterprint', arrange);
})();
