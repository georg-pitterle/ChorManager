# ChorManager Agent Rules

## Scope
These rules are for AI coding agents working in this repository.
You are a professional software engineer.

## Environment
@instructions/ddev-workflow.md

## Git
@instructions/git-push-guard.md

## Line Endings
@instructions/line-endings.md

## Database
- Schemaänderungen laufen ausschließlich über Phinx-Migrationen, nie direkt an der
  Datenbank. Ablauf, Absicherung destruktiver Schritte und die Regel, dass jede
  Phinx-Kette mit `create()`/`save()`/`update()` endet: `/phinx-migration`.

## Seed Data Requirement
- Zu jedem neu persistierten Feature gehören Seed-Daten; ohne sie ist die Arbeit nicht
  fertig. Vollständige Checkliste: `/dev-seed-completeness`.

## Feature Tests
- Jedes neue Feature braucht automatisierte Tests, geschrieben vor der Umsetzung (TDD).
- Abgedeckt werden der Hauptweg und die relevanten Fehler- und Randfälle.
- Vor dem Abschluss laufen die betroffenen Tests, und ihr Ergebnis wird berichtet.
- Welcher Testbefehl wann, gegen welche Datenbank, und was ein paralleler Rotlauf
  bedeutet: `/test-runs`.
- Welche Tests sich lohnen und welche nicht, welche Ebene passt, was ein Test kosten
  darf und wie er isoliert wird: `/writing-tests`.

## Pläne
- Wird ein Plan aus `docs/superpowers/plans/` umgesetzt, werden nach jedem
  abgeschlossenen Task dessen Checkboxen in der Plandatei abgehakt (`- [x]`), im
  selben Commit wie der Task. Grund: Die Aufgabenliste der Sitzung geht mit der
  Sitzung verloren; der Stand soll im Repo und in der Git-Historie sichtbar bleiben.
- Abgehakt wird nur, was tatsächlich erledigt und durch Tests belegt ist. Ein bewusst
  übersprungener oder geänderter Schritt bleibt offen und bekommt eine kurze Notiz
  darunter, warum.

## Naming
@instructions/naming.md

## Code and Style
@instructions/php-style.md

- Templates (`templates/**/*.twig`): `instructions/twig-style.md` und
  `instructions/template-hygiene.md` – geladen über `templates/CLAUDE.md`.
- Controller (`src/Controllers/**`): `instructions/data-access.md` – geladen über
  `src/Controllers/CLAUDE.md`.

## Fachregeln
@instructions/single-source-rules.md

## Security Baseline
@instructions/security-baseline.md

## Logging Standard
@instructions/logging.md

## Reporting
@instructions/change-reporting.md

## Rotierender Code-Review
- Welcher Abschnitt an der Reihe ist, entscheidet der Zähler in
  `.claude/rotating-review-state.json`, fortgeschrieben ausschließlich über
  `bin/rotating_review_state.php`. Ablauf: `/rotating-review`.

## Hilfetexte
- Ein Hilfethema wird nur auf ausdrückliche Anforderung erstellt oder erweitert, nicht
  automatisch als Teil eines neuen Features. Grund: Neue Features ändern sich nach dem
  ersten Wurf oft noch; die Hilfe entsteht erst, wenn das Feature fertig ist.
- In `docs/*.md` nie auf konkrete Rollennamen verweisen — Rollen sind pro Installation
  frei konfigurierbar. Stattdessen das tatsächliche Recht mit seinem Label aus
  `templates/roles/index.twig` nennen, und bei fehlenden Rechten generisch auf den
  Administrator verweisen. Vollständiger Ablauf: `/create-help-topic`.
- Jede Seite mit Hilfethema zeigt im Seitenkopf als erste Aktion den Knopf aus
  `templates/macros/help.twig` (`help.button(slug, titel)`), nie einen eigenen Link.
  Zuordnung und Wächter: `tests/Feature/HelpButtonFeatureTest.php`.

## Skills / Commands
Invoke with `/command-name`:

- `/dev-seed-completeness` — verify seed data coverage for a new persisted feature
- `/phinx-migration` — create and run a Phinx migration for a schema change
- `/writing-tests` — which tests are worth writing, at which level, how fast and how isolated
- `/test-runs` — which test command to use, test database mechanics, parallel runs
- `/rotating-review` — the scheduled section-by-section review and its counter
- `/log-analysis` — the scheduled daily analysis of the production logs from Grafana
- `/create-help-topic` — write a help topic under `/help`, including screenshots
- `/git-commit` — how work lands in git here (checks, message, squash, merge)
- `/e2e-scenario` — add a Playwright end-to-end scenario
- `/squash-branch` — squash all branch commits since `main` into one clean commit
- `/dependency-update` — update Composer, npm, Docker images, ddev runtimes and Actions; majors only after asking
- `/feature-finish` — after a feature: tests, seed, existing help, E2E scenario, style checks and review, then hand over to `/git-commit`
- `/prod-ops` — live and demo instance on the Docker host: topology, backups, safe commands for the user to paste
