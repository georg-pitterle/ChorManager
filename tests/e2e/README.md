# E2E-Tests (Playwright) — Run-Befehle

Automatisches Erkundungs-Netz für ChorManager: Bootstrap-Szenarien, Rollen-Autorisierung
und ein aggressiver Crawler über alle Routen. Läuft gegen die lokale DDEV-Instanz.

> Alle Befehle vom **Projekt-Root** ausführen (`d:\Proggen\ChorManager`).
> `--config tests/e2e/playwright.config.mjs` ist immer nötig.
>
> **Auf dem Host ausführen, NICHT im DDEV-Container** (`ddev exec` o. Ä.): Der Browser
> (Chromium) liegt auf dem Host, die Tests rufen die Seite über `https://e2e.chormanager.ddev.site`
> auf, und `globalSetup` nutzt die `ddev`-CLI (die es nur auf dem Host gibt). `php`/`mysql`
> laufen automatisch über `ddev ...` im `bin/fresh-db.sh`-Skript.

## Vorbedingungen

```bash
ddev start                       # DDEV läuft, https://chormanager.ddev.site erreichbar
npx playwright install chromium  # einmalig: Browser installieren
```

> Die Suite läuft gegen einen **eigenen Host** `https://e2e.chormanager.ddev.site` mit eigener
> Datenbank `db_test_e2e`, eigenem Dateiablageordner `var/files-e2e`, eigenem
> Backup-Verzeichnis `/tmp/chormanager-e2e-backups` (im Container, nach dem Lauf gelöscht) und eigener `APP_URL`
> (`.ddev/nginx_full/nginx-site.conf`, Werte gespiegelt in `steps/environment.mjs`). Jeder Lauf
> startet mit **fresh-db** (`globalSetup`) – geleert wird nur `db_test_e2e`, die **Dev-DB bleibt
> unangetastet**, und auf `https://chormanager.ddev.site` lässt sich parallel weiterarbeiten.
> Gemeinsam bleibt nur das Mailpit-Postfach; die Newsletter-Szenarien suchen über eindeutige
> Betreffzeilen und stolpern daher nicht über fremde Mails.

## Im Cloud-Container (ohne ddev)

```bash
bash bin/e2e-cloud.sh                                 # alle Szenarien, rund vier Minuten
bash bin/e2e-cloud.sh scenarios/polls.e2e.test.mjs    # nur ein Szenario
bash bin/e2e-cloud.sh --project=scenarios -g "Storno" # Argumente gehen an Playwright
```

Das Skript stellt nach, was sonst ddev liefert: dieselben Adressen (über `/etc/hosts`), nginx mit
der Konfiguration aus `.ddev/nginx_full`, php-fpm, Mailpit und einen Ersatz für den `ddev`-Befehl
(`tests/e2e/cloud/ddev`). Lokal rufen die Bausteine den Web-Container direkt per `docker exec` auf,
hier schaltet `E2E_CONTAINER_CLI=ddev` sie auf den Ersatz um (`runInWebContainer()` in
`steps/shell.mjs`). Neue Feature-Schalter gehören in `APP_ENVIRONMENT` im Skript, sonst überspringt die
Suite das Modul. Protokolle liegen in `/run/chormanager-e2e`. Der Crawler läuft dort nicht mit.

## Häufigste Befehle

Für jeden Befehl gibt es eine npm-Abkürzung (siehe `scripts` in `package.json`):
`npm run e2e`, `e2e:scenarios`, `e2e:crawler`, `e2e:checks`, `e2e:ui`, `e2e:headed`.

```bash
# Komplette Suite (checks + scenarios + crawler), headless  ->  npm run e2e
npx playwright test --config tests/e2e/playwright.config.mjs

# Nur die Szenarien (Erstlauf, Rollen-Autorisierung, Newsletter, Finanzen)
npx playwright test --config tests/e2e/playwright.config.mjs --project=scenarios

# Nur der Crawler (läuft dank dependency zuerst die scenarios)
npx playwright test --config tests/e2e/playwright.config.mjs --project=crawler

# Nur die reinen Unit-Checks (Crawler-Helfer, kein Browser nötig — aber fresh-db läuft trotzdem)
npx playwright test --config tests/e2e/playwright.config.mjs --project=checks
```

## Einzelne Dateien / Tests

```bash
# Praxis-Erstlauf (SATB prüfen, 8 Mitglieder, Projekt)
npx playwright test --config tests/e2e/playwright.config.mjs scenarios/first-run.e2e.test.mjs

# Rollen-Autorisierung (jede Rolle sieht nur Erlaubtes)
npx playwright test --config tests/e2e/playwright.config.mjs scenarios/role-authorization.e2e.test.mjs

# Newsletter-Versand (Vorlagen, Empfängerkreise, Sperre)
npx playwright test --config tests/e2e/playwright.config.mjs scenarios/newsletter-dispatch.e2e.test.mjs

# Finanzverwaltung (Konten, Buchungen, Import, Storno, Jahressperre)
npx playwright test --config tests/e2e/playwright.config.mjs scenarios/finance-management.e2e.test.mjs

# Crawler
npx playwright test --config tests/e2e/playwright.config.mjs crawler/crawl.e2e.test.mjs

# Nach Testnamen filtern (Teilstring)
npx playwright test --config tests/e2e/playwright.config.mjs -g "8 Mitglieder"
```

## Zuschauen (Browser sichtbar)

```bash
# Interaktiver UI-Modus: Tests anklicken, zuschauen, zurückspulen
npx playwright test --config tests/e2e/playwright.config.mjs --ui

# Sichtbares Browserfenster (maximiert), ein Worker — gut zum Mitschauen
npx playwright test --config tests/e2e/playwright.config.mjs scenarios/first-run.e2e.test.mjs --headed --workers=1
npx playwright test --config tests/e2e/playwright.config.mjs crawler/crawl.e2e.test.mjs --headed --workers=1

# Schritt-für-Schritt mit Inspector
npx playwright test --config tests/e2e/playwright.config.mjs scenarios/role-authorization.e2e.test.mjs --debug
```

> Hinweis: Setup + Login laufen im `globalSetup` in einem eigenen, **headless** Browser —
> die sichst du auch mit `--headed` nicht. Die Szenario-/Crawler-Tests starten bereits
> angemeldet (gespeicherte Session).

### Fenstergröße

`--headed` und `--ui` schalten automatisch in den Zuschau-Modus (`steps/browser.mjs`): der
Viewport wird auf `null` gesetzt, dadurch füllt die Seite das **maximierte** Fenster
(`--start-maximized`). Headless bleibt es bei fixen 1600x900, damit Layout und Screenshots
deterministisch sind.

Das gilt auch für Fenster, die ein Szenario selbst öffnet (Login als anderer Benutzer): solche
Kontexte müssen über `newBrowserContext(browser)` aus `steps/browser.mjs` erzeugt werden.
`browser.newContext()` erbt die Config **nicht** und liefert sonst Playwrights kleinen
Default-Viewport (1280x720).

Erzwingen lässt sich der Zuschau-Modus mit `E2E_WATCH=1` (z. B. wenn `--headed` erst per
`PWDEBUG` gesetzt wird).

## Mobiler Lauf

```bash
npm run e2e:mobile                                   # komplette Suite mit Telefon-Viewport
npm run e2e:mobile -- --project=scenarios            # nur die Szenarien
npm run e2e:mobile -- -g "Kassabuch" --headed --workers=1
```

`npm run e2e:mobile` setzt `E2E_VIEWPORT=mobile` (via `run-mobile.mjs`, weil `VAR=x befehl`
in PowerShell nicht funktioniert) und schaltet damit die **ganze** Suite auf 393x727 plus
`hasTouch` um. Bewusst kein zweites Playwright-Project: Desktop und Mobile würden sonst
parallel dieselben Fixtures gegen dieselbe DB anlegen.

Zwei Dinge, die dabei wichtig sind:

- **Kein `isMobile`.** Mit `isMobile: true` meldet Chromium einen visuellen Viewport von
  788x1458, während das CSS-Layout 393px breit bleibt. Playwright hält Elemente dann nie für
  „stable", jeder Klick auf einen Modal-Button läuft in den Timeout (verifiziert). Die
  Touch-Events liefert `hasTouch` auch ohne diese Emulation.
- **Navigation steckt im Burger.** Unter Bootstraps lg-Breakpoint sind Menülinks im DOM, aber
  unsichtbar. Tests, die Menülinks anfassen oder deren Sichtbarkeit prüfen, müssen vorher
  `openMainNavigation(page)` aus `steps/navigation.mjs` aufrufen — sonst prüfen sie mobil
  stillschweigend nichts.

## Iterativ entwickeln (DB behalten, schneller)

```bash
# Überspringt fresh-db + Bootstrap, WENN eine gültige Session (.auth/admin.json) existiert.
# Erster Lauf ohne die Variable erzeugt die Session; danach:
E2E_KEEP_DB=1 npx playwright test --config tests/e2e/playwright.config.mjs scenarios/role-authorization.e2e.test.mjs
```

## DB manuell zurücksetzen

```bash
bash bin/fresh-db.sh db_test_e2e
# leere, migrierte E2E-DB ohne User -> e2e.chormanager.ddev.site zeigt /setup
# (ohne Argument trifft es die Dev-DB "db")
```

## Nützliche Flags

```bash
--workers=1        # seriell (stabiler zum Zuschauen/Debuggen)
--headed           # sichtbares Browserfenster
--ui               # interaktiver UI-Modus
--debug            # Playwright Inspector (Schritt für Schritt)
-g "<text>"        # nur Tests mit passendem Namen
--project=<name>   # checks | scenarios | crawler
--trace on         # Trace immer aufzeichnen (sonst nur retain-on-failure)
npx playwright show-report   # letzten HTML-Report öffnen
```

## Fehlerbehebung

- **`WSL ... execvpe(/bin/bash) failed` beim Start (z. B. im VS-Code-Terminal):** Dort löst
  `bash` auf WSL-bash statt Git Bash auf. Der Test sucht Git Bash automatisch
  (`C:\Program Files\Git\bin\bash.exe`). Liegt Git woanders, den Pfad per Umgebungsvariable
  setzen: `E2E_BASH="C:\Pfad\zu\Git\bin\bash.exe"`. Voraussetzung: **Git for Windows** installiert.
- **`fresh-db.sh fehlgeschlagen`:** Läuft DDEV? `ddev start`. Danach `bash bin/fresh-db.sh db_test_e2e`
  einzeln testen; die Meldung nennt Exit-Code und stderr.

## Ergebnisse deuten

- **Szenarien**: harte Assertions (Struktur, Anlegen, Rollen-403 + Navigation).
- **Crawler**: prüft je Seite HTTP 5xx / unerwartetes 4xx, PHP-/Exception-Ausgabe,
  JS-Konsolen-Fehler, kaputte interne Links. Gefährliche Aktionen (Logout, Backup-Restore,
  Key-Rotation, Admin-Selbstlöschung, DB-Reset) sind per Denylist gesperrt.
- Ausführliches Runbook: [../../docs/e2e/first-run-runbook.md](../../docs/e2e/first-run-runbook.md)
