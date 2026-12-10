"""Cuts the OpenStreetMap roads, trails and settlement points of Region XI out of a larger extract.

    python extract_osm.py <r11_lgus.json> <output osm_r11.json> <input> [<input> ...]

Inputs may be Overpass JSON files or an .osm.pbf extract (for example Geofabrik's philippines-latest.osm.pbf; needs pyosmium).
Only what the dataset generator needs is kept: road and trail lines (class, bridge/tunnel/ford flags, coordinates) and named
settlement points (barangays, towns), inside Region XI plus a 2 km margin. OpenStreetMap data is (c) OpenStreetMap contributors, ODbL.
"""
from __future__ import annotations

import json
import sys

from shapely.geometry import LineString, Point, shape
from shapely.ops import unary_union
from shapely.prepared import prep

HIGHWAYS = {'trunk', 'primary', 'secondary', 'tertiary', 'unclassified', 'residential', 'living_street', 'track', 'path'}
PLACES = {'village', 'hamlet', 'town', 'city', 'suburb', 'neighbourhood'}


def main():
    lgus = json.load(open(sys.argv[1], encoding='utf-8'))
    region = unary_union([shape(l['geometry']) for l in lgus]).buffer(0.02)
    rp = prep(region)
    global BOX
    BOX = region.bounds
    ways, places, seen_w, seen_n = [], [], set(), set()

    def add_way(wid, tags, coords):
        if wid in seen_w or tags.get('highway') not in HIGHWAYS or len(coords) < 2:
            return
        if not any(BOX[0] <= x <= BOX[2] and BOX[1] <= y <= BOX[3] for x, y in coords[:: max(1, len(coords) // 8)] + coords[-1:]):
            return
        if not rp.intersects(LineString(coords)):
            return
        seen_w.add(wid)
        ways.append({'id': wid, 'highway': tags['highway'], 'bridge': tags.get('bridge', 'no') not in ('no', ''),
                     'tunnel': tags.get('tunnel', 'no') not in ('no', ''), 'ford': tags.get('ford', 'no') not in ('no', ''),
                     'coords': [[round(x, 7), round(y, 7)] for x, y in coords]})

    def add_place(nid, tags, lng, lat):
        if nid in seen_n or tags.get('place') not in PLACES or not tags.get('name'):
            return
        if not (BOX[0] <= lng <= BOX[2] and BOX[1] <= lat <= BOX[3]):
            return
        if not rp.contains(Point(lng, lat)):
            return
        seen_n.add(nid)
        brgy = tags.get('admin_type:PH') == 'barangay' or tags.get('place') in ('village', 'suburb') or tags.get('admin_level') == '10'
        places.append({'id': nid, 'name': tags['name'].replace('Barangay ', '').strip(), 'place': tags['place'], 'barangay': brgy,
                       'lng': lng, 'lat': lat})

    for path in sys.argv[3:]:
        if path.endswith('.pbf'):
            import osmium

            class H(osmium.SimpleHandler):
                def way(self, w):
                    hw = w.tags.get('highway')
                    if hw in HIGHWAYS:
                        try:
                            coords = [(n.lon, n.lat) for n in w.nodes]
                        except osmium.InvalidLocationError:
                            return
                        add_way(w.id, dict(w.tags), coords)

                def node(self, n):
                    if n.tags.get('place') in PLACES:
                        add_place(n.id, dict(n.tags), n.location.lon, n.location.lat)

            H().apply_file(path, locations=True, idx='flex_mem')
        else:
            data = json.load(open(path, encoding='utf-8'))
            for e in data.get('elements', []):
                if e['type'] == 'way' and 'geometry' in e:
                    add_way(e['id'], e.get('tags', {}), [(g['lon'], g['lat']) for g in e['geometry']])
                elif e['type'] == 'node':
                    add_place(e['id'], e.get('tags', {}), e['lon'], e['lat'])
    json.dump({'source': 'OpenStreetMap contributors, ODbL', 'ways': ways, 'places': places}, open(sys.argv[2], 'w', encoding='utf-8'))
    print('ways', len(ways), 'places', len(places))


if __name__ == '__main__':
    main()
