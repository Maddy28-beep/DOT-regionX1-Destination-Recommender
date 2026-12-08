/*
 * Trip form, "Getting around": shows the Jeepney / Taxi chips or the tour operator note under the chosen
 * transport card, and draws what a sample trip would take in each way of travelling.
 *
 * The speeds, and the overhead of each leg, are read from the page (TransportMode::comparison()) so the
 * cards use the same table the planner times journeys with. A sample is a road distance for each choice of
 * "how far"; the times are rounded to the quarter hour like the planner's own.
 */
(() => {
    'use strict';
    const box = document.querySelector('[data-transport-compare]');
    const form = document.getElementById('planPreferencesForm');
    if (!box || !form) return;

    let modes, samples;
    try {
        modes = JSON.parse(box.dataset.modes);
        samples = JSON.parse(box.dataset.samples);
    } catch (_) { return; }

    const checked = name => form.querySelector(`input[name="${name}"]:checked`);
    const quarter = minutes => Math.max(5, Math.round(minutes / 15) * 15);
    const format = minutes => {
        if (minutes < 60) return `${minutes} min`;
        const hours = Math.floor(minutes / 60), rest = minutes % 60;
        return rest ? `${hours} h ${rest} min` : `${hours} h`;
    };
    const range = (km, mode) => [
        quarter(km / mode.fast * 60 + mode.overhead),
        quarter(km / mode.slow * 60 + mode.overhead),
    ];

    const publicBox = form.querySelector('[data-transport-public]');
    const operatorBox = form.querySelector('[data-transport-operator]');
    const rentalBox = form.querySelector('[data-transport-rental]');
    const title = box.querySelector('[data-compare-title]');
    const cards = box.querySelectorAll('[data-compare-mode]');
    const tip = box.querySelector('[data-compare-tip]');
    // The figures are for one sample trip, so the line under the heading says so ("Neighbouring city · About 55 km" read as a place).
    const names = { near: 'a stop around the city', moderate: 'a stop in a neighbouring town', far: 'a far stop across the region' };

    function chosenMode() {
        const transport = checked('transport_pref')?.value;
        if (transport === 'tour_operator') return 'tour_operator';
        if (transport === 'public') return checked('public_kind')?.value === 'taxi' ? 'taxi' : 'jeep';
        if (transport === 'personal_car' || transport === 'rental_car') return 'personal_car';
        return null;
    }

    function render() {
        const transport = checked('transport_pref')?.value;
        if (publicBox) publicBox.hidden = transport !== 'public';
        if (operatorBox) operatorBox.hidden = transport !== 'tour_operator';
        if (rentalBox) rentalBox.hidden = transport !== 'rental_car';

        const distance = checked('distance_pref')?.value || 'moderate';
        const km = samples[distance] || samples.moderate;
        const mine = chosenMode();
        title.textContent = `Example: ${names[distance] || names.moderate}, about ${km} km from your starting point`;

        cards.forEach(card => {
            const key = card.dataset.compareMode;
            const time = range(km, modes[key]);
            card.classList.toggle('is-yours', key === mine);
            card.querySelector('.pc-option__selected').hidden = key !== mine;
            card.querySelector('.pc-option__name').textContent = key === 'personal_car' && transport === 'rental_car'
                ? 'Rental car' : modes[key].label;
            const from = document.createElement('span');
            from.textContent = format(time[0]);
            const to = document.createElement('span');
            to.textContent = `– ${format(time[1])}`;
            card.querySelector('[data-compare-time]').replaceChildren(from, document.createTextNode(' '), to);
        });

        const own = mine ? range(km, modes[mine]) : null;
        if (own && own[1] >= 180) {
            const car = range(km, modes.personal_car);
            const slower = mine === 'jeep' || mine === 'taxi';
            tip.textContent = `Heads up: with ${modes[mine].label.toLowerCase()} this could take up to ${format(own[1])} one way.`
                + (slower && car[1] < own[1] ? ` A car would take about ${format(car[1])}.` : '')
                + ' We keep each day shorter to fit.';
            tip.hidden = false;
        } else {
            tip.hidden = true;
        }
    }

    form.addEventListener('change', event => {
        if (['transport_pref', 'public_kind', 'distance_pref'].includes(event.target.name)) render();
    });
    render();
})();
