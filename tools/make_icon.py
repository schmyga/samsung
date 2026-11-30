"""Генерация images/icon.png 512x512 без внешних зависимостей.

Логотип AndrozonTV: тёмный квадрат, белый корпус телевизора,
красная кнопка Play и полоса-флаг белый/синий/красный снизу.
"""
import os
import struct
import zlib

W = H = 512
SS = 3
RADIUS = 104

BG_TOP = (20, 37, 68)
BG_BOT = (7, 11, 20)
WHITE = (241, 245, 252)
SCREEN = (8, 16, 32)
RED = (230, 57, 70)
BLUE = (47, 111, 237)

BODY = (84, 116, 428, 352, 40)
SCR = (104, 136, 408, 320, 24)
NECK = (238, 352, 274, 394)
BASE = (168, 394, 344, 420, 12)
FLAG = (156, 436, 356, 448)
TRI = ((228, 180), (228, 276), (320, 228))


def in_rr(x, y, box):
    x1, y1, x2, y2, r = box
    if x < x1 or x > x2 or y < y1 or y > y2:
        return False
    cx = min(max(x, x1 + r), x2 - r)
    cy = min(max(y, y1 + r), y2 - r)
    return (x - cx) ** 2 + (y - cy) ** 2 <= r * r


def in_rect(x, y, box):
    return box[0] <= x <= box[2] and box[1] <= y <= box[3]


def in_tri(x, y):
    (x1, y1), (x2, y2), (x3, y3) = TRI

    def sign(ax, ay, bx, by, cx, cy):
        return (ax - cx) * (by - cy) - (bx - cx) * (ay - cy)

    d1 = sign(x, y, x1, y1, x2, y2)
    d2 = sign(x, y, x2, y2, x3, y3)
    d3 = sign(x, y, x3, y3, x1, y1)
    neg = d1 < 0 or d2 < 0 or d3 < 0
    pos = d1 > 0 or d2 > 0 or d3 > 0
    return not (neg and pos)


def sample(x, y):
    if not in_rr(x, y, (0, 0, W, H, RADIUS)):
        return (0, 0, 0, 0)
    t = y / float(H)
    r = int(BG_TOP[0] + (BG_BOT[0] - BG_TOP[0]) * t)
    g = int(BG_TOP[1] + (BG_BOT[1] - BG_TOP[1]) * t)
    b = int(BG_TOP[2] + (BG_BOT[2] - BG_TOP[2]) * t)

    if in_rect(x, y, FLAG):
        if x < 222:
            return WHITE + (255,)
        if x < 290:
            return BLUE + (255,)
        return RED + (255,)

    if in_rr(x, y, BODY):
        if in_rr(x, y, SCR):
            if in_tri(x, y):
                return RED + (255,)
            return SCREEN + (255,)
        return WHITE + (255,)

    if in_rect(x, y, NECK) or in_rr(x, y, BASE):
        return WHITE + (255,)

    return (r, g, b, 255)


def build_png(path):
    rows = []
    step = 1.0 / SS
    for py in range(H):
        row = bytearray()
        row.append(0)
        for px in range(W):
            acc = [0, 0, 0, 0]
            for sy in range(SS):
                for sx in range(SS):
                    c = sample(px + (sx + 0.5) * step, py + (sy + 0.5) * step)
                    acc[0] += c[0]
                    acc[1] += c[1]
                    acc[2] += c[2]
                    acc[3] += c[3]
            n = SS * SS
            row.extend((acc[0] // n, acc[1] // n, acc[2] // n, acc[3] // n))
        rows.append(bytes(row))

    raw = b"".join(rows)

    def chunk(tag, data):
        return (struct.pack(">I", len(data)) + tag + data +
                struct.pack(">I", zlib.crc32(tag + data) & 0xFFFFFFFF))

    png = b"\x89PNG\r\n\x1a\n"
    png += chunk(b"IHDR", struct.pack(">IIBBBBB", W, H, 8, 6, 0, 0, 0))
    png += chunk(b"IDAT", zlib.compress(raw, 9))
    png += chunk(b"IEND", b"")
    with open(path, "wb") as f:
        f.write(png)


if __name__ == "__main__":
    out = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "images", "icon.png")
    build_png(out)
    print("saved", out, os.path.getsize(out), "bytes")
