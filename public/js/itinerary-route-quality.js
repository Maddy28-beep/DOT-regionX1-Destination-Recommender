/* Reject clearly unreliable local driving routes; never invent a replacement crossing. */
(function (root) {
    'use strict';
    function metres(a,b) {
        var rad=Math.PI/180, lat=(b.lat-a.lat)*rad, lng=(b.lng-a.lng)*rad;
        var h=Math.sin(lat/2)**2+Math.cos(a.lat*rad)*Math.cos(b.lat*rad)*Math.sin(lng/2)**2;
        return 6371000*2*Math.atan2(Math.sqrt(h),Math.sqrt(Math.max(0,1-h)));
    }
    root.ExploreDvoRouteQuality = {
        check:function (route,stops,waypoints) {
            if (!route || !route.geometry || route.geometry.type!=='LineString' || !Array.isArray(route.geometry.coordinates) || route.geometry.coordinates.length<2 || !Array.isArray(route.legs) || route.legs.length!==stops.length-1) {
                return {ok:false,reason:'invalid-route',message:'Driving directions are unavailable for these stops. Open Google Maps to check the route.'};
            }
            if ((waypoints||[]).some(function (point) { return point.distance>2000; })) {
                return {ok:false,reason:'distant-snap',message:'A stop could not be matched to a nearby road. Check its location or open Google Maps.'};
            }
            for (var i=0;i<route.legs.length;i++) {
                var leg=route.legs[i], direct=metres(stops[i],stops[i+1]);
                // Observed Davao/Samal failure: a ~5 km local leg becomes >400 km via
                // the Davao–General Santos ferry. Do not reject genuine long-distance ferries.
                var longFerry=(leg.steps||[]).some(function (step) { return step.mode==='ferry' && step.distance>50000; });
                if (longFerry && direct<30000 && leg.distance>Math.max(50000,direct*5)) {
                    return {ok:false,reason:'local-ferry-detour',message:'A reliable local driving route could not be confirmed. An island or ferry transfer may be needed. Check the crossing in Google Maps.'};
                }
            }
            return {ok:true};
        }
    };
})(typeof window!=='undefined'?window:globalThis);
