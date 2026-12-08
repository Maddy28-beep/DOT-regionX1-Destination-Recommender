(() => {
    'use strict';
    const places = window.destinationExplorerData || [];
    const mapContainer = document.getElementById('destinationExplorerMap');
    if (!mapContainer) return;
    const status = document.getElementById('destinationMapStatus');
    let map;
    const markers = new Map();

    const hasCoordinates = p => p.latitude !== null && p.longitude !== null && Number.isFinite(Number(p.latitude)) && Number.isFinite(Number(p.longitude)) && Math.abs(Number(p.latitude)) <= 90 && Math.abs(Number(p.longitude)) <= 180;
    function element(tag, text, className) {
        const node = document.createElement(tag);
        if (text) node.textContent = text;
        if (className) node.className = className;
        return node;
    }
    function initMap() {
        if (map === 'loading') return;
        if (map) { map.resize(); return; }
        if (!window.DvoMap) { status.textContent = 'The map could not load. Switch to Grid to browse destination details.'; return; }
        map = 'loading';
        DvoMap.create(mapContainer, {center:[7.19,125.45], zoom:9, onError: () => {
            status.textContent = 'Some map tiles could not load. Switch to Grid to browse destinations.';
        }}).then(created => {
            map = created;
            new ResizeObserver(() => map.resize()).observe(mapContainer);
            const points = [];
            places.filter(hasCoordinates).forEach(p => {
                const popup = element('div', null, 'explorer-popup');
                const link = element('a', 'View details →'); link.href = p.url;
                popup.append(element('strong', p.name), link);
                const lat = Number(p.latitude), lng = Number(p.longitude);
                markers.set(p.id, DvoMap.pin(map, lat, lng, {title:p.name, popup}));
                points.push([lat, lng]);
            });
            DvoMap.fit(map, points, {padding:30, maxZoom:13});
            if (!places.length) { status.textContent = 'No destinations match your filters. Try clearing a filter.'; return; }
            const missing = places.length - markers.size;
            status.textContent = `${markers.size} ${markers.size === 1 ? 'place' : 'places'} mapped.${missing ? ` ${missing} ${missing === 1 ? 'place has' : 'places have'} no usable coordinates and ${missing === 1 ? 'appears' : 'appear'} only in Grid view.` : ''}`;
        }).catch(() => {
            map = null;
            status.textContent = 'The map could not load. Switch to Grid to browse destination details.';
        });
    }
    function showView(view) {
        const isMap = view === 'map';
        document.getElementById('destinationMapView').hidden = !isMap;
        document.getElementById('destinationListView').hidden = isMap;
        document.getElementById('destinationViewInput').value = view;
        document.querySelectorAll('[data-destination-view]').forEach(button => button.setAttribute('aria-pressed',String(button.dataset.destinationView === view)));
        const url = new URL(location.href); url.searchParams.set('view',view); history.replaceState(null,'',url);
        // Category links retain the selected display when applying another filter.
        document.querySelectorAll('.catalog-categories a, #destinationListView .pagination a, .active-filters a, .filter-panel__clear').forEach(link => {
            const target = new URL(link.href); target.searchParams.set('view',view); link.href = target;
        });
        if (isMap) initMap();
    }
    document.querySelector('.destination-view-toggle').hidden = false;
    document.querySelectorAll('[data-destination-view]').forEach(button => button.onclick = () => showView(button.dataset.destinationView));
    showView(new URLSearchParams(location.search).get('view') === 'map' ? 'map' : 'grid');
})();
