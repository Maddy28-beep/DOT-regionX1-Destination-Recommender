/*
 * Trip form, "Where are you traveling from?": country, province and city are typed, and the matching names show from the first letter.
 *
 * Country and province stay real selects (marked data-enhanced, so the shared dropdown in app.js leaves them alone). A text box stands in front of
 * each one and only sets its value, so every other script and the server see the same field as before. Without this script they are plain selects.
 *
 * The city suggestions are the places of the chosen Philippine province. Another country keeps a plain text box for the city. The server checks
 * the city against the same list (App\Support\Geo\PhCities).
 */
(() => {
    'use strict';
    const city = document.querySelector('[data-origin-city]');
    const country = document.getElementById('visitor_origin_country');
    const province = document.querySelector('[data-origin-province]');
    const source = city?.dataset.cities;
    if (!city || !country || !province || !source) return;

    const key = text => String(text).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim()
        .replace(/\bsto\b/g, 'santo').replace(/\bsta\b/g, 'santa').replace(/^city of | city$/g, '');
    const distance = (a, b) => {
        let row = [...Array(b.length + 1).keys()];
        for (let i = 1; i <= a.length; i++) {
            const next = [i];
            for (let j = 1; j <= b.length; j++) next[j] = Math.min(row[j] + 1, next[j - 1] + 1, row[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
            row = next;
        }
        return row[b.length];
    };

    /**
     * Suggestions under a text box.
     *   names()  the names to choose from; none = the box stays a plain text box
     *   start()  the names offered before anything is typed; the rest show while typing, so nobody scrolls a long list
     *   other()  { another way to write it, as a key(): listed name }
     *   ready()  a promise when the names still have to be loaded
     *   picked(name)  after a listed name was chosen; empty string = nothing listed
     */
    function suggest(input, { id, label, names, start, other, ready, picked, unknown }) {
        let shown = [];
        let active = -1;
        const exact = text => { const typed = key(text); const wanted = key(other()[typed] || typed); return wanted === '' ? null : names().find(name => key(name) === wanted) || null; };
        /* First the names that start with what was typed, then those with a word that starts with it, then those that contain it. */
        const find = text => {
            const wanted = key(text);
            if (wanted === '') return names();
            const sure = exact(text);
            const also = Object.entries(other()).filter(([old]) => old.startsWith(wanted)).map(([, name]) => name);
            const rank = name => { const k = key(name); return name === sure ? -1 : k.startsWith(wanted) ? 0 : k.includes(' ' + wanted) || also.includes(name) ? 1 : k.includes(wanted) ? 2 : 9; };
            return names().map(name => [rank(name), name]).filter(([r]) => r < 9).sort((a, b) => a[0] - b[0] || a[1].localeCompare(b[1])).map(([, name]) => name);
        };
        /* The nearest spelling, for a typing mistake such as "Davo City". */
        const nearest = text => {
            const wanted = key(text);
            const best = names().map(name => [distance(wanted, key(name)), name]).sort((a, b) => a[0] - b[0])[0];
            return best && best[0] <= (wanted.length > 5 ? 2 : 1) ? best[1] : null;
        };

        const list = document.createElement('ul');
        list.id = id + '-list';
        list.className = 'pc-city-list';
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', label);
        list.hidden = true;
        const note = document.createElement('p');
        note.id = id + '-note';
        note.className = 'pc-hint pc-city-note';
        note.setAttribute('role', 'status');
        note.hidden = true;
        input.after(list, note);
        Object.entries({ role: 'combobox', 'aria-autocomplete': 'list', 'aria-controls': list.id, 'aria-describedby': note.id, 'aria-expanded': 'false', autocomplete: 'off', spellcheck: 'false' })
            .forEach(([name, value]) => input.setAttribute(name, value));

        const close = () => { list.hidden = true; active = -1; input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); };
        const say = (...parts) => { note.replaceChildren(...parts); note.hidden = false; input.setAttribute('aria-invalid', 'true'); };
        const quiet = () => { note.replaceChildren(); note.hidden = true; input.removeAttribute('aria-invalid'); };
        const choose = name => { input.value = name; close(); quiet(); picked(name); };
        const mark = index => {
            active = index;
            [...list.children].forEach((item, i) => item.setAttribute('aria-selected', String(i === index)));
            const item = list.children[index];
            if (item) { input.setAttribute('aria-activedescendant', item.id); list.scrollTop = Math.max(0, item.offsetTop - 60); } else input.removeAttribute('aria-activedescendant');
        };
        /* entered: the box was just entered. Nothing typed yet, or a chosen name still in it: the first names are offered. */
        const open = entered => {
            const typed = input.value.trim();
            const chosen = entered && names().includes(typed) ? typed : null;
            shown = chosen || typed === '' ? start() : find(typed);
            if (!shown.length && typed !== '') { const guess = nearest(typed); shown = guess ? [guess] : []; }
            if (!shown.length) { close(); return; }
            list.replaceChildren(...shown.map((name, i) => {
                const item = document.createElement('li');
                item.id = id + '-' + i;
                item.setAttribute('role', 'option');
                item.textContent = name;
                return item;
            }));
            Object.assign(list.style, { left: input.offsetLeft + 'px', top: input.offsetTop + input.offsetHeight + 4 + 'px', width: input.offsetWidth + 'px' });
            list.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            mark(chosen ? shown.indexOf(chosen) : typed === '' ? -1 : 0);
        };
        const begin = entered => { const wait = ready?.(); if (wait) wait.then(() => { if (document.activeElement === input && list.hidden) open(entered); }); else open(entered); };
        /* Leaving the box: the listed spelling when there is no doubt which name is meant, else a question. */
        const settle = () => {
            close();
            quiet();
            const typed = input.value.trim();
            if (typed === '' || !names().length) { picked(typed); return; }
            const hits = find(typed);
            const sure = exact(typed) || (hits.length === 1 && key(typed).length >= 3 ? hits[0] : null);
            if (sure) { choose(sure); return; }
            picked('');
            const guess = hits.length ? null : nearest(typed);
            if (!guess) { say(unknown); return; }
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = guess;
            button.addEventListener('click', () => choose(guess));
            say('Did you mean ', button, '?');
        };

        input.addEventListener('focus', () => { input.select(); begin(true); });
        input.addEventListener('click', () => { if (list.hidden) begin(true); });
        input.addEventListener('input', event => { if (event.detail !== 'picked') { quiet(); if (document.activeElement === input) begin(false); } });
        input.addEventListener('blur', settle);
        input.addEventListener('keydown', event => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                if (list.hidden) begin(true); else mark((active + (event.key === 'ArrowDown' ? 1 : -1) + shown.length) % shown.length);
                event.preventDefault();
            } else if (event.key === 'Enter' && !list.hidden) {
                event.preventDefault();
                if (active >= 0) choose(shown[active]);
            } else if (event.key === 'Escape' && !list.hidden) {
                event.preventDefault();
                close();
            }
        });
        // Before the box loses focus, so a tap on a name is a choice and not a "left the box".
        list.addEventListener('mousedown', event => event.preventDefault());
        list.addEventListener('click', event => { const item = event.target.closest('li'); if (item) choose(item.textContent); });
        window.addEventListener('resize', close);
        return { close, quiet, say, exact };
    }

    // ---- country and province: a text box in front of the select
    const standIn = (select, { label, placeholder, others, first, unknown }) => {
        const wrapper = document.createElement('span');
        wrapper.className = 'site-dropdown pc-type-select';
        const input = document.createElement('input');
        input.type = 'text';
        input.id = select.id + '_typed';
        input.placeholder = placeholder;
        input.setAttribute('aria-label', label);
        select.before(wrapper);
        wrapper.append(select, input);
        select.classList.add('site-dropdown-native');
        select.tabIndex = -1;
        select.setAttribute('aria-hidden', 'true');
        document.querySelectorAll('label[for="' + select.id + '"]').forEach(item => { item.htmlFor = input.id; });
        const options = [...select.options].filter(option => option.value !== '' && !option.hasAttribute('data-not-offered'));
        const text = () => { const option = select.selectedOptions[0]; return option && option.value !== '' ? option.textContent.trim() : ''; };
        let setting = false;
        const box = suggest(input, {
            id: select.id, label, unknown,
            names: () => options.map(option => option.textContent.trim()),
            start: () => first,
            other: () => others,
            picked: name => {
                const value = options.find(option => option.textContent.trim() === name)?.value || '';
                if (select.value === value) return;
                setting = true;
                select.value = value;
                select.dispatchEvent(new Event('input', { bubbles: true }));
                select.dispatchEvent(new Event('change', { bubbles: true }));
                setting = false;
            },
        });
        // Another script (or the browser, going Back) set the select: the box shows it.
        const show = () => { if (!setting && document.activeElement !== input) { input.value = text(); box.quiet(); } };
        select.addEventListener('change', show);
        window.addEventListener('pageshow', show);
        select.addEventListener('focus', () => input.focus());
        // Continue without an answer: say it here, instead of the browser pointing at the select behind the box.
        select.addEventListener('invalid', event => { event.preventDefault(); input.focus(); box.close(); if (input.value.trim() === '') box.say(unknown); });
        show();
    };
    standIn(country, {
        label: 'Country', placeholder: 'Type your country', first: [], unknown: 'Choose your country from the list.',
        others: { usa: 'United States', us: 'United States', america: 'United States', uk: 'United Kingdom', england: 'United Kingdom', scotland: 'United Kingdom', uae: 'United Arab Emirates', dubai: 'United Arab Emirates', korea: 'South Korea' },
    });
    // Most visitors from the Philippines are travelling from or near Davao Region.
    const home = (() => { try { return JSON.parse(city.closest('[data-origin-field]')?.dataset.regionXiProvinces || '[]'); } catch (_) { return []; } })();
    standIn(province, {
        label: 'Province', placeholder: 'Type your province', first: home, unknown: 'Choose your province from the list.',
        others: { ncr: 'Metro Manila', 'national capital region': 'Metro Manila', manila: 'Metro Manila', 'compostela valley': 'Davao de Oro', comval: 'Davao de Oro', 'north cotabato': 'Cotabato', 'western samar': 'Samar' },
    });

    // ---- city or municipality: the box is the field itself
    let data = null;
    let loading = null;
    const load = () => (loading ??= fetch(source, { credentials: 'same-origin' }).then(r => (r.ok ? r.json() : Promise.reject())).then(json => { data = json; }).catch(() => { loading = null; }));
    const tell = () => { city.dispatchEvent(new CustomEvent('input', { bubbles: true, detail: 'picked' })); city.dispatchEvent(new Event('change', { bubbles: true })); };
    let said = city.value;
    const places = () => (country.value === 'PH' && data ? data.provinces[province.value] || [] : []);
    const place = suggest(city, {
        id: 'origin-city', label: 'Cities and municipalities', unknown: 'Choose a place from the list, or leave it blank.',
        names: places,
        start: places,
        other: () => (data ? { ...data.aliases, ...data.former[province.value] } : {}),
        ready: () => (country.value === 'PH' && !data ? load() : null),
        picked: name => {
            city.setCustomValidity(name === '' && city.value.trim() !== '' ? 'Choose a city or municipality from the list, or leave it blank.' : '');
            if (city.value !== said) { said = city.value; tell(); }
        },
    });
    city.addEventListener('input', event => { if (event.detail !== 'picked') city.setCustomValidity(''); });

    // A city of another province, or of another country, does not stay behind.
    const empty = () => { if (city.value !== '') { city.value = ''; said = ''; tell(); } city.setCustomValidity(''); place.quiet(); place.close(); };
    const keepOnlyOwnCity = () => { if (country.value === 'PH' && province.value !== '' && data && !place.exact(city.value) && !window.isVisitorOriginConfirmed?.()) empty(); };
    province.addEventListener('change', () => { if (data) keepOnlyOwnCity(); else if (country.value === 'PH') load().then(keepOnlyOwnCity); });
    let previousCountry = country.value;
    country.addEventListener('change', () => { if (country.value !== previousCountry) { previousCountry = country.value; empty(); } if (country.value === 'PH') load(); });
    if (country.value === 'PH') load();
})();
