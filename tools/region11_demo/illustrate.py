"""Original illustrations for the Region XI demonstration records.

Every picture is drawn here from simple shapes, seeded by the record's slug and the shot number, so the same record always gets
the same pictures and no two records share one. Nothing is downloaded, traced or copied: there is no third-party copyright in
them. Each carries a small "Illustration - demonstration" mark so it is never mistaken for a photograph of a real place.

    render(scene, seed, shot) -> PIL.Image (960 x 640)
"""
from __future__ import annotations

import colorsys
import math
import random

from PIL import Image, ImageDraw, ImageFilter, ImageFont

W, H = 960, 640
S = 2  # drawn at twice the size, then reduced: smooth edges


def _rgb(h, s, v):
    r, g, b = colorsys.hsv_to_rgb(h % 1.0, max(0, min(1, s)), max(0, min(1, v)))
    return int(r * 255), int(g * 255), int(b * 255)


def _mix(a, b, t):
    return tuple(int(a[i] + (b[i] - a[i]) * t) for i in range(3))


class Canvas:
    def __init__(self, rnd: random.Random):
        self.r = rnd
        self.img = Image.new('RGB', (W * S, H * S))
        self.d = ImageDraw.Draw(self.img, 'RGBA')

    # geometry helpers work in 0..1 units of the picture
    def P(self, x, y):
        return (x * W * S, y * H * S)

    def gradient(self, top, bottom, y0=0.0, y1=1.0):
        a, b = int(y0 * H * S), int(y1 * H * S)
        for y in range(a, b):
            t = (y - a) / max(1, b - a - 1)
            self.d.line([(0, y), (W * S, y)], fill=_mix(top, bottom, t))

    def poly(self, pts, fill):
        self.d.polygon([self.P(x, y) for x, y in pts], fill=fill)

    def ellipse(self, x, y, rx, ry, fill):
        self.d.ellipse([self.P(x - rx, y - ry), self.P(x + rx, y + ry)], fill=fill)

    def rect(self, x0, y0, x1, y1, fill):
        self.d.rectangle([self.P(x0, y0), self.P(x1, y1)], fill=fill)

    def line(self, pts, fill, width):
        self.d.line([self.P(x, y) for x, y in pts], fill=fill, width=int(width * S))

    def ridge(self, base, amp, color, rough=6, peaks=None):
        """A filled hill or mountain line across the picture."""
        r = self.r
        n = rough * 4
        phase = [r.uniform(0, 6.28) for _ in range(3)]
        freq = [r.uniform(1, 2.2), r.uniform(2.5, 5), r.uniform(6, 11)]
        pts = []
        for i in range(n + 1):
            x = i / n
            y = base - amp * (0.55 * math.sin(x * freq[0] * 3.14 + phase[0]) + 0.3 * math.sin(x * freq[1] * 3.14 + phase[1])
                              + 0.15 * math.sin(x * freq[2] * 3.14 + phase[2]))
            if peaks:
                for px, ph in peaks:
                    y -= ph * max(0, 1 - abs(x - px) / 0.18)
            pts.append((x, y))
        self.poly(pts + [(1, 1), (0, 1)], color)
        return pts

    def sun(self, x, y, rad, color, glow=True):
        if glow:
            for k in range(6, 0, -1):
                self.ellipse(x, y, rad * (1 + k * 0.35), rad * (1 + k * 0.35) * W / H, color + (int(14 + 4 * (6 - k)),))
        self.ellipse(x, y, rad, rad * W / H, color)

    def cloud(self, x, y, size, color):
        for dx, dy, k in [(-1, 0.1, 0.8), (0, -0.2, 1.1), (1, 0.05, 0.85), (0.5, 0.2, 0.7), (-0.5, 0.25, 0.7)]:
            self.ellipse(x + dx * size * 0.9, y + dy * size, size * k, size * k * 0.75 * W / H, color)

    def palm(self, x, y, h, color, lean):
        top = (x + lean, y - h)
        trunk = _mix(color, (120, 90, 60), 0.6)
        mid = ((x + top[0]) / 2 + lean * 0.4, (y + top[1]) / 2)
        self.line([(x, y), mid, top], trunk, 16 * h)
        for a in range(8):
            ang = -math.pi + a * math.pi / 7 + self.r.uniform(-0.15, 0.15)
            ln = h * self.r.uniform(0.45, 0.6)
            ex, ey = top[0] + math.cos(ang) * ln, top[1] + math.sin(ang) * ln * 0.5 + ln * 0.35
            mx, my = (top[0] + ex) / 2, (top[1] + ey) / 2 - ln * 0.18
            nx, ny = -(ey - top[1]), (ex - top[0])
            nl = math.hypot(nx, ny) or 1
            wv = 0.012 * h / 0.25
            self.poly([top, (mx + nx / nl * wv, my + ny / nl * wv * W / H), (ex, ey), (mx - nx / nl * wv, my - ny / nl * wv * W / H)], color)
        self.ellipse(top[0], top[1] + 0.01, 0.008, 0.012, (110, 80, 40))

    def tree(self, x, y, h, color, trunk):
        self.rect(x - 0.004, y - h * 0.35, x + 0.004, y, trunk)
        if self.r.random() < 0.5:
            self.poly([(x - h * 0.22, y - h * 0.3), (x, y - h * 1.05), (x + h * 0.22, y - h * 0.3)], color)
        else:
            self.ellipse(x, y - h * 0.62, h * 0.2, h * 0.36, color)

    def house(self, x, y, w, h, wall, roof, door):
        self.rect(x, y - h, x + w, y, wall)
        self.poly([(x - w * 0.12, y - h), (x + w / 2, y - h * 1.7), (x + w * 1.12, y - h)], roof)
        self.rect(x + w * 0.4, y - h * 0.55, x + w * 0.6, y, door)

    def finish(self, label: str, accent):
        # framing: every picture is a different crop of its scene, sometimes mirrored, so no two read as the same shot
        img = self.img
        z = self.r.uniform(0.68, 1.0)
        cw, ch = int(W * S * z), int(H * S * z)
        x0 = self.r.randint(0, W * S - cw)
        y0 = self.r.randint(0, H * S - ch)
        img = img.crop((x0, y0, x0 + cw, y0 + ch))
        if self.r.random() < 0.5:
            img = img.transpose(Image.FLIP_LEFT_RIGHT)
        img = img.resize((W, H), Image.LANCZOS)
        d = ImageDraw.Draw(img, 'RGBA')
        try:
            font = ImageFont.truetype('arial.ttf', 15)
        except OSError:
            font = ImageFont.load_default()
        text = 'Illustration - demonstration only'
        tw = d.textlength(text, font=font)
        d.rounded_rectangle([W - tw - 30, H - 36, W - 10, H - 10], radius=8, fill=(0, 0, 0, 120))
        d.text((W - tw - 20, H - 31), text, fill=(255, 255, 255, 235), font=font)
        return img


# ---- scenes ------------------------------------------------------------------------------------------------------------


def _sky(c: Canvas, hue, time):
    if time == 'sunset':
        c.gradient(_rgb(hue + 0.62, 0.45, 0.55), _rgb(0.07, 0.65, 0.98), 0, 0.62)
        c.rect(0, 0.6, 1, 1, _rgb(0.3, 0.35, 0.5))
        c.sun(c.r.uniform(0.2, 0.8), c.r.uniform(0.38, 0.5), 0.045, _rgb(0.1, 0.55, 1.0))
    elif time == 'dawn':
        c.gradient(_rgb(hue + 0.6, 0.25, 0.92), _rgb(0.95, 0.22, 1.0), 0, 0.62)
        c.rect(0, 0.6, 1, 1, _rgb(0.3, 0.35, 0.6))
        c.sun(c.r.uniform(0.15, 0.85), c.r.uniform(0.4, 0.52), 0.04, _rgb(0.12, 0.35, 1.0))
    else:
        c.gradient(_rgb(0.58 + hue * 0.05, 0.55, 0.92), _rgb(0.55, 0.18, 1.0), 0, 0.62)
        c.rect(0, 0.6, 1, 1, _rgb(0.3, 0.4, 0.62))
        c.sun(c.r.uniform(0.1, 0.9), c.r.uniform(0.1, 0.22), 0.04, _rgb(0.14, 0.25, 1.0))
    for _ in range(c.r.randint(1, 4)):
        c.cloud(c.r.uniform(0, 1), c.r.uniform(0.08, 0.3), c.r.uniform(0.03, 0.06), (255, 255, 255, 170))


def scene_beach(c, hue, time, surf=False):
    _sky(c, hue, time)
    c.ridge(0.5, 0.05, _rgb(0.36 + hue * 0.05, 0.4, 0.45))  # far island
    sea_top = c.r.uniform(0.5, 0.56)
    c.gradient(_rgb(0.52 + hue * 0.04, 0.7, 0.75), _rgb(0.47, 0.6, 0.85), sea_top, 0.78)
    n_waves = 9 if surf else 4
    for i in range(n_waves):
        y = sea_top + 0.02 + i * (0.22 / n_waves)
        amp = 0.012 if surf else 0.004
        pts = [(x / 40, y + amp * math.sin(x / 40 * 30 + i)) for x in range(41)]
        c.line(pts, (255, 255, 255, 150 if surf else 90), 2.5 if surf else 1.5)
    if surf:
        x0 = c.r.uniform(0.15, 0.6)
        c.poly([(x0, 0.7), (x0 + 0.12, 0.6), (x0 + 0.3, 0.7)], (255, 255, 255, 120))
        for k in range(c.r.randint(2, 4)):
            bx = c.r.uniform(0.1, 0.9)
            c.ellipse(bx, 0.85, 0.012, 0.06, _rgb(hue + k * 0.2, 0.7, 0.95))
    sand = _rgb(0.11, 0.35, 0.95)
    c.ridge(0.8, 0.02, sand, rough=3)
    for _ in range(c.r.randint(2, 5)):
        c.palm(c.r.uniform(0.02, 0.98), c.r.uniform(0.82, 0.95), c.r.uniform(0.2, 0.32), _rgb(0.3, 0.5, 0.35), c.r.uniform(-0.05, 0.05))
    if not surf:
        for _ in range(c.r.randint(1, 3)):
            x = c.r.uniform(0.1, 0.8)
            c.poly([(x, 0.86), (x + 0.03, 0.8), (x + 0.06, 0.86)], _rgb(0.08, 0.5, 0.55))
            c.rect(x + 0.005, 0.86, x + 0.055, 0.9, _rgb(0.09, 0.4, 0.7))
        bx = c.r.uniform(0.2, 0.8)
        c.poly([(bx, 0.66), (bx + 0.09, 0.66), (bx + 0.07, 0.68), (bx + 0.02, 0.68)], _rgb(hue, 0.6, 0.85))


def scene_waterfall(c, hue, time):
    _sky(c, hue, time)
    c.ridge(0.45, 0.08, _rgb(0.38, 0.45, 0.4), peaks=[(c.r.uniform(0.2, 0.8), 0.1)])
    cliff = _rgb(0.08, 0.25, 0.45)
    x = c.r.uniform(0.35, 0.6)
    c.poly([(x - 0.25, 0.25), (x + 0.28, 0.22), (x + 0.38, 0.85), (x - 0.35, 0.85)], cliff)
    for i in range(14):
        t = i / 13
        c.line([(x - 0.05 + t * 0.1, 0.25), (x - 0.06 + t * 0.12, 0.78)], (220, 240, 255, 180 - int(60 * abs(t - 0.5))), 3)
    c.ellipse(x, 0.8, 0.2, 0.05, _rgb(0.5, 0.5, 0.8))
    c.ellipse(x, 0.78, 0.1, 0.03, (255, 255, 255, 160))
    green = _rgb(0.3 + hue * 0.05, 0.55, 0.45)
    for _ in range(18):
        tx = c.r.choice([c.r.uniform(0, x - 0.22), c.r.uniform(x + 0.22, 1)])
        c.tree(tx, c.r.uniform(0.75, 1.0), c.r.uniform(0.12, 0.25), green, _rgb(0.07, 0.5, 0.35))
    c.ridge(0.97, 0.02, _rgb(0.3, 0.5, 0.35), rough=3)


def scene_park(c, hue, time):
    _sky(c, hue, time)
    c.ridge(0.55, 0.06, _rgb(0.33, 0.4, 0.6))
    c.ridge(0.68, 0.05, _rgb(0.28, 0.5, 0.65))
    lake = c.r.random() < 0.6
    if lake:
        c.ellipse(c.r.uniform(0.3, 0.7), 0.82, 0.25, 0.06, _rgb(0.53, 0.45, 0.85))
    for _ in range(10):
        c.tree(c.r.uniform(0, 1), c.r.uniform(0.7, 0.95), c.r.uniform(0.1, 0.2), _rgb(0.28 + c.r.uniform(-0.04, 0.04), 0.55, 0.5), _rgb(0.07, 0.5, 0.35))
    gx = c.r.uniform(0.1, 0.75)
    c.rect(gx, 0.78, gx + 0.1, 0.8, _rgb(0.08, 0.4, 0.6))
    c.poly([(gx - 0.02, 0.72), (gx + 0.05, 0.66), (gx + 0.12, 0.72)], _rgb(hue, 0.55, 0.7))
    c.line([(gx + 0.01, 0.72), (gx + 0.01, 0.79)], _rgb(0.08, 0.4, 0.5), 3)
    c.line([(gx + 0.09, 0.72), (gx + 0.09, 0.79)], _rgb(0.08, 0.4, 0.5), 3)
    for _ in range(60):
        c.ellipse(c.r.uniform(0, 1), c.r.uniform(0.86, 1), 0.004, 0.006, _rgb(c.r.choice([0.0, 0.12, 0.85, 0.95]), 0.6, 1.0))


def scene_mountain(c, hue, time):
    _sky(c, hue, time)
    px = c.r.uniform(0.3, 0.7)
    c.ridge(0.42, 0.05, _rgb(0.6, 0.15, 0.62), peaks=[(px, 0.22)])
    c.poly([(px - 0.05, 0.25), (px, 0.2), (px + 0.05, 0.25)], (255, 255, 255, 120))
    c.ridge(0.6, 0.08, _rgb(0.35, 0.35, 0.45), peaks=[(c.r.uniform(0, 1), 0.08)])
    c.ridge(0.78, 0.06, _rgb(0.3, 0.5, 0.35))
    pts = [(0.5 + 0.2 * math.sin(t * 9 + hue * 10) * (1 - t), 1 - t * 0.5) for t in [i / 20 for i in range(21)]]
    c.line(pts, _rgb(0.1, 0.3, 0.9), 3)
    for _ in range(14):
        c.tree(c.r.uniform(0, 1), c.r.uniform(0.82, 1.0), c.r.uniform(0.1, 0.18), _rgb(0.32, 0.6, 0.35), _rgb(0.07, 0.5, 0.3))
    fx = c.r.uniform(0.3, 0.7)
    c.line([(fx, 0.62), (fx, 0.55)], (60, 50, 40), 2)
    c.poly([(fx, 0.55), (fx + 0.03, 0.565), (fx, 0.58)], _rgb(hue, 0.8, 0.95))


def scene_wildlife(c, hue, time):
    scene_park(c, hue, time) if c.r.random() < 0.4 else scene_waterfall(c, hue, time)
    for _ in range(c.r.randint(2, 6)):  # birds in flight
        bx, by, s = c.r.uniform(0.1, 0.9), c.r.uniform(0.12, 0.35), c.r.uniform(0.015, 0.035)
        c.line([(bx - s, by - s * 0.4), (bx, by), (bx + s, by - s * 0.4)], (40, 35, 30), 3)
    if c.r.random() < 0.6:  # a resting deer
        x, y = c.r.uniform(0.2, 0.75), c.r.uniform(0.86, 0.92)
        col = _rgb(0.07, 0.55, 0.6)
        c.ellipse(x, y, 0.045, 0.03, col)
        c.ellipse(x + 0.045, y - 0.045, 0.014, 0.02, col)
        for dx in (-0.03, -0.015, 0.015, 0.03):
            c.line([(x + dx, y + 0.02), (x + dx, y + 0.07)], col, 3)
    if c.r.random() < 0.5:  # a perched eagle
        x, y = c.r.uniform(0.1, 0.9), c.r.uniform(0.45, 0.6)
        c.ellipse(x, y, 0.018, 0.04, _rgb(0.07, 0.6, 0.4))
        c.ellipse(x, y - 0.045, 0.012, 0.018, (235, 230, 220))
        c.poly([(x + 0.01, y - 0.05), (x + 0.025, y - 0.04), (x + 0.01, y - 0.035)], (240, 180, 40))


def scene_heritage(c, hue, time):
    _sky(c, hue, time)
    c.ridge(0.66, 0.05, _rgb(0.32, 0.35, 0.55))
    c.rect(0, 0.78, 1, 1, _rgb(0.1, 0.15, 0.8))
    wall = _rgb(0.1 + hue * 0.05, 0.18, 0.93)
    trim = _rgb(0.07, 0.45, 0.55)
    kind = c.r.choice(['church', 'museum', 'hall'])
    x = c.r.uniform(0.25, 0.45)
    if kind == 'church':
        c.rect(x, 0.42, x + 0.3, 0.8, wall)
        c.poly([(x - 0.02, 0.42), (x + 0.15, 0.3), (x + 0.32, 0.42)], trim)
        c.rect(x + 0.11, 0.18, x + 0.19, 0.42, wall)
        c.poly([(x + 0.1, 0.18), (x + 0.15, 0.1), (x + 0.2, 0.18)], trim)
        c.line([(x + 0.15, 0.1), (x + 0.15, 0.05)], trim, 3)
        c.line([(x + 0.135, 0.07), (x + 0.165, 0.07)], trim, 3)
        c.ellipse(x + 0.15, 0.6, 0.04, 0.12, trim)
    else:
        c.rect(x - 0.05, 0.4, x + 0.45, 0.8, wall)
        c.poly([(x - 0.08, 0.4), (x + 0.2, 0.28), (x + 0.48, 0.4)], trim)
        for i in range(6):
            cx = x - 0.02 + i * 0.085
            c.rect(cx, 0.44, cx + 0.025, 0.78, (255, 255, 255, 200))
        c.rect(x - 0.07, 0.78, x + 0.47, 0.8, trim)
    for _ in range(c.r.randint(1, 3)):
        c.palm(c.r.choice([c.r.uniform(0, 0.2), c.r.uniform(0.8, 1)]), 0.85, 0.28, _rgb(0.3, 0.55, 0.35), c.r.uniform(-0.03, 0.03))
    for _ in range(c.r.randint(3, 8)):  # visitors
        px = c.r.uniform(0.05, 0.95)
        col = _rgb(c.r.random(), 0.5, 0.7)
        c.ellipse(px, 0.86, 0.006, 0.01, (90, 60, 40))
        c.rect(px - 0.007, 0.87, px + 0.007, 0.92, col)


def scene_farm(c, hue, time):
    _sky(c, hue, time)
    c.ridge(0.5, 0.07, _rgb(0.33, 0.35, 0.6))
    for i in range(10):
        y = 0.6 + i * 0.04
        c.rect(0, y, 1, y + 0.02, _rgb(0.25 + (i % 2) * 0.05 + hue * 0.03, 0.55, 0.55 + (i % 3) * 0.08))
    hx = c.r.uniform(0.1, 0.7)
    c.house(hx, 0.66, 0.12, 0.08, _rgb(0.02, 0.55, 0.7), _rgb(0.02, 0.4, 0.35), (60, 40, 30))
    for _ in range(c.r.randint(3, 8)):
        c.tree(c.r.uniform(0, 1), c.r.uniform(0.58, 0.66), c.r.uniform(0.08, 0.14), _rgb(0.3, 0.6, 0.4), _rgb(0.07, 0.5, 0.3))
    for _ in range(30):  # fruit on the rows
        c.ellipse(c.r.uniform(0, 1), c.r.uniform(0.75, 1), 0.006, 0.009, _rgb(c.r.choice([0.0, 0.08, 0.13]), 0.8, 0.95))


def scene_spa(c, hue, time):
    c.gradient(_rgb(hue + 0.08, 0.12, 0.98), _rgb(hue + 0.12, 0.2, 0.9))
    c.rect(0, 0.7, 1, 1, _rgb(hue + 0.1, 0.18, 0.85))
    c.ellipse(0.5, 0.82, 0.38, 0.07, _rgb(0.5, 0.25, 0.92))
    x = c.r.uniform(0.25, 0.6)
    for i, s in enumerate([0.08, 0.065, 0.05, 0.035]):
        c.ellipse(x, 0.74 - i * 0.055, s, s * 0.45, _rgb(0.08, 0.1, 0.35 + i * 0.08))
    for k in range(c.r.randint(2, 4)):
        cx = c.r.uniform(0.62, 0.9)
        c.rect(cx, 0.64, cx + 0.03, 0.74, (250, 245, 235))
        c.ellipse(cx + 0.015, 0.625, 0.006, 0.012, (255, 190, 60))
    side = c.r.choice([0, 1])
    bx0 = 0.0 if side == 0 else 1.0
    pts = [(abs(bx0 - t * 0.45), 0.05 + t * 0.12 + 0.03 * math.sin(t * 6)) for t in [i / 12 for i in range(13)]]
    c.line(pts, (110, 85, 60), 4)
    for (px, py) in pts[1:]:
        for sgn in (-1, 1):
            c.poly([(px, py), (px + 0.02, py + sgn * 0.03 + 0.02), (px + 0.045, py + sgn * 0.01 + 0.03)], _rgb(0.3 + c.r.uniform(-0.03, 0.03), 0.5, 0.55) + (230,))
    for _ in range(c.r.randint(3, 7)):
        c.ellipse(c.r.uniform(0.1, 0.9), c.r.uniform(0.75, 0.9), 0.012, 0.012, _rgb(c.r.choice([0.95, 0.85, 0.12]), 0.4, 1.0))


def scene_sports(c, hue, time):
    _sky(c, hue, time)
    c.ridge(0.5, 0.04, _rgb(0.33, 0.35, 0.55))
    field = _rgb(0.3 + hue * 0.03, 0.55, 0.65)
    c.poly([(0.0, 0.58), (1.0, 0.58), (1.0, 1.0), (0.0, 1.0)], field)
    kind = c.r.choice(['field', 'court', 'golf'])
    if kind == 'court':
        c.poly([(0.2, 0.65), (0.8, 0.65), (0.95, 0.95), (0.05, 0.95)], _rgb(hue + 0.55, 0.5, 0.7))
        c.line([(0.2, 0.65), (0.8, 0.65), (0.95, 0.95), (0.05, 0.95), (0.2, 0.65)], (255, 255, 255), 3)
        c.line([(0.12, 0.8), (0.88, 0.8)], (255, 255, 255), 3)
    elif kind == 'golf':
        c.ellipse(c.r.uniform(0.3, 0.7), 0.8, 0.12, 0.04, _rgb(0.28, 0.6, 0.8))
        fx = c.r.uniform(0.35, 0.65)
        c.line([(fx, 0.8), (fx, 0.62)], (240, 240, 240), 2)
        c.poly([(fx, 0.62), (fx + 0.04, 0.64), (fx, 0.66)], (230, 50, 50))
    else:
        c.line([(0.5, 0.6), (0.5, 1)], (255, 255, 255, 180), 3)
        c.ellipse(0.5, 0.78, 0.08, 0.06, (0, 0, 0, 0))
        c.line([(0.42, 0.78), (0.58, 0.78)], (255, 255, 255, 150), 2)
    c.ellipse(c.r.uniform(0.2, 0.8), c.r.uniform(0.85, 0.95), 0.012, 0.018, (250, 250, 250))
    for _ in range(c.r.randint(2, 6)):
        c.tree(c.r.uniform(0, 1), 0.6, c.r.uniform(0.08, 0.14), _rgb(0.3, 0.6, 0.4), _rgb(0.07, 0.5, 0.3))


def scene_market(c, hue, time):
    c.gradient(_rgb(0.1, 0.15, 0.98), _rgb(0.08, 0.25, 0.9))
    for i in range(c.r.randint(3, 5)):
        x0 = i * 0.24 + c.r.uniform(-0.02, 0.02)
        col = _rgb(hue + i * 0.13, 0.65, 0.9)
        for k in range(6):
            c.rect(x0 + k * 0.035, 0.25, x0 + (k + 1) * 0.035, 0.33, col if k % 2 == 0 else (250, 250, 245))
        c.rect(x0, 0.33, x0 + 0.21, 0.36, _rgb(0.08, 0.5, 0.5))
        c.rect(x0 + 0.01, 0.6, x0 + 0.2, 0.64, _rgb(0.08, 0.5, 0.6))
        for _ in range(16):
            fh = c.r.choice([0.0, 0.08, 0.13, 0.22, 0.3])
            c.ellipse(x0 + c.r.uniform(0.03, 0.18), c.r.uniform(0.52, 0.6), 0.015, 0.022, _rgb(fh, 0.75, 0.9))
        c.line([(x0 + 0.01, 0.36), (x0 + 0.01, 0.95)], (90, 70, 50), 3)
        c.line([(x0 + 0.2, 0.36), (x0 + 0.2, 0.95)], (90, 70, 50), 3)
    c.rect(0, 0.9, 1, 1, _rgb(0.08, 0.2, 0.6))


def scene_events(c, hue, time):
    _sky(c, hue, time)
    c.ridge(0.66, 0.04, _rgb(0.32, 0.3, 0.55))
    c.rect(0, 0.78, 1, 1, _rgb(0.6, 0.05, 0.75))
    x = c.r.uniform(0.1, 0.3)
    w = c.r.uniform(0.5, 0.7)
    glass = _rgb(0.55 + hue * 0.05, 0.35, 0.8)
    c.rect(x, 0.38, x + w, 0.78, glass)
    for i in range(1, 8):
        c.line([(x + w * i / 8, 0.38), (x + w * i / 8, 0.78)], (255, 255, 255, 120), 2)
    c.line([(x, 0.55), (x + w, 0.55)], (255, 255, 255, 120), 2)
    c.poly([(x - 0.03, 0.38), (x + w / 2, 0.26 + c.r.uniform(-0.04, 0.04)), (x + w + 0.03, 0.38)], _rgb(0.6, 0.1, 0.9))
    for i in range(c.r.randint(3, 7)):
        fx = x + 0.03 + i * (w / 7)
        c.line([(fx, 0.78), (fx, 0.62)], (200, 200, 200), 2)
        c.poly([(fx, 0.62), (fx + 0.03, 0.635), (fx, 0.65)], _rgb(hue + i * 0.15, 0.8, 0.95))


def scene_restaurant(c, hue, time):
    wall = _rgb(hue, 0.25, 0.9)
    c.gradient(wall, _mix(wall, (40, 30, 20), 0.3), 0, 0.6)
    for i in range(c.r.randint(2, 4)):  # hanging lamps
        lx = c.r.uniform(0.1, 0.9)
        c.line([(lx, 0), (lx, 0.15)], (60, 50, 40), 2)
        c.poly([(lx - 0.04, 0.2), (lx, 0.14), (lx + 0.04, 0.2)], _rgb(0.1, 0.6, 0.95))
        c.ellipse(lx, 0.22, 0.06, 0.03, (255, 220, 150, 60))
    c.rect(0, 0.55, 1, 1, _rgb(0.07, 0.45, 0.55 + c.r.uniform(-0.1, 0.1)))
    for _ in range(c.r.randint(2, 4)):  # plates and bowls
        px, py = c.r.uniform(0.15, 0.85), c.r.uniform(0.68, 0.88)
        c.ellipse(px, py, 0.09, 0.05, (248, 248, 245))
        c.ellipse(px, py, 0.065, 0.035, _rgb(c.r.choice([0.02, 0.08, 0.12, 0.3, 0.55]), 0.6, 0.8))
        for _ in range(5):
            c.ellipse(px + c.r.uniform(-0.04, 0.04), py + c.r.uniform(-0.02, 0.02), 0.012, 0.008, _rgb(c.r.choice([0.0, 0.1, 0.3]), 0.7, 0.9))
        for k in range(3):
            sx = px - 0.02 + k * 0.02
            c.line([(sx, py - 0.07), (sx + 0.01, py - 0.12), (sx, py - 0.17)], (255, 255, 255, 90), 2)
    gx = c.r.uniform(0.05, 0.95)
    c.rect(gx - 0.015, 0.6, gx + 0.015, 0.7, (220, 235, 245, 200))


SCENES = {
    'beach': scene_beach, 'surf': lambda c, h, t: scene_beach(c, h, t, surf=True), 'waterfall': scene_waterfall, 'park': scene_park,
    'mountain': scene_mountain, 'wildlife': scene_wildlife, 'heritage': scene_heritage, 'farm': scene_farm, 'spa': scene_spa,
    'sports': scene_sports, 'market': scene_market, 'events': scene_events, 'restaurant': scene_restaurant,
}


def render(scene: str, seed: str, shot: int) -> Image.Image:
    rnd = random.Random(f'{seed}|{shot}')
    c = Canvas(rnd)
    hue = rnd.random()
    time = ['day', 'dawn', 'sunset'][(shot + rnd.randint(0, 2)) % 3]
    SCENES[scene](c, hue, time)
    return c.finish(scene, _rgb(hue, 0.6, 0.8))
