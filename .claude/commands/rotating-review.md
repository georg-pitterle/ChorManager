# Rotierender Code-Review

Ein geplanter Lauf prüft täglich zuerst die neuen Commits, danach einen Abschnitt der Anwendung.

## Use when
Ein rotierender Review-Lauf ansteht oder der Zählerstand fortgeschrieben werden soll.

## Do not use when
Es geht um einen gewöhnlichen Review einer Änderung — dafür ist kein Zähler nötig.

## Ablauf

1. **Vollständige Historie.** `git fetch --unshallow origin main` (bzw. `git fetch origin
   main`, wenn der Klon schon vollständig ist), dann auf dem Stand von `origin/main` arbeiten.
2. **Neue Commits zuerst.** `php bin/rotating_review_state.php commits` nennt alles, was seit
   dem letzten Lauf gelandet ist. Jeden davon mit `git show` lesen und prüfen: Korrektheit,
   Rechte und Sicherheit, Projektregeln, und nach `instructions/single-source-rules.md`, ob
   eine Regel im übrigen Bestand schon steht. Dort sind Fehler am frischesten, und niemand
   hat sie bisher gesehen. Eine leere Ausgabe heißt: nichts Neues.
3. **Dann der Abschnitt**, der an der Reihe ist (siehe unten) - auch an Tagen mit neuen
   Commits, sonst käme die Reihe in aktiven Wochen nie voran.
4. Eindeutige Fehler beheben, Entscheidungen in den Bericht. Kommt eine Fehlerart zum
   wiederholten Mal vor, gehört zum Fix ein Wächter (Test oder Constraint).
5. **Oberfläche geändert?** Berühren die Fixes `templates/`, `public/js/` oder `public/css/`,
   laufen vor dem Landen die E2E-Szenarien: `bash bin/e2e-cloud.sh` im Hintergrund, rund vier
   Minuten. PHPUnit führt kein JavaScript aus und sieht solche Schäden nicht. Ein roter Lauf
   geht nicht auf `main`; war das Szenario schon vor dem Fix rot, steht das im Bericht.
6. Zähler fortschreiben mit `advance`, Landen nach `/git-commit`.

Der Bericht nennt die geprüften Commits und den Abschnitt getrennt und stuft jeden Befund ein:
**Nutzer betroffen**, **Falle** (heute nicht erreichbar) oder **Kosmetik**.

## Welcher Abschnitt an der Reihe ist

Entscheidet die Lauf-Nummer in `.claude/rotating-review-state.json` — nicht das Datum,
damit ein ausgefallener Tag oder ein zusätzlicher Handlauf die Reihenfolge nicht
verschiebt.

## Zählerstand nie von Hand schreiben

Lesen und Fortschreiben laufen über `bin/rotating_review_state.php`:

```bash
ddev php bin/rotating_review_state.php section   # Abschnitt des anstehenden Laufs
ddev php bin/rotating_review_state.php commits   # neue Commits seit dem letzten Lauf
ddev php bin/rotating_review_state.php read      # ganzer Zustand als JSON
ddev php bin/rotating_review_state.php advance   # Lauf verbuchen, Zähler +1
```

`advance` schreibt den gerade gelaufenen Abschnitt und den geprüften Stand von
`origin/main` nach `lastRun` und erhöht `runNumber`. Ab diesem Stand zählt `commits` beim
nächsten Mal. Es gehört an das Ende des Laufs, in denselben Commit wie die Fixes —
oder allein, wenn es nichts zu beheben gab.

Der Grund für das Skript: Das Fortschreiben über das Datei-Werkzeug des Agenten blieb
wiederholt an einer Rückfrage hängen. Bei einem unbeaufsichtigten Lauf ist das ein
Abbruch, und der Zähler bleibt stehen — der nächste Lauf prüft dann denselben
Abschnitt noch einmal, und die Reihe kommt nie durch.

## Abschnitte ändern

Die Liste steht in der Datei unter `sections`, nicht im Skript. Die Vorgabe im Skript
greift nur, solange es die Datei noch nicht gibt. Wird die Liste geändert, richtet
sich die Reihe ab dem nächsten Lauf danach.
