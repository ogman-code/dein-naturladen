"""Packt einen Ordner als ZIP fuer Linux-Server: "/" als Trenner, Rechte 755 (Ordner, artisan) und 644 (Dateien).

Danach wird geprueft, dass sich keine Eintraege ueberlappen - das lehnt unzip auf dem Server sonst
als "possible zip bomb" ab.

Aufruf: python make-zip.py <quellordner> <ziel.zip>
"""
import os
import struct
import sys
import zipfile

DIR_MODE = 0o40755
FILE_MODE = 0o100644
EXEC_MODE = 0o100755
EXECUTABLES = {'artisan'}


def build(src, dest):
    with zipfile.ZipFile(dest, 'w', zipfile.ZIP_DEFLATED, compresslevel=6) as z:
        for root, dirs, files in os.walk(src):
            dirs.sort()
            rel_root = os.path.relpath(root, src).replace(os.sep, '/')
            if rel_root != '.':
                info = zipfile.ZipInfo(rel_root + '/')
                info.create_system = 3
                info.external_attr = (DIR_MODE << 16) | 0x10
                z.writestr(info, b'')
            for name in sorted(files):
                path = os.path.join(root, name)
                arc = name if rel_root == '.' else f'{rel_root}/{name}'
                info = zipfile.ZipInfo.from_file(path, arc)
                info.create_system = 3
                info.external_attr = (EXEC_MODE if arc in EXECUTABLES else FILE_MODE) << 16
                info.compress_type = zipfile.ZIP_DEFLATED
                with open(path, 'rb') as fh, z.open(info, 'w') as out:
                    while chunk := fh.read(1 << 20):
                        out.write(chunk)


def check(dest):
    """Jeder Eintrag (lokaler Header + Daten) muss vor dem naechsten enden."""
    with zipfile.ZipFile(dest) as z, open(dest, 'rb') as fh:
        spans = []
        for info in z.infolist():
            fh.seek(info.header_offset)
            header = fh.read(30)
            if header[:4] != b'PK\x03\x04':
                raise SystemExit(f'Defekter lokaler Header: {info.filename}')
            name_len, extra_len = struct.unpack('<HH', header[26:30])
            end = info.header_offset + 30 + name_len + extra_len + info.compress_size
            if info.flag_bits & 0x08:
                end += 16  # Data Descriptor
            spans.append((info.header_offset, end, info.filename))
        spans.sort()
        for (_, end, name), (start, _, nxt) in zip(spans, spans[1:]):
            if end > start:
                raise SystemExit(f'Ueberlappende Eintraege: {name} / {nxt}')
        if (bad := z.testzip()) is not None:
            raise SystemExit(f'Defekte Daten: {bad}')
    return len(spans)


if __name__ == '__main__':
    src, dest = sys.argv[1], sys.argv[2]
    if os.path.exists(dest):
        os.remove(dest)
    build(src, dest)
    print(f'{check(dest)} Eintraege geprueft, keine Ueberlappungen.')
