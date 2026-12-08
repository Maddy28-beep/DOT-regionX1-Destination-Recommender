/*
 * Itinerary page: the Day 1 / Day 2 / ... tabs, and the map beside them that follows the selected day.
 *
 * Without JavaScript every day is listed one after the other and the tabs are plain links to them. With it,
 * the days become tabs and only one shows at a time (the one in the URL hash, else the first).
 * The map is drawn from the places of the selected day in data-days; everything from the data goes in with
 * textContent, never as HTML.
 */
(function () {
    'use strict';

    var root = document.querySelector('.itin');
    if (!root) return;

    // ---- print / save as PDF: every day is printed, not only the tab that is showing (see the print rules in itinerary-redesign.css)
    root.querySelectorAll('[data-print]').forEach(function (button) {
        button.addEventListener('click', function () { window.print(); });
    });

    // ---- day tabs
    var tabs = Array.prototype.slice.call(root.querySelectorAll('[data-day-tab]'));
    var panels = Array.prototype.slice.call(root.querySelectorAll('[data-day-panel]'));
    var currentDay = null;
    var onDayChange = null;

    function showDay(day, updateHash) {
        var found = false;
        panels.forEach(function (panel) {
            var on = panel.getAttribute('data-day-panel') === String(day);
            panel.classList.toggle('is-active', on);
            if (on) found = true;
        });
        if (!found) return false;

        tabs.forEach(function (tab) {
            var on = tab.getAttribute('data-day-tab') === String(day);
            tab.classList.toggle('is-active', on);
            if (on) tab.setAttribute('aria-current', 'true'); else tab.removeAttribute('aria-current');
        });

        if (updateHash && window.history && history.replaceState) {
            history.replaceState(null, '', '#itinerary-day-' + day);
        }
        currentDay = String(day);
        if (typeof onDayChange === 'function') onDayChange();
        return true;
    }

    if (panels.length > 0) {
        root.classList.add('js-days');

        var fromHash = /^#itinerary-day-(\d+)$/.exec(location.hash || '');
        if (!(fromHash && showDay(fromHash[1], false))) {
            showDay(panels[0].getAttribute('data-day-panel'), false);
        }

        tabs.forEach(function (tab) {
            tab.addEventListener('click', function (event) {
                event.preventDefault();
                showDay(tab.getAttribute('data-day-tab'), true);
            });
        });

        window.addEventListener('hashchange', function () {
            var match = /^#itinerary-day-(\d+)$/.exec(location.hash || '');
            if (match) showDay(match[1], false);
        });
    }

    // ---- the day's map
    var mapEl = document.getElementById('itinDayMap');
    if (!mapEl) {
        // Keep the one external action usable when every stop lacks coordinates.
        var fallbackLink = document.querySelector('[data-google-routes]');
        if (fallbackLink) {
            var fallbackRoutes;
            try { fallbackRoutes=JSON.parse(fallbackLink.dataset.googleRoutes); } catch (e) { return; }
            onDayChange=function () {
                var url=fallbackRoutes[currentDay];
                fallbackLink.hidden=!url;
                if (url) fallbackLink.href=url;
            };
            onDayChange();
        }
        return;
    }

    var days, origin;
    try { days = JSON.parse(mapEl.getAttribute('data-days') || '{}'); } catch (e) { days = {}; }
    try { origin = JSON.parse(mapEl.getAttribute('data-origin') || 'null'); } catch (e) { origin = null; }

    var titleEl = document.getElementById('itinDayMapTitle');
    var metaEl = document.getElementById('itinDayMapMeta');
    var gmapsEl = document.getElementById('itinDayGmaps');
    var directionsEl = document.getElementById('itinDayDirections');
    var map = null;
    var mapCard = mapEl.closest('.itin-daymap');
    var stopList = document.getElementById('itinMapStops');
    var canvas = document.getElementById('itinMapCanvas');
    var selectedName = document.getElementById('itinMapStopName');
    var selectedTime = document.getElementById('itinMapStopTime');
    var selectedPhoto = document.getElementById('itinMapPhoto');
    var previous = document.getElementById('itinMapPrevious');
    var next = document.getElementById('itinMapNext');
    var announcement = document.getElementById('itinMapAnnouncement');
    var routePoints = [], selectable = [], markers = [], selected = 0;
    var roadPoints = [], currentRoadRoute = null;
    var directionsPanel = document.getElementById('itinMapDirections');
    var directionsContent = document.getElementById('itinMapDirectionsContent');
    var borrowedDirections = [];
    var gmapsAnchor = null;
    var sheetToggle = document.getElementById('itinDirectionsToggle');

    function selectRouteStep(index) {
        if (!map || !currentRoadRoute || !currentRoadRoute.steps[index]) return;
        if (!mapCard.classList.contains('is-expanded')) setExpanded(true);
        var step = currentRoadRoute.steps[index];
        root.querySelectorAll('[data-step-open]').forEach(function (button) {
            if (Number(button.dataset.stepOpen) === index) button.setAttribute('aria-current','step');
            else button.removeAttribute('aria-current');
        });
        if (!directionsPanel.hidden && window.matchMedia('(max-width:640px)').matches) setSheetCollapsed(true);
        requestAnimationFrame(function () { map.showStep(step,index,currentRoadRoute.steps.length,selectRouteStep); });
    }
    function applyRoadRoute() {
        if (!map) return;
        var result = document.getElementById('route-day-'+currentDay+'-result');
        var route;
        try { route = result && JSON.parse(result.textContent); } catch (e) { return; }
        if (route && route.status==='unavailable') {
            currentRoadRoute=null;roadPoints=[];
            map.routeUnavailable();
            var note=document.getElementById('itinMapRouteNote');
            note.textContent=route.message;note.classList.add('is-warning');
            fitRoute();
            return;
        }
        if (!route || !route.geometry || !Array.isArray(route.steps)) return;
        currentRoadRoute = route;
        document.getElementById('itinMapRouteNote').classList.remove('is-warning');
        roadPoints = route.geometry.coordinates.map(function (c) { return [c[1],c[0]]; });
        map.roadRoute(route,selectRouteStep);
        var steps = document.getElementById('route-day-'+currentDay+'-steps');
        steps.querySelectorAll('[data-route-step]').forEach(function (li) {
            if (li.querySelector('[data-step-open]')) return;
            var button = document.createElement('button');button.type='button';button.dataset.stepOpen=li.dataset.routeStep;
            while (li.firstChild) button.appendChild(li.firstChild);
            li.appendChild(button);
        });
        document.getElementById('itinMapRouteNote').textContent='Driving estimates · Check road conditions';
        fitRoute();
    }
    document.addEventListener('itinerary-route-ready',function (event) {
        if (event.detail.id === 'route-day-'+currentDay) applyRoadRoute();
    });
    root.addEventListener('click',function (event) {
        var button = event.target.closest('[data-step-open]');
        if (button && button.closest('.route-steps').id === 'route-day-'+currentDay+'-steps') selectRouteStep(Number(button.dataset.stepOpen));
    });

    // Move the existing live summary/steps, keeping the routing request and its updates intact.
    function restoreDirections() {
        borrowedDirections.forEach(function (entry) { entry.anchor.replaceWith(entry.node); });
        borrowedDirections = [];
        if (gmapsAnchor) { gmapsAnchor.replaceWith(gmapsEl); gmapsAnchor = null; }
    }
    function showDirections(open) {
        restoreDirections();
        var panel = root.querySelector('[data-day-panel="' + currentDay + '"]');
        var details = panel && panel.querySelector('[data-day-route]');
        if (open && details) {
            details.querySelectorAll('.route-summary, .route-steps').forEach(function (node) {
                var anchor = document.createComment('Directions original position');
                node.before(anchor);
                borrowedDirections.push({node: node, anchor: anchor});
                directionsContent.appendChild(node);
            });
        }
        var visible = open && borrowedDirections.length > 0;
        directionsPanel.hidden = !visible;
        mapCard.classList.toggle('has-directions', visible);
        if (!visible && map) map.clearStep();
        if (visible) {
            gmapsAnchor = document.createComment('Google Maps action original position');
            gmapsEl.before(gmapsAnchor);
            document.getElementById('itinMapDirectionsAction').appendChild(gmapsEl);
        }
        directionsEl.setAttribute('aria-expanded', String(visible));
    }
    var directionsBeforePrint = false;
    window.addEventListener('beforeprint', function () {
        directionsBeforePrint = !directionsPanel.hidden;
        restoreDirections();
    });
    window.addEventListener('afterprint', function () {
        if (directionsBeforePrint) showDirections(true);
    });
    root.querySelectorAll('.itin-mobile-map').forEach(function (link) {
        link.addEventListener('click', function (event) {
            event.preventDefault();
            mapCard.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
        });
    });

    function fitRoute() {
        if (!map || !routePoints.length) return;
        map.resize();
        var overlay = !directionsPanel.hidden;
        var phone = window.matchMedia('(max-width:640px)').matches;
        var left = overlay && !phone ? directionsPanel.offsetWidth + 28 : 32;
        var bottom = overlay && phone ? directionsPanel.offsetHeight + 24 : 32;
        var points = roadPoints.length ? roadPoints : routePoints;
        if (points.length > 1) map.fitBounds(points, { paddingTopLeft: [left, 80], paddingBottomRight: [32, bottom], maxZoom: 14 });
        else map.setView(routePoints[0], 13);
    }

    function selectStop(index, pan, announce) {
        if (!selectable.length) return;
        if (map) map.clearStep();
        selected = Math.max(0, Math.min(index, selectable.length - 1));
        var stop = selectable[selected];
        selectedName.textContent = stop.number + ' · ' + stop.label;
        selectedTime.textContent = stop.time || (stop.number === 'Start' ? 'Your starting point' : 'Planned stop');
        selectedPhoto.hidden = !stop.photo;
        if (stop.photo) selectedPhoto.src = stop.photo; else selectedPhoto.removeAttribute('src');
        selectedPhoto.alt = (stop.photoScope ? stop.photoScope + ': ' : '') + stop.label;
        selectedPhoto.title = stop.photoNote || stop.label;
        var photoNote = document.getElementById('itinMapPhotoNote');
        photoNote.textContent = stop.photoNote || '';
        photoNote.hidden = !(stop.photo && stop.photoNote);
        var photoScope = document.getElementById('itinMapPhotoScope');
        photoScope.textContent = stop.photoScope || '';
        photoScope.hidden = !(stop.photo && stop.photoScope);
        document.getElementById('itinMapPosition').textContent = (selected+1)+' of '+selectable.length;
        previous.disabled = selected === 0;
        next.disabled = selected === selectable.length - 1;
        stopList.querySelectorAll('button').forEach(function (button, i) {
            button.setAttribute('aria-pressed', String(i === selected));
        });
        markers.forEach(function (marker, i) {
            var element = marker.getElement();
            if (element) {
                element.classList.toggle('is-selected', i === selected);
                element.setAttribute('aria-label', selectable[i].number + ': ' + selectable[i].label);
                element.setAttribute('aria-pressed', String(i === selected));
                element.setAttribute('data-label', selectable[i].label);
            }
            // MapLibre controls sit at z-index 2; selected markers stay below them.
            if (element) element.style.zIndex = i === selected ? '1' : '0';
        });
        if (pan && map) map.panTo([stop.lat, stop.lng]);
        if (announce) announcement.textContent = 'Selected ' + stop.number + ': ' + stop.label + (stop.time ? ', ' + stop.time : '');
    }

    function showRouteView(view) {
        var isMap = view === 'map';
        if (!isMap && !directionsPanel.hidden) showDirections(false);
        canvas.hidden = !isMap;
        stopList.hidden = isMap;
        mapCard.querySelectorAll('[data-map-view]').forEach(function (button) {
            button.setAttribute('aria-pressed', String(button.getAttribute('data-map-view') === view));
        });
        if (isMap && map) { map.resize(); fitRoute(); }
    }

    function plural(n, word) { return n + ' ' + word + (n === 1 ? '' : 's'); }

    function withMapLibre(done) {
        if (window.maplibregl) { done(); return; }

        if (!document.querySelector('link[href*="maplibre-gl.css"]')) {
            var css = document.createElement('link');
            css.rel = 'stylesheet';
            css.href = mapEl.getAttribute('data-maplibre-css');
            document.head.appendChild(css);
        }
        var script = document.createElement('script');
        script.src = mapEl.getAttribute('data-maplibre-js');
        script.onload = done;
        script.onerror = function () {
            var status = document.getElementById('itinMapStatus');
            status.textContent = 'The map could not load. You can still open your route in Google Maps.';
            status.hidden = false;
        };
        document.head.appendChild(script);
    }

    // The card around the map: its title, its count, the Google Maps link and whether there are directions to open.
    function updateCard(day, info) {
        if (titleEl) titleEl.textContent = 'Day ' + day + ' on the map';
        if (metaEl) {
            var km = info.km > 0 ? ' · ' + (Math.round(info.km * 10) / 10) + ' km' : '';
            var startCount = info.start || (origin && String(day) === String(Object.keys(days)[0])) ? 1 : 0;
            metaEl.textContent = plural(info.stops.length + startCount, 'location') + km;
        }
        if (gmapsEl) {
            if (info.gmaps) { gmapsEl.setAttribute('href', info.gmaps); gmapsEl.hidden = false; } else { gmapsEl.hidden = true; }
        }
        if (directionsEl) {
            var panel = root.querySelector('[data-day-panel="' + day + '"]');
            directionsEl.hidden = !(panel && panel.querySelector('[data-day-route]'));
            showDirections(!directionsPanel.hidden && !directionsEl.hidden);
        }
    }

    function draw() {
        if (!map || currentDay === null) return;
        var info = days[currentDay] || { stops: [], count: 0, km: 0, gmaps: null };
        updateCard(currentDay, info);

        map.clear();
        roadPoints = []; currentRoadRoute = null;
        document.getElementById('itinMapRouteNote').classList.remove('is-warning');
        document.getElementById('itinMapRouteNote').textContent='Dotted lines connect planned stops, not road directions. Travel times are estimates.';
        routePoints = []; selectable = []; markers = []; selected = 0;
        stopList.replaceChildren();

        // The first day starts from the traveller's own starting point, a later day from last night's stay: an orange dot, not numbered.
        var dayOrigin = info.start || (origin && String(currentDay) === String(Object.keys(days)[0]) ? origin : null);
        if (dayOrigin) {
            markers.push(map.marker([dayOrigin.lat, dayOrigin.lng], 'Start: ' + dayOrigin.label, '', true));
            selectable.push(Object.assign({}, dayOrigin, {number: 'Start'}));
            routePoints.push([dayOrigin.lat, dayOrigin.lng]);
        }

        info.stops.forEach(function (stop, index) {
            markers.push(map.marker([stop.lat, stop.lng], (index + 1) + '. ' + stop.label, String(index + 1), false));
            selectable.push(Object.assign({}, stop, {number: String(index + 1)}));
            routePoints.push([stop.lat, stop.lng]);
        });

        selectable.forEach(function (stop, index) {
            var item = document.createElement('li');
            var button = document.createElement('button');
            button.type = 'button';
            var number = document.createElement('span');
            number.className = 'itin-map-stop-number'; number.textContent = stop.number;
            var copy = document.createElement('span');
            var name = document.createElement('strong'); name.textContent = stop.label; copy.appendChild(name);
            if (stop.time) { var time = document.createElement('small'); time.textContent = stop.time; copy.appendChild(time); }
            button.append(number, copy);
            button.addEventListener('click', function () { selectStop(index, true, true); });
            item.appendChild(button); stopList.appendChild(item);
            markers[index].getElement().addEventListener('click', function () { selectStop(index, false, true); });
        });
        var unmapped = document.getElementById('itinMapUnmapped');
        unmapped.hidden = !info.unmapped;
        unmapped.textContent = info.unmapped ? plural(info.unmapped, 'stop') + ' without coordinates remain in your itinerary and Google Maps route.' : '';
        mapCard.querySelector('.itin-map-selection').hidden = !selectable.length;
        map.line(routePoints);
        selectStop(0, false, false);
        announcement.textContent = 'Day ' + currentDay + '. ' + plural(selectable.length, 'mapped location') + '.';
        applyRoadRoute();
        fitRoute();
    }

    function drawMap() {
        window.ExploreDvoVectorMap(mapEl).then(function (renderer) {
            map = renderer;
            mapCard.querySelectorAll('[data-map-enhanced]').forEach(function (el) { el.hidden = false; });
            draw();
        }).catch(function () { /* The map renderer leaves a useful fallback message and the Maps URL. */ });
    }

    onDayChange = draw;
    if (currentDay !== null && days[currentDay]) updateCard(currentDay, days[currentDay]);

    previous.addEventListener('click', function () { selectStop(selected - 1, true, true); });
    next.addEventListener('click', function () { selectStop(selected + 1, true, true); });
    document.getElementById('itinMapFit').addEventListener('click', function () { if (map) map.clearStep(); showRouteView('map'); });
    mapCard.querySelectorAll('[data-map-view]').forEach(function (button) {
        button.addEventListener('click', function () { showRouteView(button.getAttribute('data-map-view')); });
    });
    var expand = document.getElementById('itinMapExpand');
    function setExpanded(on) {
        if (!on && !directionsPanel.hidden) showDirections(false);
        if (!on && map) map.clearStep();
        mapCard.classList.toggle('is-expanded', on);
        mapCard.parentElement.classList.toggle('has-expanded-map', on);
        if (on) {
            mapCard.setAttribute('role', 'dialog');
            mapCard.setAttribute('aria-modal', 'true');
        } else {
            mapCard.removeAttribute('role');
            mapCard.removeAttribute('aria-modal');
        }
        expand.setAttribute('aria-expanded', String(on));
        expand.setAttribute('aria-label',on ? 'Close map' : 'Expand map');
        expand.title = on ? 'Close map' : 'Expand map';
        requestAnimationFrame(fitRoute);
    }
    expand.addEventListener('click', function () { setExpanded(!mapCard.classList.contains('is-expanded')); });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && mapCard.classList.contains('is-expanded')) { setExpanded(false); expand.focus(); }
        if (event.key === 'Tab' && mapCard.classList.contains('is-expanded')) {
            var focusable = Array.from(mapCard.querySelectorAll('button:not(:disabled), a[href], [tabindex="0"]')).filter(function (el) { return el.getClientRects().length > 0; });
            var first = focusable[0], last = focusable[focusable.length - 1];
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        }
    });
    if (window.ResizeObserver) new ResizeObserver(function () { if (map) map.resize(); }).observe(mapEl);

    // Display the selected day's existing directions inside the map panel.
    if (directionsEl) {
        directionsEl.addEventListener('click', function () {
            var open = directionsPanel.hidden;
            showRouteView('map');
            showDirections(open);
            if (open) {
                setExpanded(true);
                setSheetCollapsed(false);
                document.getElementById('itinDirectionsClose').focus({preventScroll:true});
            }
            requestAnimationFrame(fitRoute);
        });
    }
    function setSheetCollapsed(collapsed) {
        var panelScroll = mapCard.scrollTop;
        directionsPanel.classList.toggle('is-collapsed', collapsed);
        sheetToggle.setAttribute('aria-expanded', String(!collapsed));
        sheetToggle.textContent = collapsed ? 'Expand' : 'Collapse';
        requestAnimationFrame(function () {
            fitRoute();
            mapCard.scrollTop = panelScroll;
        });
    }
    sheetToggle.addEventListener('click', function () { setSheetCollapsed(!directionsPanel.classList.contains('is-collapsed')); });
    document.getElementById('itinDirectionsClose').addEventListener('click', function () {
        showDirections(false);
        directionsEl.focus({preventScroll:true});
        requestAnimationFrame(fitRoute);
    });

    // The hidden per-day results supply the existing route calculation to this one map.
    function start() { withMapLibre(drawMap); }
    if (document.readyState === 'complete') start(); else window.addEventListener('load', start);
})();
