"""PNG QR без PIL: чёрные модули на белом, как остальные images/qr-*.png."""
import struct
import sys
import zlib

import qrcode


def png(path, matrix, size):
    n = len(matrix)
    mod = max(1, size // (n + 8))
    quiet = (size - mod * n) // 2
    rows = []
    for y in range(size):
        line = bytearray(b'\xff') * size
        yy = y - quiet
        if 0 <= yy < mod * n:
            my = yy // mod
            for x in range(size):
                xx = x - quiet
                if 0 <= xx < mod * n and matrix[my][xx // mod]:
                    line[x] = 0
        rows.append(b'\x00' + bytes(line))
    raw = b''.join(rows)

    def chunk(kind, data):
        return (struct.pack('>I', len(data)) + kind + data +
                struct.pack('>I', zlib.crc32(kind + data) & 0xffffffff))

    head = struct.pack('>IIBBBBB', size, size, 8, 0, 0, 0, 0)
    with open(path, 'wb') as f:
        f.write(b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', head) +
                chunk(b'IDAT', zlib.compress(raw, 9)) + chunk(b'IEND', b''))


def main():
    url = sys.argv[1] if len(sys.argv) > 1 else 'https://iptv.androzon.de/'
    out = sys.argv[2] if len(sys.argv) > 2 else 'images/qr-portal.png'
    size = int(sys.argv[3]) if len(sys.argv) > 3 else 512
    qr = qrcode.QRCode(error_correction=qrcode.constants.ERROR_CORRECT_M, border=0)
    qr.add_data(url)
    qr.make(fit=True)
    png(out, qr.get_matrix(), size)
    print('%s: %s size=%d' % (out, url, size))


if __name__ == '__main__':
    main()
