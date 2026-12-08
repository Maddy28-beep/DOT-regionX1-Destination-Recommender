/*
 * Trip form, Health & access needs: what is ticked or typed there is only used when the consent box is ticked too
 * (TripPlannerController drops it otherwise). Someone who ticks "Mobility difficulty" and goes on would think the plan
 * knows. So, while something is chosen and the box is not ticked:
 *   - a new answer (no health details saved yet): the box becomes required, with a plain message, so the form stops there;
 *   - details already saved: unticking is how they are cleared, so nothing is required; the note says that is what happens.
 * The box is never ticked for the traveller: it is their consent (RA 10173). Without this script the form works as before.
 */
(() => {
    'use strict';
    const label = document.querySelector('[data-health-consent]');
    const consent = label?.querySelector('input[name="health_consent"]');
    const hint = document.querySelector('[data-health-consent-hint]');
    if (!consent || !hint) return;
    const form = consent.form;
    const hadProfile = label.dataset.hadProfile === '1';
    const chosen = () => [...form.querySelectorAll('input[name="health_conditions[]"]')].some(box => box.checked)
        || (form.elements.namedItem('health_other')?.value || '').trim() !== '';
    const update = () => {
        // plan-wizard.js moves the consent box to the end of the folded group; keep the note right under it.
        if (label.nextElementSibling !== hint) label.after(hint);
        const waiting = chosen() && !consent.checked;
        const message = hadProfile
            ? 'Your saved health and access details will be cleared when you create this plan. Tick the box to keep using them.'
            : 'Tick the box above so we can use what you selected. Without it, your plan will not take it into account.';
        consent.required = waiting && !hadProfile;
        consent.setCustomValidity(consent.required ? 'Tick this box so we can use the health and access needs you selected.' : '');
        hint.textContent = waiting ? message : '';
        hint.hidden = !waiting;
    };
    form.addEventListener('change', event => { if (['health_conditions[]', 'health_consent', 'health_other'].includes(event.target.name)) update(); });
    form.addEventListener('input', event => { if (event.target.name === 'health_other') update(); });
    // The box sits in a folded "Health & access needs" group: open it so the browser can point at the box.
    consent.addEventListener('invalid', () => { const group = consent.closest('details'); if (group) group.open = true; });
    update();
})();
