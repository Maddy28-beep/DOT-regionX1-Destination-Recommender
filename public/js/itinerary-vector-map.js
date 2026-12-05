/* Presentation adapter only. Schedule, stop order, routing and Maps URLs are supplied unchanged. */
(function () {
    'use strict';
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
            sources:{osm:{type:'vector',url:tilejson,attribution:'© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap contributors</a>'}},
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
    // A small white chevron that points along the route, so the order of the stops reads without the numbers.
    function arrowImage() {
        var size = 32, canvas = document.createElement('canvas');
        canvas.width = canvas.height = size;
        var ctx = canvas.getContext('2d');
        ctx.strokeStyle = '#ffffff'; ctx.lineWidth = 5; ctx.lineCap = 'round'; ctx.lineJoin = 'round';
        ctx.beginPath(); ctx.moveTo(10, 7); ctx.lineTo(21, 16); ctx.lineTo(10, 25); ctx.stroke();
        return ctx.getImageData(0, 0, size, size);
    }
    window.ExploreDvoVectorMap = function (element) {
        return new Promise(function (resolve, reject) {
            var status = document.getElementById('itinMapStatus');
            var gl;
            function error(event) {
                if (event && event.error) console.warn('Itinerary base map:',event.error.message);
                status.textContent = 'The base map is unavailable right now. Your stops and Google Maps link are still available.';
                status.hidden = false;
            }
            try {
                gl = new maplibregl.Map({
                    container:element,
                    style:style(element.dataset.vectorTilejson,element.dataset.mapGlyphs),
                    center:[125.612,7.073],zoom:11,maxZoom:18,
                    attributionControl:false,renderWorldCopies:false,fadeDuration:0,
                    dragRotate:false,pitchWithRotate:false,scrollZoom:false
                });
                gl.addControl(new maplibregl.NavigationControl({showCompass:false}),'top-right');
                gl.addControl(new maplibregl.AttributionControl({compact:false}),'bottom-right');
                gl.touchZoomRotate.disableRotation();
                element.dataset.mapEngine = 'maplibre';
            } catch (e) { error(); reject(e); return; }
            gl.on('error',error);
            gl.on('idle',function () { if (gl.areTilesLoaded()) status.hidden = true; });
            gl.once('style.load',function () {
                gl.addSource('planned-stops',{type:'geojson',data:{type:'FeatureCollection',features:[]}});
                gl.addLayer({id:'planned-connector',type:'line',source:'planned-stops',paint:{'line-color':'#0b6b4f','line-width':3,'line-opacity':.8,'line-dasharray':[2,3]}});
                var markers = [];
                var empty = {type:'FeatureCollection',features:[]};
                var popup = null, routeClick = null;
                var routeData = null, hoverPopup = null, hoveredStep = -1;
                // Stops that land within a pin's width of each other are fanned out around their shared centre.
                var PIN_GAP = 36;
                function spread() {
                    var points = markers.map(function (m) { return gl.project(m.getLngLat()); });
                    var groups = [];
                    points.forEach(function (point, i) {
                        var home = groups.filter(function (g) {
                            return g.some(function (j) { return Math.hypot(points[j].x - point.x, points[j].y - point.y) < PIN_GAP; });
                        })[0];
                        if (home) home.push(i); else groups.push([i]);
                    });
                    var width = gl.getContainer().clientWidth;
                    markers.forEach(function (m, i) {
                        var el = m.getElement();
                        el.classList.toggle('label-end', points[i].x > width - 120);
                        el.classList.toggle('label-start', points[i].x < 120);
                    });
                    groups.forEach(function (group) {
                        if (group.length === 1) { markers[group[0]].setOffset([0, 0]); return; }
                        var cx = 0, cy = 0;
                        group.forEach(function (i) { cx += points[i].x; cy += points[i].y; });
                        cx /= group.length; cy /= group.length;
                        var radius = group.length === 2 ? PIN_GAP / 2 : PIN_GAP * .62;
                        group.forEach(function (i, n) {
                            var angle = -Math.PI / 2 + (group.length === 2 ? Math.PI / 2 : 0) + n * 2 * Math.PI / group.length;
                            markers[i].setOffset([cx + radius * Math.cos(angle) - points[i].x, cy + radius * Math.sin(angle) - points[i].y]);
                        });
                    });
                }
                gl.on('zoomend', spread);
                function clearHover() {
                    if (hoverPopup) { hoverPopup.remove(); hoverPopup=null; }
                    hoveredStep=-1;
                }
                gl.addSource('road-route',{type:'geojson',data:empty});
                gl.addSource('road-steps',{type:'geojson',data:empty});
                gl.addSource('active-turn',{type:'geojson',data:empty});
                gl.addLayer({id:'road-route-outline',type:'line',source:'road-route',layout:{'line-cap':'round','line-join':'round'},paint:{'line-color':'#ffffff','line-width':7.5}});
                gl.addLayer({id:'road-route-line',type:'line',source:'road-route',layout:{'line-cap':'round','line-join':'round'},paint:{'line-color':'#0b6b4f','line-width':3.5}});
                gl.addImage('route-arrow',arrowImage());
                gl.addLayer({id:'road-route-arrows',type:'symbol',source:'road-route',layout:{'symbol-placement':'line','symbol-spacing':70,'icon-image':'route-arrow','icon-size':.55,'icon-allow-overlap':true,'icon-ignore-placement':true,'icon-rotation-alignment':'map'}});
                gl.addLayer({id:'active-turn-line',type:'line',source:'active-turn',layout:{'line-cap':'round','line-join':'round'},paint:{'line-color':'#ec873e','line-width':6}});
                gl.addLayer({id:'route-hit',type:'line',source:'road-steps',paint:{'line-width':22,'line-opacity':0}});
                gl.on('click','route-hit',function (event) {
                    clearHover();
                    if (routeClick && event.features.length) routeClick(Number(event.features[0].properties.index));
                });
                gl.on('mouseenter','route-hit',function () { gl.getCanvas().style.cursor='pointer'; });
                gl.on('mousemove','route-hit',function (event) {
                    if (!window.matchMedia('(hover:hover) and (pointer:fine)').matches || (event.originalEvent && event.originalEvent.buttons) || (popup && popup.isOpen()) || !routeData || !event.features.length) return;
                    var index=Number(event.features[0].properties.index), step=routeData.steps[index];
                    if (!step) return;
                    if (!hoverPopup || hoveredStep!==index) {
                        clearHover(); hoveredStep=index;
                        var content=document.createElement('div');content.className='itin-route-hover';content.setAttribute('role','tooltip');
                        var title=document.createElement('strong');title.textContent='Click to view directions';
                        var instruction=document.createElement('p');instruction.textContent=step.instruction;
                        var distance=document.createElement('small');distance.textContent='Step distance: '+step.distance;
                        content.append(title,instruction,distance);
                        hoverPopup=new maplibregl.Popup({className:'itin-route-hover-popup',closeButton:false,closeOnClick:false,focusAfterOpen:false,maxWidth:'260px',offset:16}).setDOMContent(content);
                    }
                    hoverPopup.setLngLat(event.lngLat).addTo(gl);
                });
                gl.on('mouseleave','route-hit',function () { gl.getCanvas().style.cursor=''; clearHover(); });
                gl.on('movestart',clearHover);
                resolve({
                    resize:function () { gl.resize(); },
                    fitBounds:function (points,options) {
                        var bounds = new maplibregl.LngLatBounds();
                        points.forEach(function (p) { bounds.extend([p[1],p[0]]); });
                        gl.fitBounds(bounds,{padding:{top:options.paddingTopLeft[1],left:options.paddingTopLeft[0],bottom:options.paddingBottomRight[1],right:options.paddingBottomRight[0]},maxZoom:options.maxZoom,duration:0});
                    },
                    setView:function (p,z) { gl.jumpTo({center:[p[1],p[0]],zoom:z}); },
                    panTo:function (p) { gl.easeTo({center:[p[1],p[0]],duration:window.matchMedia('(prefers-reduced-motion: reduce)').matches?0:250}); },
                    clear:function () {
                        element.removeAttribute('data-route-state');
                        clearHover();routeData=null;
                        markers.forEach(function (m) { m.remove(); }); markers=[];
                        if (popup) popup.remove();
                        ['road-route','road-steps','active-turn'].forEach(function (id) { gl.getSource(id).setData(empty); });
                        gl.setLayoutProperty('planned-connector','visibility','visible');
                    },
                    clearStep:function () {
                        clearHover();
                        if (popup) { popup.remove(); popup=null; }
                        gl.getSource('active-turn').setData(empty);
                    },
                    routeUnavailable:function () {
                        clearHover();routeData=null;
                        if (popup) { popup.remove();popup=null; }
                        ['road-route','road-steps','active-turn'].forEach(function (id) { gl.getSource(id).setData(empty); });
                        gl.setLayoutProperty('planned-connector','visibility','none');
                        element.dataset.routeState='unavailable';
                    },
                    roadRoute:function (route,onSelect) {
                        element.dataset.routeState='ready';
                        clearHover();routeData=route;
                        routeClick=onSelect;
                        gl.getSource('road-route').setData({type:'Feature',properties:{},geometry:route.geometry});
                        gl.getSource('road-steps').setData({type:'FeatureCollection',features:route.steps.map(function (step,index) {
                            return {type:'Feature',properties:{index:index},geometry:step.geometry};
                        }).filter(function (feature) { return feature.geometry && feature.geometry.coordinates.length>1; })});
                        gl.setLayoutProperty('planned-connector','visibility','none');
                    },
                    showStep:function (step,index,total,onSelect) {
                        clearHover();
                        if (popup) popup.remove();
                        gl.getSource('active-turn').setData(step.geometry && step.geometry.coordinates.length>1?{type:'Feature',properties:{},geometry:step.geometry}:empty);
                        var content=document.createElement('div');content.className='itin-turn-card';
                        var heading=document.createElement('strong');heading.textContent='Step '+(index+1)+' of '+total;
                        var instruction=document.createElement('p');instruction.textContent=step.instruction;
                        var distance=document.createElement('p');distance.className='itin-turn-distance';distance.textContent='Distance: '+step.distance;
                        var controls=document.createElement('div');controls.className='itin-turn-controls';
                        [['Previous',index-1],['Next',index+1]].forEach(function (entry) {
                            var button=document.createElement('button');button.type='button';button.textContent=entry[0]+' turn';
                            button.disabled=entry[1]<0||entry[1]>=total;
                            button.addEventListener('click',function () {onSelect(entry[1]);});controls.appendChild(button);
                        });
                        content.append(heading,instruction,distance,controls);
                        gl.jumpTo({center:step.location,zoom:Math.max(gl.getZoom(),14)});
                        popup=new maplibregl.Popup({className:'itin-turn-popup',closeButton:true,closeOnClick:false,maxWidth:window.matchMedia('(max-width:640px)').matches?'240px':'300px',anchor:'bottom',offset:12}).setLngLat(step.location).setDOMContent(content).addTo(gl);
                    },
                    marker:function (point,label,number,isOrigin) {
                        var button=document.createElement('button'); button.type='button';
                        button.className='itin-pin itin-vector-pin'+(isOrigin?' itin-pin--origin':'');
                        button.title=label;
                        var span=document.createElement('span');span.textContent=isOrigin?'':number;button.appendChild(span);
                        var marker=new maplibregl.Marker({element:button,anchor:'center'}).setLngLat([point[1],point[0]]).addTo(gl);
                        markers.push(marker); return marker;
                    },
                    line:function (points) { spread(); gl.getSource('planned-stops').setData({type:'FeatureCollection',features:points.length>1?[{type:'Feature',properties:{},geometry:{type:'LineString',coordinates:points.map(function (p) {return[p[1],p[0]];})}}]:[]}); }
                });
            });
        });
    };
})();
