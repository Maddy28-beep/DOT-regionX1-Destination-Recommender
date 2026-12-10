"""Draws the three pictures of every record in records.json and checks they are all different.

    python render_all.py <records.json> <public storage root> <report.json>

Pictures go to <root>/listings/region11-demo/<slug>/<0|1|2>.webp (960 x 640, WebP). Duplicates are checked two ways: exact
(SHA-1 of the file) and near (64-bit difference hash; two pictures closer than NEAR_BITS bits count as near-duplicates and the
record is redrawn with a new variation). Deterministic.
"""
from __future__ import annotations

import hashlib
import io
import json
import os
import sys
from concurrent.futures import ProcessPoolExecutor

import numpy as np
from PIL import Image

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from illustrate import render  # noqa: E402

NEAR_BITS = 6


def dhash(img: Image.Image) -> int:
    g = np.asarray(img.convert('L').resize((9, 8), Image.LANCZOS), dtype=np.int16)
    bits = (g[:, 1:] > g[:, :-1]).flatten()
    return int(''.join('1' if b else '0' for b in bits), 2)


def draw(job):
    slug, scene, root, variant = job
    out = []
    for shot in range(3):
        img = render(scene, f'{slug}#{variant}', shot)
        buf = io.BytesIO()
        img.save(buf, 'WEBP', quality=74, method=4)
        data = buf.getvalue()
        path = os.path.join(root, 'listings', 'region11-demo', slug)
        os.makedirs(path, exist_ok=True)
        with open(os.path.join(path, f'{shot}.webp'), 'wb') as f:
            f.write(data)
        # hashed as stored (after WebP compression), which is what a visitor sees
        out.append({'sha1': hashlib.sha1(data).hexdigest(), 'dhash': dhash(Image.open(io.BytesIO(data))), 'bytes': len(data)})
    return slug, variant, out


def main():
    data = json.load(open(sys.argv[1], encoding='utf-8'))
    root = sys.argv[2]
    records = [(r['slug'], r['scene']) for r in data['destinations'] + data['restaurants']]
    variant = {slug: 0 for slug, _ in records}
    results = {}
    pending = records
    with ProcessPoolExecutor() as pool:
        for round_ in range(30):
            for slug, v, out in pool.map(draw, [(s, sc, root, variant[s]) for s, sc in pending], chunksize=16):
                results[slug] = out
            # find exact and near duplicates across everything drawn so far
            hashes = [(slug, i, o['dhash'], o['sha1']) for slug, outs in results.items() for i, o in enumerate(outs)]
            arr = np.array([h[2] for h in hashes], dtype=np.uint64)
            seen_sha = {}
            redo = set()
            for slug, i, dh, sha in hashes:
                if sha in seen_sha and seen_sha[sha] != slug:
                    redo.add(slug)
                seen_sha.setdefault(sha, slug)
            for idx in range(len(arr)):
                x = np.bitwise_xor(arr[idx + 1:], arr[idx])
                dist = np.unpackbits(x.view(np.uint8).reshape(-1, 8), axis=1).sum(axis=1) if len(x) else np.array([])
                for j in np.nonzero(dist < NEAR_BITS)[0]:
                    other = hashes[idx + 1 + j][0]
                    if other != hashes[idx][0]:
                        redo.add(other)
            print(f'round {round_}: drawn {len(pending)}, near or exact duplicates to redraw {len(redo)}')
            if not redo:
                break
            for s in redo:
                variant[s] += 1
            pending = [(s, sc) for s, sc in records if s in redo]
    total = sum(o['bytes'] for outs in results.values() for o in outs)
    report = {'records': len(results), 'pictures': 3 * len(results), 'total_bytes': total, 'unique_sha1': len({o['sha1'] for outs in results.values() for o in outs}),
              'redrawn_records': sum(1 for v in variant.values() if v), 'remaining_near_duplicates': len(redo), 'near_threshold_bits': NEAR_BITS,
              'per_record': {s: [o['sha1'] for o in outs] for s, outs in results.items()}}
    json.dump(report, open(sys.argv[3], 'w'), indent=0)
    print(json.dumps({k: v for k, v in report.items() if k != 'per_record'}))


if __name__ == '__main__':
    main()
