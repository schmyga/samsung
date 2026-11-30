"""Генерация dev-страницы из index.html: пути ../ и подключение мока."""
import os
import re

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
src = open(os.path.join(ROOT, 'index.html'), encoding='utf-8').read()
config = open(os.path.join(ROOT, 'js', 'config.js'), encoding='utf-8').read()
version = re.search(r"version:\s*'([^']+)'", config).group(1)

html = src.replace('href="css/app.css"', 'href="../css/app.css"')
html = html.replace('src="js/', 'src="../js/')
html = html.replace('src="images/', 'src="../images/')
html = html.replace('<script src="../js/api.js"></script>',
                    '<script src="mock.js"></script>\n<script src="../js/api.js"></script>')
html = re.sub(r'(src="\.\./js/[^"]+\.js)"', r'\1?v=' + version + '"', html)
html = html.replace('src="mock.js"', 'src="mock.js?v=' + version + '"')
html = html.replace('<title>AndrozonTV</title>', '<title>AndrozonTV dev</title>')

out = os.path.join(ROOT, 'dev', 'index-dev.html')
open(out, 'w', encoding='utf-8', newline='\n').write(html)
print('written', out, len(html), 'bytes')
