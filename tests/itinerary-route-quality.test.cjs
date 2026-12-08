const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const context = {window:{}};
vm.runInNewContext(fs.readFileSync('public/js/itinerary-route-quality.js','utf8'),context);
const check = context.window.ExploreDvoRouteQuality.check;
const stops = [{lat:7.125,lng:125.665},{lat:7.0916026,lng:125.6238498}];
function route(distance, ferryDistance=0) {
    return {geometry:{type:'LineString',coordinates:[[125.665,7.125],[125.6238498,7.0916026]]},
        legs:[{distance,steps:ferryDistance?[{mode:'ferry',distance:ferryDistance}]:[{mode:'driving',distance}]}]};
}
test('rejects the observed nearby Davao/Samal leg routed via General Santos',()=>{
    // Actual OSRM response: 423.1909 km, including a 274.9278 km ferry.
    const result=check(route(423190.9,274927.8),stops,[{distance:239},{distance:30.8}]);
    assert.equal(result.ok,false);
    assert.equal(result.reason,'local-ferry-detour');
});
test('preserves ordinary local road directions',()=>{
    assert.equal(check(route(8500),stops,[{distance:30}]).ok,true);
});
test('preserves a reasonable local ferry crossing',()=>{
    assert.equal(check(route(12000,2000),stops,[]).ok,true);
});
test('does not reject genuine long-distance ferry journeys',()=>{
    assert.equal(check(route(423190.9,274927.8),[stops[0],{lat:6.1,lng:125.2}],[]).ok,true);
});
test('rejects a stop snapped more than two kilometres from its location',()=>{
    assert.equal(check(route(8500),stops,[{distance:2100}]).reason,'distant-snap');
});
test('rejects incomplete routing responses',()=>{
    assert.equal(check(null,stops,[]).reason,'invalid-route');
    const incomplete=route(8500);incomplete.legs=[];
    assert.equal(check(incomplete,stops,[]).reason,'invalid-route');
});
