# Testläufe

Welcher Testbefehl wann läuft, gegen welche Datenbank, und was ein roter
paralleler Lauf bedeutet.

## Use when
Tests laufen sollen, ein Testlauf rot ist, oder ein Befund nachgestellt wird.

## Do not use when
Es geht um das Schreiben neuer Tests — die Pflicht dazu steht in `AGENT.md`, das Wie in
`/writing-tests`.

## Welcher Befehl wann

| Lage | Befehl | Dauer |
|---|---|---|
| an einer Stelle arbeiten | `ddev php vendor/bin/phpunit --filter "<Muster>"` | Sekundenbruchteile |
| **volle Suite, Regelfall** | **`ddev composer test:parallel`** | rund 15 s |
| volle Suite, sequenziell | `ddev composer test` | rund 40 s |
| Oberfläche im Browser, Cloud-Container | `bash bin/e2e-cloud.sh` (siehe `tests/e2e/README.md`) | rund 4 min |

**Die volle Suite läuft parallel**, auch vor einem Commit. Das ist nicht nur schneller,
es ist auch strenger: der parallele Lauf deckt Tests auf, die sich auf etwas verlassen,
das eine andere Testklasse im selben Prozess gesetzt hat. Vier solche Fälle steckten in
der Suite, ohne dass der sequenzielle Lauf je etwas gemeldet hätte.

Sequenziell wird nur gelaufen, wenn ein paralleler Befund nachgestellt werden soll oder
paratest selbst in Verdacht steht.

Für einen einzelnen Test bleibt `--filter` das Mittel der Wahl: paratest startet vier
Prozesse, von denen jeder seine Datenbank vorbereitet, und ist für einen Ausschnitt
langsamer als ein einzelner Prozess.

## Datenbank eines Testlaufs

Die Suite läuft nicht gegen die Entwicklungsdatenbank. `tests/bootstrap.php` leitet den
Namen ab (`db` wird zu `db_test`), legt die Datenbank bei Bedarf an und migriert sie —
über `bin/prepare_test_database.php`, das bei jedem Lauf mitläuft und rund eine Sekunde
kostet. Eine neue Migration ist damit im nächsten Testlauf von selbst eingespielt.

Ein zweiter gleichzeitiger Lauf auf derselben Datenbank bricht ab (`Tests\Support\TestRunLock`).
Das ist Absicht: zwei Läufe auf einem Bestand überschreiben einander, und das sah bisher
aus wie ein sporadisch undichter Test.

Gegen eine andere Datenbank läuft die Suite nur mit `ALLOW_NON_TEST_DATABASE=1`.

Jeder paratest-Prozess bekommt über `TEST_TOKEN` eine eigene Datenbank (`db_test_1` und
so weiter) und eine eigene Sperre. Weil die Reihenfolge der Test-Suites aus `phpunit.xml`
dann nur noch innerhalb eines Prozesses gilt, prüft zusätzlich jeder Prozess am Ende
selbst, ob er Zeilen hinterlassen hat — der Leck-Wächter deckt parallel also dasselbe ab
wie sequenziell.

## Ein Test ist parallel rot und allein grün

Dann hängt er an der Reihenfolge: er verlässt sich auf etwas, das eine andere Testklasse
im selben Prozess gesetzt hat — `$_SESSION`, eine Umgebungsvariable, eine Twig-Funktion.
Das gehört in den eigenen `setUp()`, nicht in die Hoffnung auf einen Vorgänger.

## Passwörter in Tests

Gehasht wird über `App\Util\PasswordHasher::hash()`, nie über `password_hash()` direkt.
Im Testlauf (`APP_ENV=test`) senkt der Hasher den bcrypt-Aufwand auf das Minimum; ein
Hash mit dem Standardaufwand kostet im Container rund 160 ms, und die Suite legt in
`setUp()` reihenweise Personen an. `tests/Unit/TestSuite/PasswordHashingGoesThroughTheHasherTest`
wacht darüber.
