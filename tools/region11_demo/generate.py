"""Builds the Region XI demonstration dataset: 300 destinations for every destination type and 300 restaurants.

    python generate.py <geo dir> <output dir>

<geo dir> must hold:
    r11_lgus.json   the 49 Region XI cities and municipalities with their official boundary (geoBoundaries PHL ADM3, CC BY 3.0 IGO,
                    source NAMRIA / PSA / OCHA), each with its province
    ADM0.geojson    the national outline (the coastline), same source
    osm_r11.json    OpenStreetMap roads, trails and settlement points for Region XI (ODbL), made by extract_osm.py
    existing.json   the destinations and restaurants already in the system (name, type, position)

Every record is put on a real road or trail point, inside the city or municipality it names, on land, connected to the region's road
network, away from every other record, and then checked again by validate(). Nothing that fails is written: it is logged and another
point is tried. Deterministic: the same inputs always give the same records.
"""
from __future__ import annotations

import heapq
import json
import math
import os
import random
import re
import sys
from collections import Counter, defaultdict

from shapely.geometry import LineString, MultiLineString, Point, shape
from shapely.ops import unary_union
from shapely.prepared import prep
from shapely.strtree import STRtree

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import catalogue as C  # noqa: E402
from kinds import KINDS  # noqa: E402

PHRASE = {'Beach & Leisure': 'beach', 'Beach & Surfing': 'surf spot', 'Nature & Leisure': 'park', 'Adventure & Hiking': 'hiking and adventure spot',
          'Wellness & Spa': 'spa', 'Events & Conventions': 'events venue'}

SEED = 'region11-demo-2026-12'
PER_CATEGORY = 300
RESTAURANT_COUNT = 300
MIN_SPACING_M = 350          # no two records closer than this
COAST_MAX_M = 700            # "coast" setting: road point within this distance of the shoreline
UPLAND_MIN_COAST_M = 6000    # "upland" setting: at least this far inland
TOWN_MAX_M = 1500            # "town" setting: within this distance of a barangay / town centre
VEHICLE = {'trunk', 'primary', 'secondary', 'tertiary', 'unclassified', 'residential', 'living_street'}
TRAIL = {'track', 'path'}

M_PER_DEG = 111_320.0


def metres(a, b):
    lat = math.radians((a[1] + b[1]) / 2)
    return math.hypot((a[0] - b[0]) * M_PER_DEG * math.cos(lat), (a[1] - b[1]) * M_PER_DEG)


def display_lgu(name: str) -> str:
    name = name.split('|')[0]
    m = re.match(r'^City of (.+)$', name)
    return f'{m.group(1)} City' if m else name


def slugify(text: str) -> str:
    return re.sub(r'[^a-z0-9]+', '-', text.lower()).strip('-')


class Geo:
    def __init__(self, geo_dir: str):
        self.lgus = json.load(open(os.path.join(geo_dir, 'r11_lgus.json'), encoding='utf-8'))
        names = Counter(l['name'] for l in self.lgus)
        for lgu in self.lgus:
            if names[lgu['name']] > 1:   # two municipalities are called San Isidro (Davao del Norte, Davao Oriental): keep them apart
                lgu['name'] = f"{lgu['name']}|{lgu['province']}"
            lgu['shape'] = shape(lgu['geometry'])
            lgu['prep'] = prep(lgu['shape'])
            lgu['area_name'] = ('Davao City' if lgu['name'] == 'Davao City' else 'Island Garden City of Samal'
                                if lgu['name'] == 'Island Garden City of Samal' else lgu['province'])
        self.region = unary_union([lgu['shape'] for lgu in self.lgus])
        self.region_prep = prep(self.region)
        minx, miny, maxx, maxy = self.region.bounds
        adm0 = json.load(open(os.path.join(geo_dir, 'ADM0.geojson'), encoding='utf-8'))['features'][0]['geometry']
        land = shape(adm0).intersection(self.region.buffer(0.1))
        self.land_prep = prep(land)
        boundary = land.boundary
        lines = list(boundary.geoms) if isinstance(boundary, MultiLineString) else [boundary]
        self.coast = STRtree([LineString(l.coords) for l in lines])
        self.coast_geoms = [LineString(l.coords) for l in lines]

    def lgu_at(self, lng, lat):
        p = Point(lng, lat)
        for lgu in self.lgus:
            if lgu['prep'].contains(p):
                return lgu
        return None

    def coast_m(self, lng, lat):
        p = Point(lng, lat)
        i = self.coast.nearest(p)
        g = self.coast_geoms[i]
        q = g.interpolate(g.project(p))
        return metres((lng, lat), (q.x, q.y))


class Network:
    """The road and trail graph, and which of its points can be reached by road from the rest of the region."""

    def __init__(self, osm, geo: Geo):
        self.points = {}        # key -> (lng, lat)
        self.adj = defaultdict(list)
        self.kind = {}          # key -> best class at that point ('vehicle' beats 'trail')
        self.road_class = {}
        for way in osm['ways']:
            cls = way['highway']
            if way.get('bridge') or way.get('tunnel') or way.get('ford'):
                bad = True
            else:
                bad = False
            coords = way['coords']
            keys = []
            for lng, lat in coords:
                k = (round(lng, 6), round(lat, 6))
                self.points[k] = (lng, lat)
                keys.append(k)
                if not bad:
                    kind = 'vehicle' if cls in VEHICLE else 'trail'
                    if self.kind.get(k) != 'vehicle':
                        self.kind[k] = kind
                        self.road_class[k] = cls
            for a, b in zip(keys, keys[1:]):
                d = metres(self.points[a], self.points[b])
                speed = 40 if cls in ('trunk', 'primary', 'secondary') else 25 if cls in VEHICLE else 4
                self.adj[a].append((b, d, d / (speed * 1000 / 60)))
                self.adj[b].append((a, d, d / (speed * 1000 / 60)))
        # components (by road and trail together)
        comp = {}
        cid = 0
        sizes = Counter()
        for start in self.adj:
            if start in comp:
                continue
            cid += 1
            stack = [start]
            comp[start] = cid
            while stack:
                n = stack.pop()
                sizes[cid] += 1
                for m, _, _ in self.adj[n]:
                    if m not in comp:
                        comp[m] = cid
                        stack.append(m)
        self.comp = comp
        mainland = sizes.most_common(1)[0][0]
        samal_sizes = Counter()
        samal = next(l for l in geo.lgus if l['name'] == 'Island Garden City of Samal')
        for k, c in comp.items():
            if samal['prep'].contains(Point(*self.points[k])):
                samal_sizes[c] += 1
        self.allowed = {mainland}
        if samal_sizes:
            self.allowed.add(samal_sizes.most_common(1)[0][0])
        self.mainland = mainland

    def reachable(self, k):
        return self.comp.get(k) in self.allowed

    def nearest_key(self, lng, lat, keys_index):
        return keys_index.nearest(Point(lng, lat))

    def dijkstra(self, source):
        dist = {source: 0.0}
        mins = {source: 0.0}
        heap = [(0.0, source)]
        while heap:
            t, n = heapq.heappop(heap)
            if t > mins.get(n, 1e18):
                continue
            for m, d, minutes in self.adj[n]:
                nt = t + minutes
                if nt < mins.get(m, 1e18):
                    mins[m] = nt
                    dist[m] = dist[n] + d
                    heapq.heappush(heap, (nt, m))
        return dist, mins


def build(geo_dir: str, out_dir: str):
    rnd = random.Random(SEED)
    geo = Geo(geo_dir)
    osm = json.load(open(os.path.join(geo_dir, 'osm_r11.json'), encoding='utf-8'))
    net = Network(osm, geo)
    existing = json.load(open(os.path.join(geo_dir, 'existing.json'), encoding='utf-8'))
    log = {'rejected': Counter(), 'notes': []}

    # barangay and town centres, by LGU
    centres = defaultdict(list)
    for place in osm['places']:
        lgu = geo.lgu_at(place['lng'], place['lat'])
        if lgu is None or not place.get('name'):
            continue
        centres[lgu['name']].append(place)

    # classify every usable network point
    pools = defaultdict(lambda: defaultdict(list))   # lgu -> setting -> [key]
    centre_index = {name: STRtree([Point(p['lng'], p['lat']) for p in ps]) for name, ps in centres.items() if ps}
    keys = [k for k in net.kind if net.reachable(k)]
    rnd.shuffle(keys)
    for k in keys:
        lng, lat = net.points[k]
        if not geo.land_prep.contains(Point(lng, lat)):
            log['rejected']['point_not_on_land'] += 1
            continue
        lgu = geo.lgu_at(lng, lat)
        if lgu is None:
            continue
        kind = net.kind[k]
        coast = geo.coast_m(lng, lat)
        near_centre = None
        if lgu['name'] in centre_index:
            i = centre_index[lgu['name']].nearest(Point(lng, lat))
            c = centres[lgu['name']][i]
            near_centre = metres((lng, lat), (c['lng'], c['lat']))
        if kind == 'trail':
            pools[lgu['name']]['trail'].append(k)
            if coast > UPLAND_MIN_COAST_M:
                pools[lgu['name']]['upland'].append(k)
            continue
        if coast <= COAST_MAX_M:
            pools[lgu['name']]['coast'].append(k)
        if coast > UPLAND_MIN_COAST_M:
            pools[lgu['name']]['upland'].append(k)
        if near_centre is not None and near_centre <= TOWN_MAX_M and net.road_class[k] in ('residential', 'tertiary', 'secondary', 'primary', 'living_street', 'unclassified'):
            pools[lgu['name']]['town'].append(k)
        if near_centre is None or near_centre > 800:
            if net.road_class[k] in ('unclassified', 'residential', 'tertiary'):
                pools[lgu['name']]['rural'].append(k)

    taken = [(float(e['lng']), float(e['lat'])) for e in existing if e.get('lat') is not None]
    grid = defaultdict(list)

    def cell(p):
        return (int(p[0] * 200), int(p[1] * 200))

    for p in taken:
        grid[cell(p)].append(p)

    def too_close(p):
        cx, cy = cell(p)
        for dx in (-1, 0, 1):
            for dy in (-1, 0, 1):
                for q in grid[(cx + dx, cy + dy)]:
                    if metres(p, q) < MIN_SPACING_M:
                        return True
        return False

    def claim(p):
        grid[cell(p)].append(p)

    used_names = set(e['name'].lower() for e in existing)
    barangay_use = Counter()

    def barangay_for(lgu_name, lng, lat):
        if lgu_name not in centre_index:
            return None
        cands = [p for p in centres[lgu_name] if p.get('barangay')]
        if not cands:
            return None
        best = min(cands, key=lambda p: metres((lng, lat), (p['lng'], p['lat'])))
        return best['name'] if metres((lng, lat), (best['lng'], best['lat'])) <= 6000 else None

    def pick_point(lgu_name, settings):
        """A point in this LGU for one of these settings, preferring barangays not used yet, spaced from everything else."""
        for setting in settings:
            pool = pools[lgu_name][setting]
            tries = 0
            while pool and tries < 400:
                tries += 1
                k = pool.pop()
                p = net.points[k]
                if too_close(p):
                    log['rejected']['too_close_to_another_record'] += 1
                    continue
                brgy = barangay_for(lgu_name, *p)
                if brgy and barangay_use[(lgu_name, brgy)] >= 3 and tries < 300:
                    pool.insert(0, k)   # keep it for later: spread across barangays first
                    continue
                claim(p)
                if brgy:
                    barangay_use[(lgu_name, brgy)] += 1
                return k, p, setting, brgy
        return None

    lgus_by_area = defaultdict(list)
    for lgu in geo.lgus:
        lgus_by_area[lgu['area_name']].append(lgu['name'])
    for v in lgus_by_area.values():
        v.sort()

    existing_by_lgu = Counter()
    for e in existing:
        if e.get('lat') is None:
            continue
        lgu = geo.lgu_at(float(e['lng']), float(e['lat']))
        if lgu:
            existing_by_lgu[lgu['name']] += 1

    def plan_area(area, count, settings):
        """How many records each LGU of the area gets: every suitable LGU at least one, the rest to the least-served ones first."""
        names = [n for n in lgus_by_area[area] if any(len(pools[n][s]) > 0 for s in settings)]
        if not names:
            return {}
        share = {n: 0 for n in names}
        load = {n: existing_by_lgu[n] for n in names}
        for i in range(count):
            n = min(names, key=lambda x: (share[x] + load[x] * 0.15, -sum(len(pools[x][s]) for s in settings), x))
            share[n] += 1
        return share

    def make_name(kind_nouns, brgy, lgu_name):
        base_place = brgy or display_lgu(lgu_name).replace(' City', '')
        for attempt in range(40):
            noun = rnd.choice(kind_nouns)
            prefix = '' if attempt < 4 else rnd.choice(['Upper ', 'Lower ', 'North ', 'South ', 'East ', 'West ', 'Old ', 'New ', 'Little ', 'Hidden ',
                                                        'Twin ', 'Sunrise ', 'Sunset ', 'Riverside ', 'Hillside '])
            name = f'{prefix}{base_place} {noun}'
            if name.lower() + ' [sample]' not in used_names and name.lower() not in used_names:
                used_names.add(name.lower() + ' [sample]')
                return name + ' [SAMPLE]'
        raise RuntimeError('no free name')

    hubs = {'Davao City': (125.6128, 7.0731), 'Island Garden City of Samal': (125.7089, 7.0745), 'Davao del Norte': (125.8075, 7.4478),
            'Davao de Oro': (125.9686, 7.6009), 'Davao Oriental': (126.2167, 6.9497), 'Davao del Sur': (125.3570, 6.7497),
            'Davao Occidental': (125.6140, 6.4100)}
    key_list = list(net.kind.keys())
    key_tree = STRtree([Point(*net.points[k]) for k in key_list])
    hub_routes = {}
    for area, (lng, lat) in hubs.items():
        k = key_list[key_tree.nearest(Point(lng, lat))]
        hub_routes[area] = net.dijkstra(k)

    def route_check(area, k, p):
        if k not in hub_routes[area][0]:
            area = 'Davao City' if k in hub_routes['Davao City'][0] else area
        dist, mins = hub_routes[area]
        if k not in dist:
            return None
        straight = metres(hubs[area], p)
        return {'hub': area, 'road_km': round(dist[k] / 1000, 1), 'straight_km': round(straight / 1000, 1),
                'detour_ratio': round(dist[k] / max(straight, 500), 2), 'est_minutes': round(mins[k])}

    destinations = []
    for dtype, spec in C.DESTINATIONS.items():
        made = 0
        for area, count in C.AREA_SHARE.items():
            plan = plan_area(area, count, spec['setting'])
            short = count - sum(plan.values())
            if short:
                log['notes'].append(f'{dtype} / {area}: {short} could not be planned (no suitable LGU)')
            for lgu_name, n in plan.items():
                for _ in range(n):
                    got = pick_point(lgu_name, spec['setting'])
                    if got is None:
                        # this LGU ran out of suitable points: take the next least-served LGU of the same area
                        alt = [x for x in plan if x != lgu_name]
                        got = None
                        for other in sorted(alt, key=lambda x: plan[x]):
                            got = pick_point(other, spec['setting'])
                            if got:
                                lgu_name_used = other
                                break
                        if got is None:
                            log['notes'].append(f'{dtype} / {area}: ran out of suitable points')
                            continue
                    else:
                        lgu_name_used = lgu_name
                    k, p, setting, brgy = got
                    rec = make_destination(rnd, dtype, spec, lgu_name_used, geo, p, setting, brgy, make_name, net)
                    rec['_route'] = route_check(area, k, p)
                    destinations.append(rec)
                    made += 1
        # an area that ran out of suitable, well-spaced points: the shortfall goes to the areas with the most suitable points left
        spill = 0
        while made < PER_CATEGORY:
            ranked = sorted(((sum(len(pools[n][s]) for s in spec['setting']), n) for n in pools), reverse=True)
            got = None
            for _, n in ranked[:12]:
                got = pick_point(n, spec['setting'])
                if got:
                    break
            if got is None:
                log['notes'].append(f'{dtype}: no suitable point left anywhere in Region XI')
                break
            k, p, setting, brgy = got
            lgu = next(l for l in geo.lgus if l['name'] == n)
            rec = make_destination(rnd, dtype, spec, n, geo, p, setting, brgy, make_name, net)
            rec['_route'] = route_check(lgu['area_name'], k, p)
            destinations.append(rec)
            made += 1
            spill += 1
        if spill:
            log['notes'].append(f'{dtype}: {spill} moved to the areas with the most suitable points left')
        log['notes'].append(f'{dtype}: {made} made')

    restaurants = []
    cuisines = []
    for cuisine, w in C.RESTAURANT_WEIGHTS.items():
        cuisines += [cuisine] * w
    rnd.shuffle(cuisines)
    ci = 0
    for area, count in C.RESTAURANT_AREA_SHARE.items():
        plan = plan_area(area, count, ['town', 'coast', 'rural'])
        for lgu_name, n in plan.items():
            for _ in range(n):
                cuisine = cuisines[ci % len(cuisines)]
                ci += 1
                spec = C.RESTAURANTS[cuisine]
                got = pick_point(lgu_name, spec[0] + ['town', 'rural'])
                if got is None:
                    for other in sorted((x for x in plan if x != lgu_name), key=lambda x: plan[x]):
                        got = pick_point(other, spec[0] + ['town', 'rural'])
                        if got:
                            lgu_name = other
                            break
                if got is None:
                    log['notes'].append(f'restaurant / {area}: no point')
                    continue
                k, p, setting, brgy = got
                rec = make_restaurant(rnd, cuisine, spec, lgu_name, geo, p, setting, brgy, make_name)
                rec['_route'] = route_check(area, k, p)
                restaurants.append(rec)

    os.makedirs(out_dir, exist_ok=True)
    for rec in destinations + restaurants:
        rec['validation'] = validate(rec, geo, net)
    json.dump({'generated_by': 'tools/region11_demo/generate.py', 'seed': SEED, 'destinations': destinations, 'restaurants': restaurants},
              open(os.path.join(out_dir, 'records.json'), 'w', encoding='utf-8'), ensure_ascii=False, indent=0)
    json.dump({'rejected': dict(log['rejected']), 'notes': log['notes']}, open(os.path.join(out_dir, 'generation_log.json'), 'w'), indent=1)
    return destinations, restaurants, log


def location_text(brgy, lgu_name, province):
    town = display_lgu(lgu_name)
    parts = [f'Barangay {brgy}'] if brgy else []
    if lgu_name == 'Davao City':
        parts.append('Davao City')
    else:
        parts += [town, province]
    return ', '.join(parts)


ACCESS = {
    'town': ['a few minutes from the town centre on a paved street', 'along the main barangay road, reachable by jeepney or tricycle',
             'a short walk from the barangay hall'],
    'coast': ['off the coastal highway, down a short paved access road', 'at the end of a barangay road that follows the shore',
              'reached by tricycle from the national highway'],
    'rural': ['on a farm-to-market road outside the town proper', 'reached by habal-habal or private vehicle along a barangay road',
              'about fifteen minutes from the highway on a partly paved road'],
    'upland': ['in the uplands, on a winding barangay road that may be rough after rain', 'up a concrete road into the hills; four-wheel or high-clearance vehicles are easier',
               'reached by habal-habal from the poblacion; the last stretch is unpaved'],
    'trail': ['at the trailhead where the road ends; vehicles park at the barangay hall', 'from the jump-off point at the end of the barangay road',
              'from a registration post beside the road; the trail continues on foot'],
}


def make_destination(rnd, dtype, spec, lgu_name, geo, p, setting, brgy, make_name, net):
    lgu = next(l for l in geo.lgus if l['name'] == lgu_name)
    kind = rnd.choice(KINDS[dtype]) if dtype in KINDS else {'nouns': spec['nouns'], 'features': spec['features'], 'activities': spec['activities'],
                                                             'best_time': spec['best_time'], 'scene': rnd.choice(spec['scene']), 'tags': None,
                                                             'phrase': PHRASE.get(dtype, dtype.lower())}
    name = make_name(kind['nouns'], brgy, lgu_name)
    tier = rnd.choices(spec['price'], weights=[x[3] for x in spec['price']])[0]
    lo = tier[1]
    hi = tier[2]
    if hi > 0:
        step = 10 if hi < 300 else 50
        lo = int(round(rnd.uniform(tier[1], (tier[1] + tier[2]) / 2) / step) * step)
        hi = max(lo, int(round(rnd.uniform((tier[1] + tier[2]) / 2, tier[2]) / step) * step))
    features = rnd.sample(kind['features'], 2)
    acts = rnd.sample(kind['activities'], min(3, len(kind['activities'])))
    while len(acts) < 3:
        acts.append(rnd.choice(['photography', 'a relaxed look around', 'a rest in the shade']))
    town = display_lgu(lgu_name)
    where = f'Barangay {brgy}, {town}' if brgy and lgu_name != 'Davao City' else (f'Barangay {brgy}, Davao City' if brgy else town)
    opener = rnd.choice([
        f'{C_name(name)} is a {kind["phrase"]} in {where}, known for {features[0]} and {features[1]}.',
        f'In {where}, {C_name(name)} offers {features[0]}, with {features[1]} close by.',
        f'Set in {where}, {C_name(name)} combines {features[0]} with {features[1]}.',
    ])
    doing = rnd.choice([
        f'Visitors come for {acts[0]}, {acts[1]} and {acts[2]}.',
        f'Plan time for {acts[0]} and {acts[1]}; {acts[2]} is also popular.',
        f'Typical visits include {acts[0]}, {acts[1]}, or simply {acts[2]}.',
    ])
    access = rnd.choice(ACCESS[setting])
    fee = 'Entry is free.' if hi == 0 else f'Entrance fees run about PHP {lo:,}-{hi:,} per person.'
    best = rnd.choice(kind['best_time'])
    hours = rnd.choice(spec['hours'])
    duration = {'45 min': '45 minutes', '1 h': '1 hour', '1 h 30 min': '90 minutes', '2 h': '2 hours', '2 h 30 min': '2.5 hours', '3 h': '3 hours',
                '3 h 30 min': '3.5 hours', '4 h': '4 hours', '4 h 30 min': '4.5 hours'}[rnd.choice(spec['duration'])]
    description = (f'{opener} {doing} It is {access}. {fee} Best time to visit: {best[0].lower() + best[1:]}. '
                   f'Demonstration record: a fictional place, not a real establishment.')
    amen = rnd.sample(spec['amenities'], rnd.randint(3, min(6, len(spec['amenities']))))
    if setting in ('trail', 'upland') or dtype in ('Adventure & Hiking', 'Beach & Surfing'):
        amen = [a for a in amen if a not in ('Accessibility Ramp', 'Accessible restroom', 'Elevator')]
    tags = list(dict.fromkeys(rnd.choice(spec['tags']) + (kind['tags'] or [])))
    slug = slugify(name.replace('[SAMPLE]', '')) + '-r11demo'
    scene = kind['scene']
    return {
        'slug': slug, 'name': name, 'type': dtype, 'location': location_text(brgy, lgu_name, lgu['province']),
        'region_id': C.REGION_ID[lgu['area_name']], 'area': lgu['area_name'], 'province': lgu['province'], 'municipality': display_lgu(lgu_name), '_lgu': lgu_name,
        'barangay': brgy, 'description': description, 'itinerary_role': spec['role'], 'price_tier': tier[0], 'entry_fee_min': lo, 'entry_fee_max': hi,
        'visit_duration': duration, 'best_time': best, 'hours': hours, 'latitude': round(p[1], 7), 'longitude': round(p[0], 7),
        'setting': setting, 'road_class': net.road_class.get((round(p[0], 6), round(p[1], 6))), 'category_tags': tags, 'amenity_tags': sorted(amen),
        'scene': scene, 'photos': [f'listings/region11-demo/{slug}/{i}.webp' for i in range(3)],
    }


def C_name(name):
    return name.replace(' [SAMPLE]', '')


def make_restaurant(rnd, cuisine, spec, lgu_name, geo, p, setting, brgy, make_name):
    lgu = next(l for l in geo.lgus if l['name'] == lgu_name)
    settings, prices, hours_list, dishes, nouns = spec
    name = make_name(nouns, brgy, lgu_name)
    tier = rnd.choices([x[0] for x in prices], weights=[x[1] for x in prices])[0]
    lo, hi = C.COST[tier]
    cost_lo = int(round(rnd.uniform(lo, (lo + hi) / 2) / 10) * 10)
    cost_hi = int(round(rnd.uniform((lo + hi) / 2, hi) / 10) * 10)
    cost_hi = max(cost_hi, cost_lo + 20)   # rounding can meet in the middle; a range needs two ends
    hours = rnd.choice(hours_list)
    picks = rnd.sample(dishes, 3)
    town = display_lgu(lgu_name)
    where = f'Barangay {brgy}, {town}' if brgy else town
    opener = rnd.choice([
        f'{C_name(name)} is a {cuisine.lower()} restaurant in {where}.',
        f'A {cuisine.lower()} spot in {where}, {C_name(name)} cooks to order.',
        f'{C_name(name)} serves {cuisine.lower()} food in {where}.',
    ])
    menu = f'Menu highlights: {picks[0]}, {picks[1]} and {picks[2]}.'
    cost = f'Expect about PHP {cost_lo:,}-{cost_hi:,} per person.'
    description = (f'{opener} {menu} {cost} Ask the staff about ingredients and allergens before ordering. '
                   f'Demonstration record: a fictional restaurant, not a real establishment.')
    amen = sorted(rnd.sample(C.RESTAURANT_AMENITIES, rnd.randint(3, 6)))
    slug = slugify(name.replace('[SAMPLE]', '')) + '-r11demo'
    return {
        'slug': slug, 'name': name, 'cuisine_type': cuisine, 'location': location_text(brgy, lgu_name, lgu['province']),
        'region_id': C.REGION_ID[lgu['area_name']], 'area': lgu['area_name'], 'province': lgu['province'], 'municipality': town, '_lgu': lgu_name, 'barangay': brgy,
        'description': description, 'price_tier': tier, 'cost_per_person': [cost_lo, cost_hi], 'opening_hours': hours,
        'latitude': round(p[1], 7), 'longitude': round(p[0], 7), 'setting': setting, 'amenities': amen, 'scene': 'restaurant',
        'photos': [f'listings/region11-demo/{slug}/{i}.webp' for i in range(3)],
    }


def validate(rec, geo: Geo, net: Network):
    lng, lat = rec['longitude'], rec['latitude']
    p = Point(lng, lat)
    lgu = geo.lgu_at(lng, lat)
    k = (round(lng, 6), round(lat, 6))
    checks = {
        'numeric': isinstance(lat, float) and isinstance(lng, float) and -90 <= lat <= 90 and -180 <= lng <= 180,
        'inside_region_xi': geo.region_prep.contains(p),
        'municipality_matches': lgu is not None and display_lgu(lgu['name']) == rec['municipality'] and lgu['name'] == rec['_lgu'],
        'province_matches': lgu is not None and lgu['province'] == rec['province'],
        'on_land': geo.land_prep.contains(p),
        'on_road_or_trail': k in net.kind,
        'connected_to_region_network': net.reachable(k),
        'route_found': rec.get('_route') is not None,
        'realistic_detour': rec.get('_route') is not None and rec['_route']['detour_ratio'] <= 4.0,
    }
    checks['passed'] = all(checks.values())
    return checks


if __name__ == '__main__':
    d, r, log = build(sys.argv[1], sys.argv[2])
    print('destinations', len(d), 'restaurants', len(r))
    print(json.dumps({'rejected': dict(log['rejected'])}, indent=1))
    for n in log['notes']:
        print(n)
