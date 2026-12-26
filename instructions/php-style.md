# PHP Style and Quality Gate

Applies to: `**/*.php`

- Standard und Grenzen stehen in `phpcs.xml` und werden dort erzwungen (PSR-12,
  4 Leerzeichen, Zeilenlänge 130).
- For substantial PHP changes, run `ddev composer phpcs`.
- If formatting fixes are needed, run `ddev composer phpcbf`.
- Format also files that are not changed.

## Statische Analyse

- Bei jeder Änderung an PHP in `src/` läuft `ddev composer phpstan` und muss grün sein. Der
  Lauf braucht die Datenbank: Er liest die Spalten der Modelle aus dem migrierten Schema.
- `phpstan-baseline.neon` hält die Befunde fest, die es beim Einrichten (2026-12) schon gab.
  **Neue Befunde werden behoben, nicht in die Baseline geschrieben.** Auch ein `@var`, ein Cast
  oder `@phpstan-ignore` nur zum Verstummen ist keine Behebung. Ein echter Fehlalarm bekommt
  eine begründete Ausnahme in `phpstan.neon`.
- Wird ein alter Befund behoben, meldet PHPStan den überzähligen Eintrag. Dann
  `ddev composer phpstan:baseline` laufen lassen; der Diff darf nur Einträge verlieren.
- Jede Beziehung eines Modells nennt Rückgabetyp und Ziel, sonst gelten ihre Felder als
  unbekannt: `/** @return BelongsTo<Event, $this> */ public function event(): BelongsTo`.
