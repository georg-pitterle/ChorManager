# Setzt in einem JPEG ohne EXIF ein minimales APP1-Segment mit Orientation.
# Aufruf: python3 set_orientation.py <datei.jpg> <orientierung 1-8>
import struct, sys
path, orientation = sys.argv[1], int(sys.argv[2])
data = open(path, 'rb').read()
assert data[:2] == b'\xff\xd8'
tiff = b'MM\x00\x2a' + struct.pack('>I', 8) + struct.pack('>H', 1)
tiff += struct.pack('>HHIHH', 0x0112, 3, 1, orientation, 0) + struct.pack('>I', 0)
payload = b'Exif\x00\x00' + tiff
app1 = b'\xff\xe1' + struct.pack('>H', len(payload) + 2) + payload
open(path, 'wb').write(data[:2] + app1 + data[2:])
