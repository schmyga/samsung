import os
import shutil
import zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
DIST = os.path.join(ROOT, 'dist')
USB = os.path.join(DIST, 'AndrozonTV-USB')
ZPATH = os.path.join(DIST, 'AndrozonTV-USB.zip')

if os.path.isdir(USB):
    shutil.rmtree(USB)
os.makedirs(os.path.join(USB, 'userwidget'))
shutil.copy2(os.path.join(DIST, 'usb', 'userwidget', 'AndrozonTV.wgt'),
             os.path.join(USB, 'userwidget', 'AndrozonTV.wgt'))
for name in ('LICENSE.md', 'README-USB.txt'):
    for src in (os.path.join(DIST, name), os.path.join(ROOT, name)):
        if os.path.exists(src):
            shutil.copy2(src, os.path.join(USB, name))
            break

if os.path.exists(ZPATH):
    os.remove(ZPATH)
with zipfile.ZipFile(ZPATH, 'w', zipfile.ZIP_DEFLATED) as z:
    for base, dirs, names in os.walk(USB):
        for name in sorted(names):
            full = os.path.join(base, name)
            rel = os.path.relpath(full, DIST).replace(os.sep, '/')
            z.write(full, rel)
print('\n'.join(zipfile.ZipFile(ZPATH).namelist()))