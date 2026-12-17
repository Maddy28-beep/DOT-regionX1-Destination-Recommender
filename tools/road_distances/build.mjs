/*
 * Builds database/data/road-distances.bin: road kilometres between points spread over Region XI.
 *
 *     node build.mjs <osm_r11.json> <places.json> <output.bin>
 *
 * osm_r11.json comes from tools/region11_demo/extract_osm.py; places.json is a list of {"la": latitude, "lo": longitude} of the
 * listings in the system. Road data: OpenStreetMap contributors (ODbL).
 *
 * A "stop" is a road point. Stops are chosen so that every listing and settlement near a road has one close by. The table holds the
 * length of the quickest road route between every two stops. Islands are joined to the nearest shore, Samal by the Sasa - Babak ferry.
 *
 * File, little endian: "RDK1", uint16 number of stops, each stop as two int32 (latitude, longitude, x 1,000,000), then the lower
 * triangle of the table, row by row, as uint16 in units of 0.1 km.
 */
import fs from 'node:fs';

const KMH = { trunk: 45, primary: 45, secondary: 40, tertiary: 32, unclassified: 25, residential: 20, living_street: 12, track: 10 };
const SASA = [7.131731, 125.663388], BABAK = [7.134136, 125.684082], TALIKUD = [6.93862, 125.718185], KAPUTIAN = [6.966351, 125.724589];
const KX = 110.45, KY = 110.6; // km per degree of longitude / latitude around 7 degrees north

const [osmFile, placesFile, outFile] = process.argv.slice(2);
const osm = JSON.parse(fs.readFileSync(osmFile, 'utf8'));
const ids = new Map(), X = [], Y = [];
const ea = [], eb = [], ek = [], em = [];
const gap = (p, q) => Math.hypot(X[p] - X[q], Y[p] - Y[q]);
const node = (lng, lat) => {
    const k = lng.toFixed(6) + ',' + lat.toFixed(6);
    let i = ids.get(k);
    if (i === undefined) { i = X.length; ids.set(k, i); X.push(lng * KX); Y.push(lat * KY); }
    return i;
};
const join = (p, q, km, minutes) => { ea.push(p); eb.push(q); ek.push(km); em.push(minutes); };
for (const way of osm.ways) {
    const v = KMH[way.highway];
    if (!v) continue;
    let last = -1;
    for (const [lng, lat] of way.coords) {
        const n = node(lng, lat);
        if (last >= 0 && last !== n) join(last, n, gap(last, n), gap(last, n) / v * 60);
        last = n;
    }
}
const N = X.length;

// which road points hang together
const up = Int32Array.from({ length: N }, (_, i) => i);
const root = (i) => { while (up[i] !== i) { up[i] = up[up[i]]; i = up[i]; } return i; };
for (let i = 0; i < ea.length; i++) up[root(ea[i])] = root(eb[i]);
const size = new Map();
for (let i = 0; i < N; i++) { const r = root(i); size.set(r, (size.get(r) ?? 0) + 1); }
const part = Int32Array.from({ length: N }, (_, i) => root(i));
const mainPart = [...size].sort((a, b) => b[1] - a[1])[0][0];

// nearest road point that passes a test, by a 1 km grid
const grid = new Map();
for (let i = 0; i < N; i++) { const k = Math.floor(X[i]) * 10000 + Math.floor(Y[i]); let g = grid.get(k); if (!g) grid.set(k, g = []); g.push(i); }
const nearest = (x, y, ok, max = 60) => {
    const cx = Math.floor(x), cy = Math.floor(y);
    let best = -1, bd = Infinity;
    for (let r = 0; r <= max && r - 1 < bd; r++) {
        for (let dx = -r; dx <= r; dx++) for (let dy = -r; dy <= r; dy++) {
            if (Math.max(Math.abs(dx), Math.abs(dy)) !== r) continue;
            for (const i of grid.get((cx + dx) * 10000 + cy + dy) ?? []) {
                const d = Math.hypot(X[i] - x, Y[i] - y);
                if (d < bd && ok(i)) { bd = d; best = i; }
            }
        }
    }
    return [best, bd];
};
const at = ([lat, lng], ok = () => true) => nearest(lng * KX, lat * KY, ok)[0];

const babak = at(BABAK), kaputian = at(KAPUTIAN), talikud = at(TALIKUD);
const sasa = at(SASA, (i) => part[i] === mainPart);
join(sasa, babak, gap(sasa, babak), 20); // the planner adds the crossing time itself
join(talikud, kaputian, gap(talikud, kaputian), 25);
const base = new Set([mainPart, part[babak], part[talikud]]);
console.log('road points', N, 'largest part', size.get(mainPart), 'Samal', size.get(part[babak]), 'Talikud', size.get(part[talikud]));
const members = new Map();
for (let i = 0; i < N; i++) if (!base.has(part[i]) && size.get(part[i]) >= 8) { let m = members.get(part[i]); if (!m) members.set(part[i], m = []); m.push(i); }
for (const m of members.values()) {
    let best = null;
    for (const i of m.filter((_, j) => j % Math.ceil(m.length / 60) === 0)) {
        const [j, d] = nearest(X[i], Y[i], (q) => base.has(part[q]));
        if (j >= 0 && (!best || d < best[2])) best = [i, j, d];
    }
    if (best) join(best[0], best[1], best[2] * 1.1, best[2] / 15 * 60 + 10);
}

// stops: road points near the listings first, then near the settlements
const stops = [], near = new Map();
const add = (lat, lng, apart) => {
    const [n, d] = nearest(lng * KX, lat * KY, (i) => size.get(part[i]) >= 8, 25);
    if (n < 0 || d > 25) return;
    const cx = Math.floor(X[n] / 2), cy = Math.floor(Y[n] / 2);
    for (let a = -1; a <= 1; a++) for (let b = -1; b <= 1; b++) for (const m of near.get((cx + a) * 10000 + cy + b) ?? []) if (gap(m, n) < apart) return;
    stops.push(n);
    const k = cx * 10000 + cy;
    near.set(k, [...(near.get(k) ?? []), n]);
};
for (const w of [SASA, BABAK, TALIKUD, KAPUTIAN]) add(...w, 0.1);
for (const r of JSON.parse(fs.readFileSync(placesFile, 'utf8'))) add(r.la, r.lo, 1.5);
for (const r of osm.places) add(r.lat, r.lng, 2);
console.log('stops', stops.length);

// road points with exactly two neighbours only bend the road: keep the junctions, dead ends and stops
let adj = Array.from({ length: N }, () => new Map());
for (let i = 0; i < ea.length; i++) {
    const old = adj[ea[i]].get(eb[i]);
    if (!old || em[i] < old[1]) { adj[ea[i]].set(eb[i], [ek[i], em[i]]); adj[eb[i]].set(ea[i], [ek[i], em[i]]); }
}
const keep = new Uint8Array(N);
for (const s of stops) keep[s] = 1;
for (let i = 0; i < N; i++) {
    if (keep[i] || adj[i].size !== 2) continue;
    const [[p, e], [q, f]] = [...adj[i]];
    const sum = [e[0] + f[0], e[1] + f[1]], old = adj[p].get(q);
    adj[p].delete(i); adj[q].delete(i); adj[i].clear();
    if (!old || sum[1] < old[1]) { adj[p].set(q, sum); adj[q].set(p, sum); }
}
const num = new Int32Array(N).fill(-1);
let M = 0;
for (let i = 0; i < N; i++) if (adj[i].size || keep[i]) num[i] = M++;
const first = new Int32Array(M + 1), to = [], km = [], min = [];
for (let i = 0; i < N; i++) if (num[i] >= 0) { for (const [j, e] of adj[i]) { to.push(num[j]); km.push(e[0]); min.push(e[1]); } first[num[i] + 1] = to.length; }
const TO = Int32Array.from(to), LEN = Float32Array.from(km), MIN = Float32Array.from(min);
adj = null;
console.log('junctions', M);

const S = stops.length, table = new Uint16Array(S * (S - 1) / 2), minutes = new Float64Array(M), dist = new Float64Array(M);
const heapN = new Int32Array(TO.length + 8), heapV = new Float64Array(TO.length + 8);
let far = 0;
for (let s = 0; s < S; s++) {
    minutes.fill(Infinity);
    let h = 0;
    const push = (v, n) => { let i = h++; while (i) { const p = (i - 1) >> 1; if (heapV[p] <= v) break; heapV[i] = heapV[p]; heapN[i] = heapN[p]; i = p; } heapV[i] = v; heapN[i] = n; };
    minutes[num[stops[s]]] = 0; dist[num[stops[s]]] = 0;
    push(0, num[stops[s]]);
    while (h) {
        const v = heapV[0], n = heapN[0], lv = heapV[--h], ln = heapN[h];
        let i = 0;
        for (;;) { let c = 2 * i + 1; if (c >= h) break; if (c + 1 < h && heapV[c + 1] < heapV[c]) c++; if (heapV[c] >= lv) break; heapV[i] = heapV[c]; heapN[i] = heapN[c]; i = c; }
        heapV[i] = lv; heapN[i] = ln;
        if (v > minutes[n]) continue;
        for (let e = first[n]; e < first[n + 1]; e++) {
            const t = v + MIN[e];
            if (t < minutes[TO[e]]) { minutes[TO[e]] = t; dist[TO[e]] = dist[n] + LEN[e]; push(t, TO[e]); }
        }
    }
    for (let o = 0; o < s; o++) {
        const n = num[stops[o]];
        if (minutes[n] === Infinity) { far++; table[s * (s - 1) / 2 + o] = 65535; } else table[s * (s - 1) / 2 + o] = Math.min(65535, Math.round(dist[n] * 10));
    }
    if (s % 300 === 0) console.log(s);
}
const head = Buffer.alloc(6 + 8 * S);
head.write('RDK1', 0, 'latin1');
head.writeUInt16LE(S, 4);
stops.forEach((n, i) => { head.writeInt32LE(Math.round(Y[n] / KY * 1e6), 6 + 8 * i); head.writeInt32LE(Math.round(X[n] / KX * 1e6), 10 + 8 * i); });
fs.writeFileSync(outFile, Buffer.concat([head, Buffer.from(table.buffer)]));
console.log('written', head.length + table.byteLength, 'bytes, unreachable pairs', far);
