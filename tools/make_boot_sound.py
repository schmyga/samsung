"""Генерирует sounds/boot.wav — только короткие пипсы в моменты включения точек."""
import math
import os
import struct
import wave

RATE = 22050
DUR = 5.2
N = int(RATE * DUR)

left = [0.0] * N
right = [0.0] * N


def pan_gains(p):
    a = (max(-1.0, min(1.0, p)) + 1.0) * math.pi / 4.0
    return math.cos(a), math.sin(a)


def add(sample_index, value, p):
    if sample_index < 0 or sample_index >= N:
        return
    gl, gr = pan_gains(p)
    left[sample_index] += value * gl
    right[sample_index] += value * gr


# Пипсы точно в моменты загорания зелёных точек: 0, .85, 1.7, 2.55, 3.4 с.
for k, start in enumerate((0.05, 0.90, 1.75, 2.60, 3.45)):
    freq = 1180 + k * 90
    length = int(0.16 * RATE)
    base = int(start * RATE)
    p = -0.85 + k * 0.425
    for i in range(length):
        t = i / RATE
        env = math.exp(-28.0 * t) * (1.0 - math.exp(-260.0 * t))
        tone = math.sin(2 * math.pi * freq * t) + 0.28 * math.sin(4 * math.pi * freq * t)
        add(base + i, 0.10 * env * tone, p)

peak = max(max(abs(v) for v in left), max(abs(v) for v in right))
scale = (0.65 / peak) if peak > 0 else 1.0

root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
out_dir = os.path.join(root, "sounds")
if not os.path.isdir(out_dir):
    os.makedirs(out_dir)
out = os.path.join(out_dir, "boot.wav")

with wave.open(out, "wb") as w:
    w.setnchannels(2)
    w.setsampwidth(2)
    w.setframerate(RATE)
    frames = bytearray()
    for i in range(N):
        frames += struct.pack("<hh", int(left[i] * scale * 32767), int(right[i] * scale * 32767))
    w.writeframes(bytes(frames))

print("boot sound: %s (%d bytes)" % (out, os.path.getsize(out)))
