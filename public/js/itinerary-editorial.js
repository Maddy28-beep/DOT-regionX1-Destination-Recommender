// Presentation only: one copy of the existing tools, collapsed on phones.
(() => {
    // The chat widget stays where it is on every page (bottom right); it steps aside only while the map is full screen.
    const widget = document.getElementById('chatbot-widget');
    const side = document.querySelector('.itin-side');
    if (widget && side && window.MutationObserver) {
        const sync = () => { widget.style.visibility = side.classList.contains('has-expanded-map') ? 'hidden' : ''; };
        new MutationObserver(sync).observe(side, { attributes: true, attributeFilter: ['class'] });
        sync();
    }
    const tools = document.querySelector('[data-itinerary-tools]');
    if (!tools) return;
    const phone = window.matchMedia('(max-width:640px)');
    const arrange = () => { tools.open = !phone.matches; };
    arrange();
    phone.addEventListener('change', arrange);
})();
