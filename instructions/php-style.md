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
- `phpstan-baseline.neon` ist leer: Die Befunde vom Einrichten (2026-12) sind abgebaut.
  **Neue Befunde werden behoben, nicht in die Baseline geschrieben.** Auch ein `@var`, ein Cast
  oder `@phpstan-ignore` nur zum Verstummen ist keine Behebung. Ein echter Fehlalarm bekommt
  eine begründete Ausnahme in `phpstan.neon`.
- `ddev composer phpstan:baseline` schreibt die Datei neu, etwa nach einem Update von
  PHPStan mit neuen Regeln. Einträge kommen nur mit Zustimmung des Entwicklers hinein.
- Geprüft wird auf **Stufe 8**, also auch jeder mögliche `null`. Ausgenommen ist nur
  `missingType.iterableValue` (ein `array` ohne Angabe des Inhalts).
- Eine Beziehung kann für PHPStan immer `null` sein. Ist ihre Spalte NOT NULL mit
  Fremdschlüssel, steht das am Modell: `@property-read Project $project`. Ob die Angabe zum
  Schema passt, prüft `RequiredRelationsFeatureTest`.
- Wer `list<…>` zusagt, schreibt `->values()->all()`, nicht nur `->all()`.
- Zusatzfelder für eine Vorlage setzt `$model->setAttribute('name', $wert)`, nicht
  `$model->name = $wert`. Zeilen aus `COUNT`/`SUM` sind keine Modelle: `->toBase()->get()`.
- Jede Beziehung eines Modells nennt Rückgabetyp und Ziel, sonst gelten ihre Felder als
  unbekannt: `/** @return BelongsTo<Event, $this> */ public function event(): BelongsTo`.
