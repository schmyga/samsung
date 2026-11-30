"""Сборка portal.zip и dist/portal из каталога portal/."""
import os
import shutil
import zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SRC = os.path.join(ROOT, "portal")
DIST = os.path.join(ROOT, "dist")
COPY = os.path.join(DIST, "portal")


def main():
    if os.path.isdir(COPY):
        shutil.rmtree(COPY)
    shutil.copytree(SRC, COPY)

    data = os.path.join(COPY, "data")
    if os.path.isdir(data):
        for name in os.listdir(data):
            if name.endswith(".json"):
                os.remove(os.path.join(data, name))

    out = os.path.join(DIST, "portal.zip")
    count = 0
    with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
        for base, dirs, names in os.walk(SRC):
            dirs[:] = sorted(d for d in dirs if d != "__pycache__")
            for name in sorted(names):
                if name.endswith(".json") or name.endswith(".py"):
                    continue
                full = os.path.join(base, name)
                rel = os.path.relpath(full, SRC).replace("\\", "/")
                z.write(full, rel)
                count += 1
    print("portal.zip: %d files, %.1f KB" % (count, os.path.getsize(out) / 1024.0))


if __name__ == "__main__":
    main()
