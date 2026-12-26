"""Сборка .wgt (zip) из каталога приложения. Подпись выполняется в Tizen Studio."""
import os
import shutil
import zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
NAME = "AndrozonTV"
EXCLUDE_DIRS = {"dev", "portal", "tools", "dist", "docs", "build", "epg-service", ".git", ".settings"}
EXCLUDE_FILES = {"README.md", "boot.wav", "splash-logo.jpg"}


def collect():
    for base, dirs, names in os.walk(ROOT):
        dirs[:] = sorted(d for d in dirs if d not in EXCLUDE_DIRS)
        for name in sorted(names):
            if name in EXCLUDE_FILES or name.endswith((".py", ".wgt")):
                continue
            full = os.path.join(base, name)
            rel = os.path.relpath(full, ROOT).replace("\\", "/")
            yield full, rel


def main():
    dist = os.path.join(ROOT, "dist")
    if not os.path.isdir(dist):
        os.makedirs(dist)
    out = os.path.join(dist, NAME + ".wgt")
    count = 0
    newest = 0
    with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
        for full, rel in collect():
            z.write(full, rel)
            newest = max(newest, os.path.getmtime(full))
            count += 1
    usb = os.path.join(dist, "usb", "userwidget")
    if os.path.isdir(os.path.join(dist, "usb")):
        shutil.rmtree(os.path.join(dist, "usb"), ignore_errors=True)
    if not os.path.isdir(usb):
        os.makedirs(usb)
    signed = os.path.join(dist, NAME + "-signed.wgt")
    src = out
    if os.path.exists(signed) and os.path.getmtime(signed) >= newest:
        src = signed
    shutil.copy2(src, os.path.join(usb, NAME + ".wgt"))
    print("packed %d files -> %s (%.1f KB); USB copy: %s"
          % (count, out, os.path.getsize(out) / 1024.0, os.path.basename(src)))


if __name__ == "__main__":
    main()
