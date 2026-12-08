/*
 * One map library for the whole site: MapLibre GL JS with OpenStreetMap vector tiles.
 *
 * Every map (the itinerary, the destination explorer, the listing maps, the map on a listing page, the region locator
 * on the landing page and the establishment's position picker) draws the same base map from the same style, so they
 * look alike and the site carries one map library instead of two.
 *
 * MapLibre is about 1 MB of script, so it is not loaded with the page: DvoMap.load() fetches it the first time a map
 * is actually drawn. The URLs come from window.DvoMapConfig, written by resources/views/partials/map-library.blade.php.
 */
(function () {
    'use strict';
    if (window.DvoMap) return;

    var config = window.DvoMapConfig || {};
    var loading = null;
    var maps = new WeakMap();   // container element -> map, so a popup can find the map it opened on
    var ATTRIBUTION = '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>';

    function style(tilejson, glyphs) {
        var source = 'osm', font = ['Noto Sans Regular'];
        var name = ['coalesce', ['get', 'name_en'], ['get', 'name']];
        var major = ['in', ['get', 'kind'], ['literal', ['motorway','motorway_link','trunk','trunk_link','primary','primary_link']]];
        var width = ['interpolate',['linear'],['zoom'],6,.5,11,2,14,5,18,15];
        function layer(id, type, sourceLayer, paint, extra) {
            return Object.assign({id:id,type:type,source:source,'source-layer':sourceLayer,paint:paint},extra || {});
        }
        return {
            version:8, glyphs:glyphs,
            sources:{osm:{type:'vector',url:tilejson,attribution:ATTRIBUTION}},
            layers:[
                {id:'background',type:'background',paint:{'background-color':'#f1f3f4'}},
                layer('land','fill','land',{'fill-color':['match',['get','kind'],'forest','#d9e7d1','park','#dcebd5','residential','#f1f3f4','industrial','#e9e9e7','#e5eddd']}),
                layer('ocean','fill','ocean',{'fill-color':'#b8d6ec'}),
                layer('water','fill','water_polygons',{'fill-color':'#b8d6ec'}),
                layer('waterways','line','water_lines',{'line-color':'#b8d6ec','line-width':['interpolate',['linear'],['zoom'],9,1,16,4]}),
                layer('sites','fill','sites',{'fill-color':'#e5ebdf','fill-opacity':.65},{minzoom:13}),
                layer('buildings','fill','buildings',{'fill-color':'#e4e5e7','fill-outline-color':'#d7d9dc'},{minzoom:14}),
                layer('boundaries','line','boundaries',{'line-color':'#bbc1c6','line-width':1,'line-dasharray':[3,3]},{filter:['<=',['get','admin_level'],6]}),
                layer('road-outline','line','streets',{'line-color':'#d9dcdf','line-width':['interpolate',['linear'],['zoom'],6,2,11,3.5,14,6.5,18,16.5]},{minzoom:9,layout:{'line-cap':'round','line-join':'round'},filter:['!=',['get','rail'],true]}),
                layer('roads','line','streets',{'line-color':['case',major,'#f9d978','#ffffff'],'line-width':width},{layout:{'line-cap':'round','line-join':'round'},filter:['!=',['get','rail'],true]}),
                layer('rail','line','streets',{'line-color':'#bdc2c6','line-width':1,'line-dasharray':[3,3]},{minzoom:12,filter:['==',['get','rail'],true]}),
                layer('ferries','line','ferries',{'line-color':'#76a4c7','line-width':1,'line-dasharray':[2,3]}),
                layer('road-labels','symbol','street_labels',{'text-color':'#59636a','text-halo-color':'#ffffff','text-halo-width':1.5},{minzoom:12,layout:{'symbol-placement':'line','symbol-spacing':300,'text-field':name,'text-font':font,'text-size':['interpolate',['linear'],['zoom'],12,10,17,13],'text-max-angle':30}}),
                layer('water-labels','symbol','water_polygons_labels',{'text-color':'#44718e','text-halo-color':'#dbeaf5','text-halo-width':1},{minzoom:10,layout:{'text-field':name,'text-font':font,'text-size':12,'text-max-width':8}}),
                layer('places','symbol','place_labels',{'text-color':'#4b555d','text-halo-color':'#ffffff','text-halo-width':1.8},{filter:['in',['get','kind'],['literal',['city','town','village','suburb']]],layout:{'text-field':name,'text-font':font,'text-size':['match',['get','kind'],'city',17,'town',14,11],'text-max-width':9,'text-padding':8}})
            ]
        };
    }

    // Fetch the MapLibre stylesheet and script once, however many maps ask for it.
    function load() {
        if (window.maplibregl) return Promise.resolve();
        if (loading) return loading;
        loading = new Promise(function (resolve, reject) {
            if (config.css && !document.querySelector('link[href*="maplibre-gl.css"]')) {
                var link = document.createElement('link');
                link.rel = 'stylesheet';
                link.href = config.css;
                document.head.appendChild(link);
            }
            var existing = document.querySelector('script[src*="maplibre-gl.js"]');
            var script = existing || document.createElement('script');
            script.addEventListener('load', function () { resolve(); });
            script.addEventListener('error', function () { loading = null; reject(new Error('MapLibre could not load')); });
            if (!existing) { script.src = config.js; document.head.appendChild(script); }
        });
        return loading;
    }

    // A base map in an element. center is [lat, lng], like the rest of the site's data.
    function create(element, options) {
        options = options || {};
        return load().then(function () {
            var map = new maplibregl.Map({
                container: element,
                style: style(config.tilejson, config.glyphs),
                center: [options.center[1], options.center[0]],
                zoom: options.zoom || 10,
                maxZoom: options.maxZoom || 18,
                attributionControl: false,
                renderWorldCopies: false,
                fadeDuration: 0,
                dragRotate: false,
                pitchWithRotate: false,
                // Scrolling the page with the pointer over a map must scroll the page, not zoom the map.
                scrollZoom: false
            });
            map.addControl(new maplibregl.NavigationControl({showCompass: false}), 'top-right');
            map.addControl(new maplibregl.AttributionControl({compact: true}), 'bottom-right');
            map.touchZoomRotate.disableRotation();
            element.dataset.mapEngine = 'maplibre';
            maps.set(element, map);
            if (options.onError) map.on('error', options.onError);
            return map;
        });
    }

    /*
     * A popup that stays readable. MapLibre does not pan a popup into view the way Leaflet did, so on a small map a
     * tall popup (a province's list of links) ran off the edge and under the attribution. On opening, it is capped to
     * the map's height (scrolling inside if it must) and the map is panned until the whole popup is inside it.
     */
    function popup(content, offset) {
        var p = new maplibregl.Popup({offset: offset || 28, maxWidth: '260px'}).setDOMContent(content);
        p.on('open', function () {
            var box = p.getElement();
            var container = box && box.closest('.maplibregl-map');
            var map = container && maps.get(container);
            if (!map) return;
            var inner = box.querySelector('.maplibregl-popup-content');
            if (inner) { inner.style.maxHeight = Math.max(120, container.clientHeight - 56) + 'px'; inner.style.overflowY = 'auto'; }
            requestAnimationFrame(function () {
                var a = box.getBoundingClientRect(), c = container.getBoundingClientRect(), pad = 10, dx = 0, dy = 0;
                if (a.top < c.top + pad) dy = a.top - c.top - pad;
                else if (a.bottom > c.bottom - 28) dy = a.bottom - c.bottom + 28;
                if (a.left < c.left + pad) dx = a.left - c.left - pad;
                else if (a.right > c.right - pad) dx = a.right - c.right + pad;
                if (dx || dy) map.panBy([dx, dy], {duration: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 250});
            });
        });
        return p;
    }

    // A pin that a keyboard can reach: it is focusable, carries the place's name and opens its popup with Enter or Space.
    function pin(map, lat, lng, options) {
        options = options || {};
        var marker = new maplibregl.Marker({color: options.color || '#0b6b4f', draggable: !!options.draggable})
            .setLngLat([lng, lat]);
        var el = marker.getElement();
        if (options.title) {
            el.setAttribute('aria-label', options.title);
            el.setAttribute('title', options.title);
        }
        if (options.popup) {
            marker.setPopup(popup(options.popup));
            el.setAttribute('role', 'button');
            el.setAttribute('tabindex', '0');
            el.addEventListener('keydown', function (event) {
                if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); marker.togglePopup(); }
            });
        }
        return marker.addTo(map);
    }

    // Fit the view to [lat, lng] points; one point is centred at a street-level zoom instead.
    function fit(map, points, options) {
        options = options || {};
        if (!points.length) return;
        map.resize();
        if (points.length === 1) {
            map.jumpTo({center: [points[0][1], points[0][0]], zoom: options.singleZoom || 13});
            return;
        }
        var bounds = new maplibregl.LngLatBounds();
        points.forEach(function (p) { bounds.extend([p[1], p[0]]); });
        map.fitBounds(bounds, {padding: options.padding || 36, maxZoom: options.maxZoom || 14, duration: 0});
    }

    // Small DOM builder so popup text is always set as text, never parsed as HTML.
    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = text;
        return node;
    }

    window.DvoMap = {load: load, create: create, pin: pin, popup: popup, fit: fit, style: style, el: el};
})();
