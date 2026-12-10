(() => {
    'use strict';
    const root = document.getElementById('planWizard');
    const form = document.getElementById('planPreferencesForm');
    if (!root || !form) return;
    const sections = [...form.querySelectorAll('.plan-section')];
    // A group of radio buttons comes back from namedItem() as a list, not an element, so look at its first one.
    const sectionFor = name => {
        const field = form.elements.namedItem(name);
        return (field && !field.closest ? field[0] : field)?.closest('.plan-section');
    };
    // With trip_location_v2 the block is the trip's start and end; without it, the days and the arrival date.
    const tripWindow = Boolean(form.elements.namedItem('start_at'));
    const basics = sectionFor('travel_days') || sectionFor('start_at');
    const style = sectionFor('travel_type');
    const visit = sectionFor('visitor_type');
    const budget = sectionFor('budget');
    const travel = sectionFor('distance_pref');
    const origin = sectionFor('origin_label');
    const health = sectionFor('health_other');
    const interests = form.querySelector('[name="activities[]"]')?.closest('.plan-section');
    if (![basics, style, visit, budget, travel, origin, health, interests].every(Boolean)) return;
    const actions = form.querySelector('.plan-wizard-actions');
    const nav = root.querySelector('.plan-wizard-steps');
    const panel = root.querySelector('.plan-panel');
    const loading = document.getElementById('planLoading');
    const back = document.getElementById('planBack');
    const next = document.getElementById('planNext');
    // The form's own "Create my itinerary" button: not just the first submit button, which may be the food-reading "That is right".
    const submit = form.querySelector('.plan-submit') || form.querySelector('[type="submit"]');
    const status = document.getElementById('planStepStatus');
    const headings = ['Tell us about your trip.', 'What would you love to do?', 'Where will you rest, and what’s your budget?', 'How far, and how will you travel?'];
    const descriptions = [
        tripWindow
            ? 'Who is coming, your dates, and your starting point.'
            : 'The basics — when you’re coming and who’s coming with you.',
        'Choose the interests you’d like your trip to include.',
        'We picked a budget and a kind of stay for you. Change them if you like, or go straight on.',
        'How far you’d like to explore, and how you’ll get from your starting point.'
    ];
    const steps = headings.map((title, index) => {
        const step = document.createElement('section');
        step.id = `plan-step-${index}`;
        step.className = 'plan-wizard-step';
        step.setAttribute('aria-labelledby', `plan-step-heading-${index}`);
        const heading = document.createElement('h2');
        heading.id = `plan-step-heading-${index}`;
        heading.tabIndex = -1;
        heading.textContent = title;
        const intro = document.createElement('p');
        intro.className = 'plan-step-intro';
        intro.textContent = descriptions[index];
        step.append(heading, intro);
        form.insertBefore(step, actions);
        return step;
    });
    // Who is coming, when, where from, where they start: the order the blocks read in.
    // With the start and end: where from and first visit (in "About you"), who is coming, when it starts and ends, then the pick-up location.
    if (tripWindow) {
        steps[0].classList.add('has-trip-window');
        steps[0].append(visit, style, basics, origin);
    }
    else steps[0].append(style, basics, visit, origin);
    steps[1].append(interests);
    steps[2].append(budget);
    steps[3].append(travel);
    // The purpose of travel is about the traveller, not an interest: it sits with who is coming.
    const purpose = interests.querySelector('.plan-purpose');
    if (purpose) steps[0].insertBefore(purpose, style.nextSibling);
    function optionalGroup(label, fields, target = steps[3]) {
        const options = document.createElement('details');
        options.className = 'plan-optional';
        const summary = document.createElement('summary');
        summary.textContent = label;
        options.append(summary, ...fields);
        // Keep consent after both notes fields in the visual, reading and keyboard order.
        const consent = options.querySelector('.consent-check');
        if (consent) options.append(consent);
        target.append(options);
        // Open only when something in it is already chosen. A radio is chosen when it is checked and is not the blank
        // "No preference" (reading every radio's value used to open the group every time).
        if ([...options.querySelectorAll('input,textarea')].some(el => ['checkbox', 'radio'].includes(el.type) ? el.checked && el.value !== '' : el.value.trim())) options.open = true;
    }
    // Amenities is no longer wrapped in its own optional accordion here: it
    // became a required field (see TripPlannerController::update()) and
    // already lives correctly inside `interests`, appended into steps[1]
    // above -- collapsing a required field behind a closed "optional"
    // disclosure would hide the very thing validation is about to demand.
    // The travel-time comparison is long on a phone: its heading stays, the figures fold behind a button.
    const compare = form.querySelector('[data-transport-compare]');
    if (compare) {
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'pc-compare__toggle';
        toggle.setAttribute('aria-expanded', 'false');
        toggle.textContent = 'Show travel times';
        toggle.addEventListener('click', () => {
            const open = compare.classList.toggle('is-open');
            toggle.setAttribute('aria-expanded', String(open));
            toggle.textContent = open ? 'Hide travel times' : 'Show travel times';
        });
        compare.querySelector('.pc-compare__head').after(toggle);
    }
    optionalGroup('Health & access needs · optional', [health, form.querySelector('#accessibility_notes').closest('.field')]);
    // Food you would like and Food restrictions stay out of this group: a dietary need must be visible, not folded away.
    optionalGroup('More preferences · amenities · optional', [...interests.querySelectorAll('.pc-amenities')], steps[1]);
    sections.forEach(section => section.classList.add('plan-section-group'));
    // Move the original elements rather than cloning them: names, values,
    // address-picker listeners and health consent all retain their behavior.
    root.classList.add('is-wizard');
    nav.hidden = false;
    status.hidden = false;
    form.noValidate = true;
    // The first block is long, so it is shown as two screens of the same element: who is travelling, then when and where from.
    // Nothing moves and no id changes, so every field, style and listener that looks for #plan-step-0 still finds it.
    const firstPage = [visit, style, purpose].filter(Boolean);
    const secondPage = [basics, origin];
    const pages = [
        {step: steps[0], blocks: firstPage, heading: 'Tell us about you.', intro: 'Where you are from, who is coming, and why you are visiting.'},
        {step: steps[0], blocks: secondPage, heading: 'When and where does your trip start?', intro: tripWindow ? 'Your dates and the place you will start from.' : 'When you arrive and where you will start each day.'},
        {step: steps[1], heading: headings[1], intro: descriptions[1]},
        {step: steps[2], heading: headings[2], intro: descriptions[2]},
        {step: steps[3], heading: headings[3], intro: descriptions[3]}
    ];
    const pageOf = field => {
        const step = field.closest('.plan-wizard-step');
        const index = pages.findIndex(page => page.step === step && (!page.blocks || page.blocks.some(block => block.contains(field))));
        return index < 0 ? Math.max(0, steps.indexOf(step)) : index;
    };
    const fieldsOf = page => [...(page.blocks ? page.blocks.flatMap(block => [...block.querySelectorAll('input,select,textarea')]) : page.step.querySelectorAll('input,select,textarea'))];
    const last = pages.length - 1;
    let current = 0;
    let busy = false;
    function show(index, focus = false) {
        if (root.hasAttribute('data-origin-pending')) index = 0;
        const stepChanged = current !== index;
        current = index;
        const page = pages[index];
        const pending = root.hasAttribute('data-origin-pending');
        page.step.querySelector('h2').textContent = pending ? 'Where are you traveling from?' : page.heading;
        page.step.querySelector('.plan-step-intro').textContent = pending ? 'Choose one to get started.' : page.intro;
        steps.forEach(step => { step.hidden = step !== page.step; });
        root.querySelectorAll('.plan-side__checklist--trip [data-page]').forEach(item => item.toggleAttribute('data-page-hidden', Number(item.dataset.page) !== index));
        [...firstPage, ...secondPage].forEach(block => block.toggleAttribute('data-page-hidden', !page.blocks || !page.blocks.includes(block)));
        nav.querySelectorAll('[data-plan-step]').forEach((button, i) => {
            button.classList.toggle('is-complete', i < index);
            if (i === index) button.setAttribute('aria-current', 'step');
            else button.removeAttribute('aria-current');
        });
        back.hidden = index === 0;
        next.hidden = index === last;
        submit.hidden = index !== last;
        next.textContent = ['Next: dates & start →', 'Next: your interests →', 'Next: stay & budget →', 'Next: getting around →'][index] || 'Next →';
        status.textContent = `Step ${index + 1} of ${pages.length}`;
        if (stepChanged) document.dispatchEvent(new CustomEvent('davo:planner-step-change'));
        saveDraft();
        if (focus) {
            page.step.querySelector('h2').focus({preventScroll: true});
            nav.scrollIntoView({block: 'start'});
        }
    }
    function validate(indices) {
        for (const index of indices) {
            const invalid = fieldsOf(pages[index]).find(el => !el.checkValidity());
            if (invalid) {
                show(index);
                const details = invalid.closest('details');
                if (details) details.open = true;
                invalid.reportValidity();
                return false;
            }
        }
        return true;
    }
    async function advance(target) {
        if (window.confirmVisitorOrigin && !await window.confirmVisitorOrigin()) { show(0); return; }
        if (validate(Array.from({length: target}, (_, i) => i))) show(target, true);
    }
    next.addEventListener('click', () => advance(current + 1));
    back.addEventListener('click', () => show(current - 1, true));
    nav.querySelectorAll('[data-plan-step]').forEach(button => button.addEventListener('click', () => {
        const target = Number(button.dataset.planStep);
        if (target <= current) show(target, true);
        else advance(target);
    }));
    const errorBox = document.createElement('div');
    errorBox.className = 'alert alert-error';
    errorBox.setAttribute('role', 'alert');
    errorBox.tabIndex = -1;
    errorBox.hidden = true;
    form.prepend(errorBox);
    function resetLoading() {
        busy = false;
        root.classList.remove('is-building');
        panel.hidden = resumePending;
        nav.hidden = resumePending;
        loading.hidden = true;
        document.dispatchEvent(new CustomEvent('davo:itinerary-building-stop'));
        loading.classList.remove('is-ready', 'is-finishing');
        loading.style.removeProperty('--plan-progress');
        document.getElementById('planLoadingTitle').textContent = 'I’m putting your trip together.';
        document.getElementById('planLoadingStatus').textContent = 'Building your itinerary…';
    }
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        if (current < last) { await advance(current + 1); return; }
        if (window.confirmVisitorOrigin && !await window.confirmVisitorOrigin()) { show(0, true); return; }
        if (busy) return;
        if (!validate(pages.map((_, i) => i))) return;
        // Typed food restrictions are read back and confirmed first (partials/plan-food-restrictions.blade.php).
        if (window.confirmFoodReading && !await window.confirmFoodReading()) { show(pageOf(document.getElementById('food-restrictions'))); return; }
        busy = true;
        errorBox.hidden = true;
        root.classList.add('is-building');
        panel.hidden = true;
        nav.hidden = true;
        loading.hidden = false;
        document.dispatchEvent(new CustomEvent('davo:itinerary-building'));
        document.getElementById('planLoadingTitle').textContent = 'I’m putting your trip together.';
        loading.focus();
        loading.scrollIntoView({block: 'start'});
        try {
            const response = await fetch(form.action, {
                method: 'POST', body: new FormData(form),
                headers: {Accept: 'application/json'}, credentials: 'same-origin'
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) {
                resetLoading();
                const errors = data.errors || {};
                const field = [...form.elements].find(el => Object.keys(errors).some(key => key.split('.')[0] === el.name.replace(/\[\]$/, '')));
                if (field) {
                    show(pageOf(field));
                    const details = field.closest('details');
                    if (details) details.open = true;
                }
                errorBox.textContent = response.status === 422
                    ? Object.values(errors).flat().join(' ') || 'Please check your answers.'
                    : response.status === 419 ? 'Your session expired. Refresh the page before trying again.'
                    : 'We could not finish your request. Your answers are still here; please try again.';
                errorBox.hidden = false;
                errorBox.focus();
                return;
            }
            if (!data.redirect || new URL(data.redirect, location.href).origin !== location.origin) throw new Error('Invalid response');
            clearDraft();
            draftDirty = false;
            loading.classList.add('is-ready');
            document.getElementById('planLoadingTitle').textContent = 'Your itinerary is ready';
            document.getElementById('planLoadingStatus').textContent = 'Opening your itinerary…';
            location.assign(data.redirect);
        } catch (_) {
            resetLoading();
            errorBox.textContent = 'Connection interrupted. Your answers are still here. Check your connection before trying again.';
            errorBox.hidden = false;
            errorBox.focus();
        }
    });
    // Only low-sensitivity trip choices are persisted. Never serialize the form wholesale.
    const draftKey = `dvo-plan-draft-v2:${root.dataset.draftOwner}`;
    const draftNames = ['travel_days', 'travel_type', 'visitor_type', 'budget', 'accommodation_pref', 'resort_setting', 'distance_pref', 'transport_pref', 'public_kind', 'activities[]', 'amenities[]'];
    const draftFields = [...form.elements].filter(el => draftNames.includes(el.name));
    let draftDirty = false;
    let resumePending = false;
    const resume = document.getElementById('planResume');
    let draft = null;
    function clearDraft() { try { localStorage.removeItem(draftKey); } catch (_) {} }
    function saveDraft() {
        if (!draftDirty || resumePending || busy) return;
        const values = {};
        draftNames.forEach(name => {
            values[name] = draftFields.filter(el => el.name === name && (!['checkbox', 'radio'].includes(el.type) || el.checked)).map(el => el.value);
        });
        try { localStorage.setItem(draftKey, JSON.stringify({savedAt: Date.now(), step: current, pages: pages.length, values})); } catch (_) {}
    }
    form.addEventListener('input', event => { if (draftFields.includes(event.target)) { draftDirty = true; saveDraft(); } });
    form.addEventListener('change', event => { if (draftFields.includes(event.target)) { draftDirty = true; saveDraft(); } });
    try {
        const stored = JSON.parse(localStorage.getItem(draftKey));
        if (stored && Number.isFinite(stored.savedAt) && Date.now() - stored.savedAt < 7 * 86400000 && stored.values &&
            draftNames.every(name => Array.isArray(stored.values[name]) && stored.values[name].every(value => typeof value === 'string'))) draft = stored;
        else clearDraft();
    } catch (_) { clearDraft(); }
    function leaveResume() {
        resumePending = false;
        resume.hidden = true;
        root.classList.remove('has-resume');
        nav.hidden = false;
        panel.hidden = false;
    }
    document.getElementById('planResumeContinue').addEventListener('click', () => {
        if (!draft) return;
        // Old drafts combined frequent visitors and residents. Keep their familiar-visitor meaning outside Region XI.
        const residentChoice = form.querySelector('[data-resident-choice]');
        if (residentChoice && draft.values.visitor_type.includes('Regular / Local')) {
            draft.values.visitor_type = [residentChoice.disabled ? 'Returning Visitor' : residentChoice.value];
        }
        draftFields.forEach(el => {
            const values = draft.values[el.name];
            if (el.type === 'checkbox' || el.type === 'radio') el.checked = values.includes(el.value);
            else if (values.length && (el.tagName !== 'SELECT' || [...el.options].some(option => option.value === values[0]))) el.value = values[0];
            el.dispatchEvent(new Event('change', {bubbles: true}));
        });
        leaveResume();
        draftDirty = true;
        // A draft saved before the first block became two screens counts four steps: everything after the first moves on by one.
        const saved = Number.isInteger(draft.step) ? (draft.pages === pages.length || draft.step < 1 ? draft.step : draft.step + 1) : 0;
        // The draft never keeps the purpose of the trip (it can be sensitive), dates or the pick-up, so open the first step
        // that still has a required answer missing instead of a later one that Next would send back from.
        // (validity is read, not checkValidity(), which would fire "invalid" and open the date picker.)
        const gap = [...form.elements].find(el => el.willValidate && !el.validity.valid && !el.closest('[data-origin-field]'));
        const gapPage = gap ? pageOf(gap) : -1;
        const target = gapPage >= 0 && gapPage < saved ? gapPage : saved;
        show(Math.max(0, Math.min(last, target)), true);
        draft = null;
    });
    document.getElementById('planResumeDiscard').addEventListener('click', () => {
        clearDraft();
        draft = null;
        draftDirty = false;
        leaveResume();
        show(0, true);
    });
    window.addEventListener('pageshow', () => {
        resetLoading();
        show(current);
    });
    const errors = window.planWizardErrors || [];
    const badField = [...form.elements].find(el => errors.some(key => key.split('.')[0] === el.name.replace(/\[\]$/, '')));
    if (badField) {
        const details = badField.closest('details');
        if (details) details.open = true;
        show(pageOf(badField));
        badField.setAttribute('aria-invalid', 'true');
    } else show(0);
    function offerResume() {
        if (!draft || errors.length || root.hasAttribute('data-origin-pending')) return;
        resumePending = true;
        resume.hidden = false;
        root.classList.add('has-resume');
        nav.hidden = true;
        panel.hidden = true;
        const summary = document.getElementById('planResumeSummary');
        const days = Number(draft.values.travel_days[0]);
        const parts = [days >= 1 && days <= 30 ? `${days} ${days === 1 ? 'day' : 'days'}` : '', draft.values['activities[]'].slice(0, 2).join(' · '), draft.values.budget[0]];
        parts.forEach((text, index) => {
            const item = summary.children[index];
            item.lastElementChild.textContent = text;
            item.hidden = !text;
        });
    }
    offerResume();
    document.addEventListener('visitor-origin-confirmed', () => { show(0); offerResume(); });
    document.addEventListener('visitor-origin-invalidated', () => {
        if (resumePending) leaveResume();
        show(0, true);
    });
})();
