/*
 * Trip form, "City or municipality": suggests the places of the chosen Philippine province while the visitor types, so the name is
 * picked and not spelled. Another country keeps a plain text box. If the list cannot be loaded the box is plain too, and the server checks it
 * against the same list (App\Support\Geo\PhCities).
 */
(() => {
    'use strict';
    const city = document.querySelector('[data-origin-city]');
    const country = document.getElementById('visitor_origin_country');
    const province = document.querySelector('[data-origin-province]');
    const source = city?.dataset.cities;
    if (!city || !country || !province || !source) return;

    let data = null;
    let loading = null;
    let shown = [];
    let active = -1;
    let previousCountry = country.value;

    const key = text => String(text).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim()
        .replace(/\bsto\b/g, 'santo').replace(/\bsta\b/g, 'santa').replace(/^city of | city$/g, '');
    const places = () => (country.value === 'PH' && data ? data.provinces[province.value] || [] : []);
    const load = () => (loading ??= fetch(source, { credentials: 'same-origin' }).then(r => (r.ok ? r.json() : Promise.reject())).then(json => { data = json; }).catch(() => { loading = null; }));
    const exact = text => { const wanted = key(data?.aliases[key(text)] || text); return wanted === '' ? null : places().find(name => key(name) === wanted) || null; };

    /* Names that start with what was typed, then names with a word that starts with it, then names that contain it. */
    const find = text => {
        const wanted = key(text);
        if (wanted === '') return places();
        const rank = name => { const k = key(name); return k.startsWith(wanted) ? 0 : k.includes(' ' + wanted) ? 1 : k.includes(wanted) ? 2 : 9; };
        const alias = exact(text);
        const hits = places().map(name => [name === alias ? -1 : rank(name), name]).filter(([r]) => r < 9);
        return hits.sort((a, b) => a[0] - b[0] || a[1].localeCompare(b[1])).map(([, name]) => name);
    };
    const distance = (a, b) => {
        let row = [...Array(b.length + 1).keys()];
        for (let i = 1; i <= a.length; i++) {
            const next = [i];
            for (let j = 1; j <= b.length; j++) next[j] = Math.min(row[j] + 1, next[j - 1] + 1, row[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
            row = next;
        }
        return row[b.length];
    };
    /* The nearest spelling, for a typing mistake such as "Davo City". */
    const nearest = text => {
        const wanted = key(text);
        const best = places().map(name => [distance(wanted, key(name)), name]).sort((a, b) => a[0] - b[0])[0];
        return best && best[0] <= (wanted.length > 5 ? 2 : 1) ? best[1] : null;
    };

    const list = document.createElement('ul');
    list.id = 'origin-city-list';
    list.className = 'pc-city-list';
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', 'Cities and municipalities');
    list.hidden = true;
    const note = document.createElement('p');
    note.className = 'pc-hint pc-city-note';
    note.id = 'origin-city-note';
    note.setAttribute('role', 'status');
    note.hidden = true;
    city.after(list, note);
    city.setAttribute('role', 'combobox');
    city.setAttribute('aria-autocomplete', 'list');
    city.setAttribute('aria-controls', list.id);
    city.setAttribute('aria-describedby', note.id);
    city.setAttribute('aria-expanded', 'false');

    const close = () => { list.hidden = true; active = -1; city.setAttribute('aria-expanded', 'false'); city.removeAttribute('aria-activedescendant'); };
    const clearNote = () => { note.hidden = true; note.textContent = ''; city.setCustomValidity(''); city.removeAttribute('aria-invalid'); };
    const choose = name => {
        city.value = name;
        close();
        clearNote();
        city.dispatchEvent(new CustomEvent('input', { bubbles: true, detail: 'picked' }));
        city.dispatchEvent(new Event('change', { bubbles: true }));
    };
    const mark = index => {
        active = index;
        [...list.children].forEach((item, i) => item.setAttribute('aria-selected', String(i === index)));
        const item = list.children[index];
        if (item) { city.setAttribute('aria-activedescendant', item.id); item.scrollIntoView({ block: 'nearest' }); } else city.removeAttribute('aria-activedescendant');
    };
    const open = () => {
        shown = find(city.value);
        if (!shown.length && city.value.trim() !== '') { const guess = nearest(city.value); shown = guess ? [guess] : []; }
        if (!shown.length) { close(); return; }
        list.replaceChildren(...shown.map((name, i) => {
            const item = document.createElement('li');
            item.id = 'origin-city-' + i;
            item.setAttribute('role', 'option');
            item.textContent = name;
            return item;
        }));
        Object.assign(list.style, { left: city.offsetLeft + 'px', top: city.offsetTop + city.offsetHeight + 4 + 'px', width: city.offsetWidth + 'px' });
        list.hidden = false;
        list.scrollTop = 0;
        city.setAttribute('aria-expanded', 'true');
        mark(city.value.trim() === '' ? -1 : 0);
    };
    /* Leaving the box: the listed spelling when there is no doubt which place is meant, else a question. */
    const settle = () => {
        close();
        clearNote();
        const typed = city.value.trim();
        if (typed === '' || !places().length) return;
        const hits = find(typed);
        const sure = exact(typed) || (hits.length === 1 && key(typed).length >= 3 ? hits[0] : null);
        if (sure) { if (city.value !== sure) choose(sure); return; }
        city.setCustomValidity('Choose a city or municipality from the list, or leave it blank.');
        city.setAttribute('aria-invalid', 'true');
        const guess = hits.length ? null : nearest(typed);
        note.hidden = false;
        if (guess) {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = guess;
            button.addEventListener('click', () => choose(guess));
            note.replaceChildren('Did you mean ', button, '?');
        } else note.textContent = 'Choose a place from the list, or leave it blank.';
    };

    const start = () => { if (country.value === 'PH') load().then(() => { if (document.activeElement === city && list.hidden) open(); }); };
    city.addEventListener('focus', () => { if (data) open(); else start(); });
    city.addEventListener('click', () => { if (data && list.hidden) open(); });
    city.addEventListener('input', event => {
        if (event.detail === 'picked') return;
        clearNote();
        if (document.activeElement === city) { if (data) open(); else start(); }
    });
    city.addEventListener('blur', settle);
    city.addEventListener('keydown', event => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            if (list.hidden) { if (data) open(); } else mark((active + (event.key === 'ArrowDown' ? 1 : -1) + shown.length) % shown.length);
            if (!list.hidden) event.preventDefault();
        } else if (event.key === 'Enter' && !list.hidden && active >= 0) {
            event.preventDefault();
            choose(shown[active]);
        } else if (event.key === 'Escape' && !list.hidden) {
            event.preventDefault();
            close();
        }
    });
    // Before the box loses focus, so a tap on a name is a choice and not a "left the box".
    list.addEventListener('pointerdown', event => event.preventDefault());
    list.addEventListener('click', event => { const item = event.target.closest('li'); if (item) choose(item.textContent); });

    // A city of another province, or of another country, does not stay behind.
    const empty = () => { if (city.value !== '') { city.value = ''; city.dispatchEvent(new CustomEvent('input', { bubbles: true, detail: 'picked' })); } clearNote(); close(); };
    const keepOnlyOwnCity = () => { if (country.value === 'PH' && province.value !== '' && data && !exact(city.value) && !window.isVisitorOriginConfirmed?.()) empty(); };
    province.addEventListener('change', () => { start(); if (data) keepOnlyOwnCity(); else if (country.value === 'PH') load().then(keepOnlyOwnCity); });
    country.addEventListener('change', () => { if (country.value !== previousCountry) { previousCountry = country.value; empty(); } start(); });
    window.addEventListener('resize', close);
    start();
})();
