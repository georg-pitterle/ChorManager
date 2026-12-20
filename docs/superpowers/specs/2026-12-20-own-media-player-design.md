# Eigener Abspieler für Übe-Audio und MIDI

Kurzentwurf, freigegeben am 20.12.2026.

## Warum

`html-midi-player` zog über `@magenta/music` (seit 2022 ohne Release) 144 der 185 npm-Pakete
nach, darunter TensorFlow, sowie alle drei Sicherheits-`overrides` und beide
`allowScripts`-Einträge. Zum Abspielen nutzte Magenta davon nur zwei Dinge: das Zerlegen mit
`@tonejs/midi` und den Klang aus `tone`.

## Ziele

- Kein Funktionsverlust. Alles, was heute da ist, ist gewollt.
- Übe-Audio und MIDI sehen gleich aus und bedienen sich gleich (Wunsch nach dem Entwurf).

## Nicht-Ziele

Notenbild (war `visualizer="#none"`), SoundFonts (nicht genutzt), Endlosschleife (nicht gesetzt).

## Ansätze

| Weg | Bewertung |
|---|---|
| **A: ersetzen** – eigenes Element mit `@tonejs/midi` + `tone` 15 | gewählt: gleicher Klang, kein Build-Schritt, 185 → 31 Pakete |
| B: forken und upgraden | verworfen: das Gewicht ist Magenta; Fork hieße Magenta mitpflegen oder die Abspiellogik ohnehin neu schreiben, plus TypeScript-Build und eigenes Paket |

## Entscheidungen

- `public/js/media-player.js`: gemeinsame Bedienleiste (`BasePlayer`) und `<audio-player>`;
  `public/js/midi-player.js`: `<midi-player>`. Gleicher Tag-Name und gleiche Schnittstelle wie
  bisher (`src`, `start()`, `stop()`, `playing`, Events `load`, `start`, `stop`, neu ein echtes
  `error`).
- Leiste: Abspielen/Anhalten, Zeit (`m:ss`, ab einer Stunde `h:mm:ss`), Position, Ton aus,
  Lautstärke (schmal ausgeblendet), Tempo 0,5×–1,5×. Lautstärke und Tempo ersetzen das Menü
  des Browser-Abspielers; für MIDI ist das Tempo neu.
- Verhalten wie html-midi-player: nur ein Abspieler spielt; hinter der letzten Note beginnt es
  von vorn; Stopp behält die Position.
- Klang: Magentas einfacher Player nachgebaut – `PolySynth` für Stimmen, `Synth` Dreieck +5 dB
  für Programme 32–39, Magentas Schlagzeug-Set für Kanal 10, Anschlag `floor(v·128)/127`.
- Gestaltung in `style.css` statt `<style>` im Shadow-DOM; die CSP-Ausnahme hängt danach nur
  noch an TinyMCE.
- Geladen wird erst beim ersten Abspielen.

## Dem Umsetzenden überlassen

Markup der Leiste, Ladeanzeige, Umsetzung des Tempos bei MIDI (Neuplanung ab der aktuellen
Position).
