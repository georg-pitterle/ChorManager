# PDF-Fixtures für den PdfAssembler

Erzeugt einmalig im ddev-Container (Ghostscript 10.05) und eingecheckt; keine Netzquelle.

| Datei | Inhalt | Erzeugt mit |
|---|---|---|
| `plain.pdf` | 2 Seiten A4, PDF 1.4 | `gs -sDEVICE=pdfwrite -dCompatibilityLevel=1.4` aus einem PostScript mit zwei `showpage` |
| `objstream.pdf` | dieselben 2 Seiten als PDF 1.5 mit Objekt- und Xref-Strömen | wie oben, zusätzlich `-dCompatibilityLevel=1.5 -dWriteObjStms=true -dWriteXRefStm=true` |
| `encrypted.pdf` | dieselben 2 Seiten, verschlüsselt | wie oben mit `-sOwnerPassword=owner -sUserPassword=user` |
| `broken.pdf` | die ersten 600 Bytes von `plain.pdf` | `head -c 600 plain.pdf` |
| `rotated.pdf` | 1 Seite A4 hoch mit `/Rotate 90` | `python3 make_rotated.py rotated.pdf` |
| `no-mediabox.pdf` | 1 Seite ohne `/MediaBox`: zählbar, aber nicht übernehmbar | `DevSeedAttachmentFixtures::pdf()`, `/MediaBox [0 0 595 842]` durch gleich viele Leerzeichen ersetzt (Byte-Abstände bleiben) |

Bilder unter `../images/`:

| Datei | Inhalt | Erzeugt mit |
|---|---|---|
| `tall.jpg` | 200 x 100, links blauer Streifen, EXIF-Orientierung 6 | `convert -size 200x100 xc:red -fill blue -draw 'rectangle 0,0 49,99'`, dann `python3 set_orientation.py tall.jpg 6` |
| `alpha.png` | 100 x 100, links rot, rechts durchsichtig | `convert -size 100x100 xc:none -fill red -draw 'rectangle 0,0 49,99'` |
