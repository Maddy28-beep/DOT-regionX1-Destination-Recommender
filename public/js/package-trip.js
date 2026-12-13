/*
 * Tour package pages: the running total on the plan form, the numbered map of the stops, and the compare bar on the list.
 * Without this file the form still submits (the server works out the total) and the compare button still works.
 */
(function () {
    function peso(value) { return '₱' + Math.round(value).toLocaleString('en-US'); }

    var form = document.querySelector('[data-package-plan]');
    if (form) {
        var people = form.querySelector('[name="people"]');
        var total = form.querySelector('[data-package-total]');
        var sum = form.querySelector('[data-package-sum]');
        var price = parseFloat(form.dataset.price) || 0;
        var buttons = [].slice.call(form.querySelectorAll('[data-step]'));
        var low = parseInt(people.min, 10), high = parseInt(people.max, 10);

        var update = function () {
            var count = parseInt(people.value, 10);
            var valid = count >= low && count <= high;
            if (total) total.textContent = valid ? peso(price * count) : '—';
            if (sum) sum.textContent = valid ? peso(price) + ' × ' + count : 'Choose ' + low + ' to ' + high + ' people';
            buttons.forEach(function (b) { b.disabled = valid && (b.dataset.step === '1' ? count >= high : count <= low); });
        };
        buttons.forEach(function (b) {
            b.hidden = false;
            b.addEventListener('click', function () {
                var count = parseInt(people.value, 10) || low;
                people.value = Math.min(high, Math.max(low, count + parseInt(b.dataset.step, 10)));
                update();
            });
        });
        people.addEventListener('input', update);
        update();
        // Sent back with something to correct: show the form, not the top of the page.
        var wrong = form.querySelector('[aria-invalid="true"]') || (form.querySelector('.pkg-plan__error') && people);
        if (wrong) {
            var show = function () { form.scrollIntoView({behavior: 'instant', block: 'start'}); wrong.focus({preventScroll: true}); };
            if (document.readyState === 'complete') show(); else window.addEventListener('load', show);
        }
    }

    var canvas = document.querySelector('[data-package-map]');
    if (canvas) {
        var stops = JSON.parse(canvas.dataset.packageMap);
        var draw = function () {
            if (!window.DvoMap) return;
            window.DvoMap.create(canvas, {center: [stops[0].lat, stops[0].lng], zoom: 10}).then(function (map) {
                stops.forEach(function (stop, i) {
                    var dot = window.DvoMap.el('button', 'pkg-map__pin', String(i + 1));
                    dot.type = 'button';
                    dot.setAttribute('aria-label', (i + 1) + '. ' + stop.label);
                    new window.maplibregl.Marker({element: dot}).setLngLat([stop.lng, stop.lat])
                        .setPopup(window.DvoMap.popup(window.DvoMap.el('strong', null, (i + 1) + '. ' + stop.label), 18)).addTo(map);
                });
                var fit = function () { window.DvoMap.fit(map, stops.map(function (s) { return [s.lat, s.lng]; }), {padding: 44}); };
                fit();
                map.once('load', function () {
                    fit();
                    map.addSource('route', {type: 'geojson', data: {type: 'Feature', properties: {}, geometry: {type: 'LineString', coordinates: stops.map(function (s) { return [s.lng, s.lat]; })}}});
                    map.addLayer({id: 'route', type: 'line', source: 'route', paint: {'line-color': '#0b6b4f', 'line-width': 2.5, 'line-dasharray': [1.5, 2]}});
                });
            }).catch(function () { canvas.hidden = true; /* the numbered list under it still names every stop */ });
        };
        if ('IntersectionObserver' in window) {
            new IntersectionObserver(function (entries, observer) {
                if (entries.some(function (e) { return e.isIntersecting; })) { observer.disconnect(); draw(); }
            }, {rootMargin: '400px 0px'}).observe(canvas);
        } else { draw(); }
    }

    var bar = document.querySelector('[data-compare-bar]');
    if (bar) {
        var boxes = [].slice.call(document.querySelectorAll('[data-compare]'));
        var text = bar.querySelector('[data-compare-text]');
        var submit = bar.querySelector('button[type="submit"]');
        var refresh = function () {
            var count = boxes.filter(function (b) { return b.checked; }).length;
            bar.hidden = count === 0;
            text.textContent = count === 1 ? '1 package chosen. Choose 1 or 2 more.' : count + ' packages chosen' + (count === 3 ? ' (the most you can compare)' : '');
            submit.disabled = count < 2;
            boxes.forEach(function (b) { b.disabled = !b.checked && count >= 3; b.closest('label').classList.toggle('is-off', b.disabled); });
        };
        boxes.forEach(function (b) { b.addEventListener('change', refresh); });
        bar.querySelector('[data-compare-clear]').addEventListener('click', function () { boxes.forEach(function (b) { b.checked = false; }); refresh(); });
        window.addEventListener('pageshow', refresh);
        refresh();
    }
})();
