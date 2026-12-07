---
name: prod-ops
description: >
  Betrieb der ausgerollten ChorManager-Instanzen auf dem Docker-Host (Live-Instanz und
  Demo-Stack hinter Portainer/SWAG). Use this skill whenever the user pastes output from the
  server (`root@gpit`, `docker exec`, `docker volume`, `mysqldump`, `rclone`, cron, Portainer),
  asks how to do something on production or the demo stack, or the task touches the live
  database, backups on the host, offsite copies, container logs, OIDC/Nextcloud login, mail
  settings in `.env`, fixing wrong data on the live instance, or an SSH tunnel/HeidiSQL into
  the container — e.g. "auf prod", "live-instanz", "demo-umgebung", "am server", "im
  container", "backup wiederherstellen", "rclone", "falsche buchung auf live", "warum feuert
  der alert".
  Nicht für die lokale ddev-Umgebung (dort gilt ddev-workflow) und nicht für Echtdaten, die
  in ddev eingespielt werden sollen.
---

# Prod-Betrieb

Claude hat **keinen Zugang** zum Server. Georg führt jeden Befehl selbst aus und kopiert die
Ausgabe zurück. Die Arbeit hier besteht also aus Befehlen, die beim ersten Einfügen
funktionieren, und aus dem Lesen der Ausgaben, die zurückkommen.

## Regeln

1. **Befehle zum Einfügen, nie selbst ausführen.** Kein `ssh`, kein `curl` gegen die
   Instanz und kein `gh`-Workflow, der deployt, außer Georg verlangt es ausdrücklich.
2. **Erst den App-Weg prüfen.** Bevor SQL gegen Live geschrieben wird, im Repo nachsehen
   (`src/Services`, `src/Routes.php`), ob die App die Korrektur selbst kann. Kann sie es,
   ist der App-Weg die Antwort, der DB-Weg höchstens die Ausweichlösung. Im Kassabuch
   (`finances`) gilt das immer: Buchungen werden storniert (`FinanceBookingService::reverse()`,
   „Stornieren“ im Kassabuch), nie gelöscht. Das Journal `finance_revisions` muss lückenlos
   bleiben.
3. **Erst lesen, dann schreiben.** Jede ändernde Aktion auf Prod (UPDATE/DELETE, Restore,
   `rm`, Volume-Operationen, Neustart) kommt erst, wenn ein lesender Befehl den Ist-Zustand
   gezeigt hat. Davor immer eine Sicherung: `bin/create_backup.php --type=manual` oder
   `mysqldump` in eine Datei.
4. **SQL-Änderungen in zwei Durchläufen.** Ein `docker exec`-Heredoc ist eine eigene
   Sitzung, ein `COMMIT` im nächsten Befehl käme zu spät. Deshalb zweimal derselbe Block:
   zuerst mit `ROLLBACK;` am Ende als Probelauf, der das Ergebnis per `SELECT` zeigt. Erst
   wenn Georg das gesehen hat, folgt derselbe Block mit `COMMIT;`. Vorher Fremdschlüssel und
   abhängige Tabellen prüfen (`SHOW CREATE TABLE …`).
5. **Echtdaten bleiben auf dem Server.** Keine Personendaten in Dateien im Repo, nicht in
   den Scratchpad und nicht in Commits. Abfragen so schreiben, dass sie nur zurückgeben, was
   für die Diagnose nötig ist (Zählungen, IDs, Beträge statt ganzer Mitgliederzeilen).
6. **Fakten unten sind Stand 2026-11.** Widerspricht eine Ausgabe dieser Seite, gilt die
   Ausgabe: weiterarbeiten und Georg anbieten, die Seite nachzuziehen.

## Topologie

| | Live | Demo |
|---|---|---|
| Portainer-Stack | `chorkuma-chormanager` | `chormanager` |
| Container | `chorkuma-chormanager-{app,db,web,webmail}-1` | `chormanager-{app,db,web,webmail}-1` |
| URL | `https://chorkuma.chomano.eu` | eigener Hostname, nur Seed-Daten |
| Daten | **echt** | Seed, darf jederzeit neu aufgesetzt werden |
| Loki-Label | `stack="chorkuma"` (Alert-Regeln hängen daran) | eigener `STACK_ID` |

- Host: `gpit` (Shell als `root`); `grafana.gpit.dedyn.io` für Logs und Alerts
  (`/log-analysis`).
- Oracle Cloud (Frankfurt, aarch64), öffentliche IPv4 `141.144.242.125`. **Kein IPv6 nach
  außen**: `curl -6` scheitert sofort, obwohl DNS für die Chomano-Hosts AAAA-Einträge liefert.
- **Cloudflare-Proxy** vor `chomano.eu`, `www.chomano.eu` und `chorkuma.chomano.eu` (DNS zeigt
  `104.21.x`/`172.67.x`/`2606:4700:…`, nicht den Server). Alle anderen Hosts
  (`*.gpit.dedyn.io`, z. B. Vaultwarden, Grafana) gehen direkt auf den Server. Den Server ohne
  Cloudflare prüfen:
  `curl -sk --resolve chorkuma.chomano.eu:443:141.144.242.125 https://chorkuma.chomano.eu/login`.
- **Uptime Kuma** (Container `uptime-kuma`) läuft auf demselben Host und prüft über die
  öffentlichen Namen, also bei den Chomano-Hosts über Cloudflare. Kippen nur die
  Chomano-Monitore und die direkten (Vaultwarden) bleiben grün, liegt es am Weg über
  Cloudflare, nicht am Server. So am 2026-12-02 (Ausfälle 19-21 Uhr mit 48-s-Timeouts,
  Host, SWAG und App unauffällig). Messläufe vom 2026-12-02 bis 2026-12-05 (alle 15 s über
  Cloudflare, direkt und an nginx) zeigten: seltene, kurze Hänger nur auf dem Weg über
  Cloudflare, gehäuft am 2026-12-02, danach vereinzelt; der Server war nie beteiligt.
  Monitor #7 prüft deshalb direkt (`https://141.144.242.125/login`, Header
  `Host: chorkuma.chomano.eu`, TLS-Fehler ignoriert) und ist der verlässliche Melder für
  echte Ausfälle. Die Cloudflare-Monitore #5/#6 brauchen "Retries", sonst meldet ein
  einzelner Hänger einen Ausfall. Fehlermeldungen:
  `docker logs uptime-kuma 2>&1 | grep Failing`. So liest man sie:
  - `502` an #5 und #7 zugleich: Live-Stack startet neu (meist Watchtower, siehe unten).
  - `ECONNREFUSED …:443` an #7, `521`/`525` an #5/#6: SWAG (`letsencrypt`) ist weg.
  - Timeout nur an #5/#6, #7 grün: Hänger über Cloudflare.
  Messschleifen per curl gegen die Instanz zählen seit `ac5266ac` nicht mehr als
  Seitenaufruf, landen aber weiter im SWAG-Access-Log: nach der Messung beenden.
- **Oracle-Firewall (Security List) und `updateIp.sh`**: Pi-hole läuft auf dem Host, Port 53
  darf aber nicht öffentlich sein (offener Resolver = DNS-Amplification). Deshalb erlaubt die
  Security List Port 53 nur von der Heim-IP. `/root/scripts/updateip/updateIp.sh` (Cron
  minütlich, Log `/var/log/updateIp.log`, logrotate `/etc/logrotate.d/updateip`) fragt
  `dyn.gpit.dedyn.io` direkt bei `ns1.desec.io`/`ns2.desec.org` ab und ersetzt bei einem
  Wechsel per `oci network security-list update --force` **alle** Ingress-Regeln aus
  `ingress-security-rules.json.template`. Eine Änderung an den übrigen Ingress-Regeln gehört
  deshalb in die Vorlage, sonst überschreibt der nächste IP-Wechsel sie. Das Log bleibt leer,
  solange sich nichts ändert; `WARN`/`FEHLER` darin heißt: Regeln unverändert, neuer Versuch
  in einer Minute.
- Grafana hat **zwei Organisationen**. Dashboards wie `chormanager-logs.json` und
  `chormanager-usage.json` gehören ins Main-Org; dessen Datenquelle `loki` zeigt auf
  `http://loki:3100` (7 Tage, Seitenaufrufe 25 Monate). Das Claude-Org fragt `loki-claude`
  ab: maskierte Kopie für Claude, 14 Tage, Vorgabe-Abfragegrenze 30d1h. Meldet ein
  Dashboard "query length … limit: 30d1h" oder fehlen ältere Daten, ist vermutlich das
  falsche Org aktiv (Org-Wechsler links oben).
- Loki-Stack (Portainer-Stack `prometheus_grafana`): Configs auf dem Host unter
  `/data/compose/3/` (`loki-config.yaml`, `config.alloy`, `loki-claude.yaml`), je als
  einzelne Datei in den Container gemountet - ändern nur mit `cat neu > datei`, nie `mv`,
  sonst liest der Container die alte Inode. Prüfen vor dem Neustart:
  `loki -verify-config` bzw. `alloy fmt` in einem Wegwerf-Container aus demselben Image.
  Lokis Daten liegen seit 2026-12-01 im Volume `prometheus_grafana_loki-data` (`/loki`);
  vorher unter `/tmp/loki` im Container und bei jedem Neuerstellen verloren. Das Image hat
  kein `cat`/`wget`; die aktive Config liest man über
  `docker exec grafana wget -qO- http://loki:3100/config`.
- Compose-Datei und `.env` des Live-Stacks liegen unter Portainer:
  `/var/lib/docker/volumes/portainer_data/_data/compose/<id>/`. Die `<id>` liefert
  `docker inspect chorkuma-chormanager-app-1 --format '{{ index .Config.Labels "com.docker.compose.project.working_dir" }}'`.
  Vorlage im Repo: `dist/docker-compose.prod.yml`, Doku: `dist/README.md`.
- Volumes (Präfix = Stack-Name): `_db_data`, `_backup_data`, `_file_data`,
  `_session_data`, `_maintenance_data`, `_snappymail_data` (Altname, enthält Tachyon).
  Auf dem Host unter `/var/lib/docker/volumes/<volume>/_data/`.
- **Watchtower** (Container `watchtower`) aktualisiert jede Nacht um 02:15 die Images auf
  dem Host und startet dabei auch alle Container neu, die vom aktualisierten abhängen. Ein
  neues App-Image bedeutet rund 2 Minuten Ausfall (erst alle stoppen, dann alle starten). Die `db`-Services
  tragen deshalb `com.centurylinklabs.watchtower.enable: "false"` (Vorlage
  `dist/docker-compose.prod.yml`). Grund: Am 2026-12-03 um 02:15 zog Watchtower ein neues
  `mysql:9.7` und riss die Live-Instanz rund 3 Minuten mit, ohne Sicherung davor. Das Label
  wirkt erst, wenn der Stack in Portainer mit der aktuellen Compose-Datei neu ausgerollt ist;
  prüfen mit
  `docker inspect -f '{{ index .Config.Labels "com.centurylinklabs.watchtower.enable" }}' "$DB"`
  (muss `false` ausgeben). Die DB wird bewusst aktualisiert: `create_backup.php --type=manual`,
  dann in Portainer mit „Re-pull image“ neu ausrollen, siehe `dist/README.md` → "Updating the
  database image". App, nginx und Webmail zieht Watchtower weiter selbst nach.
- App ↔ DB über den Unix-Socket (`db_socket`-Volume, `DB_SOCKET`). Ohne ihn scheitert das
  In-App-Backup mit Fehler 2026, siehe `dist/README.md` → Backup.
- Nextcloud-Login (OIDC): Die App ist der Identity-Provider, Nextcloud unter
  `cloud.chorkuma.at` ist der Client. Verwaltung: `php bin/oidc_admin.php` im App-Container.

## Backups

- Täglich 03:00 über `/etc/cron.d/chorkuma-chormanager`:
  `docker exec chorkuma-chormanager-app-1 php /var/www/html/bin/create_backup.php --type=auto`,
  Log in `/var/log/chormanager-backup.log`. Das Skript wechselt selbst auf `www-data`.
- Ablage: Volume `chorkuma-chormanager_backup_data` = `BACKUP_DIR`
  (`/var/backups/chormanager`) im App-Container. Ein Dump entsteht als `*.sql.gz.partial`
  und wird erst nach Abschluss umbenannt. Zu jedem Dump gehört eine `.json`-Beschreibung mit
  `sha256`.
- Lokal behält die App wegen des knappen Platzes nur 2 automatische Backups
  (`BACKUP_MAX_AUTO` in der `stack.env`). Seit die Anhänge auf der Platte liegen (siehe
  unten), sind die Dumps klein; das Limit kann dann steigen - Georgs Entscheidung.
- Kopien außer Haus über rclone auf dem Host, Skript `/root/scripts/backup-docker-volumes.sh`,
  gestartet von `/etc/cron.daily/backup-docker-volumes` (Symlink, läuft über `run-parts`,
  steht deshalb nicht in `/etc/cron.d/`):
  - `crypt:` – verschlüsselte Sicherung der Docker-Volumes (`/backup/volumes/`, rclone sync).
  - `crypt-nc:` – verschlüsselt auf Nextcloud (`nextcloud:Backups/ChorManager`); dort liegen
    die App-Backups, der Datei-Pool unter `crypt-nc:files/` und unter `crypt-nc:config/` die
    Stack-Konfiguration. `rclone copy` mit `--exclude "*.partial"`; davor löscht
    `rclone delete --max-depth 1 --min-age 14d --include "backup_auto_*"` alte Dumps und der
    Nextcloud-Papierkorb wird geleert (er zählt aufs Kontingent, ~10 GB). Ende 2026-11 lief
    die Quota voll, weil das Löschen erst nach 30 Tagen und erst nach dem Upload griff.
  - `crypt-nc:files/` wird nie bereinigt: Dateien gelöschter Anhänge und Dateiversionen
    bleiben dort liegen. Das ist wenig Platz; eine Bereinigung wäre ein eigener Schritt.
- Anhänge liegen seit 2026-12 auf der Platte im Volume `chorkuma-chormanager_file_data`
  (`FILES_STORAGE_PATH`), nicht mehr als BLOB in der Datenbank. **Auf Live erledigt am
  2026-12-01**: 173 Anhänge (307 MB) umgezogen, 0 fehlgeschlagen, Tabelle von ~310 MB auf
  0,1 MB. Der Ablauf unten bleibt für neue Instanzen und für das erneute Umziehen nach dem
  Restore eines alten Dumps. Alles auf dem **Host** (ausführlich: `dist/README.md` →
  "Switching an existing installation"):

  1. **Platz prüfen.** Bei ~310 MB Anhängen und ~390 MB Dump braucht es in der Spitze
     rund 1,3 GB frei: manuelles Backup (~390 MB), Tabellen-Neubau durch die Migration
     (~310 MB, Tabelle kurz gesperrt), umgezogene Dateien (~310 MB, der Platz in der DB
     wird erst nach `OPTIMIZE` frei), Pool `files/` im nächsten Backup (~310 MB). Hier
     passen nur 2 Backups - bei Knappheit vorher ein altes Auto-Backup löschen.

     ```bash
     df -h /var/lib/docker/volumes
     ```

  2. **Vor dem Deploy** sichern - das ist der einzige Rückweg:

     ```bash
     APP=chorkuma-chormanager-app-1
     DB=chorkuma-chormanager-db-1
     docker exec "$APP" php bin/create_backup.php --type=manual
     ```

  3. **Deployen** (Portainer); die Migration läuft beim Start.
  4. **Nach dem Deploy** umziehen und die Tabelle verkleinern:

     ```bash
     docker exec "$APP" php bin/move_attachments_to_disk.php --dry-run
     docker exec "$APP" php bin/move_attachments_to_disk.php
     docker exec -i "$DB" sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' <<'SQL'
     OPTIMIZE TABLE attachments;
     SQL
     ```

  5. Tabellengröße nach `OPTIMIZE` nur mit `SET SESSION information_schema_stats_expiry = 0`
     ablesen (siehe Fallstricke), sonst steht noch der alte Wert da.
  6. Am nächsten Backup prüfen: Dump-Größe deutlich kleiner, `files_count` in der `.json`
     gestiegen.

  - `fehlgeschlagen: N` (Exit 1): Diese Anhänge bleiben unverändert in der DB und werden
    weiter von dort ausgeliefert. Grund je ID im Log `attachment.move.failed`: `temp_write`
    (Platte voll - Platz schaffen, erneut starten), `checksum_mismatch` (`file_data` prüfen,
    erneut starten), `length_mismatch` (Zeile in sich falsch - bleibt in der DB, Anhang neu
    hochladen lassen).
  - Abgebrochener Lauf: höchstens eine verwaiste Datei, aufräumen mit
    `docker exec "$APP" php bin/purge_file_trash.php --orphans` (geht auch ohne Dateiablage;
    vorher `--dry-run`).
  - **Nie auf ein Image von vor der Umstellung zurückrollen** - es liefert neue Anhänge leer
    aus. Zurück nur zusammen mit dem Backup aus Schritt 2.
  - Ein reiner `mysqldump` enthält keine Anhänge mehr; dafür das In-App-Backup nehmen oder
    `_file_data` mitsichern.
- Restore eines heruntergeladenen Backups: `dist/README.md` → "Restoring a downloaded
  backup". Ohne passende `.json` (sha256) bricht der Restore ab. IMAP-Passwörter lassen sich
  nur entschlüsseln, wenn `MAIL_CREDENTIAL_KEY` zur `mail_key_id` passt.

## Befehlsgerüste

Variablen einmal setzen, dann bleiben die Befehle kurz:

```bash
APP=chorkuma-chormanager-app-1
DB=chorkuma-chormanager-db-1
```

Lesende Abfrage (die Zugangsdaten kommen aus der Umgebung des Containers, nie im Klartext):

```bash
docker exec -i "$DB" sh -c 'mysql -t -uroot -p"$MYSQL_ROOT_PASSWORD" --default-character-set=utf8mb4 "$MYSQL_DATABASE"' <<'SQL'
SELECT id, running_number, amount FROM finances WHERE running_number = 42;
SQL
```

Sicherung vor einer Änderung:

```bash
docker exec "$DB" sh -c 'mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --set-gtid-purged=OFF "$MYSQL_DATABASE"' | gzip > ~/pre-fix-$(date +%Y%m%dT%H%M).sql.gz
```

`--set-gtid-purged=OFF` ist bei MySQL 9.7 Pflicht, sonst lässt sich der Dump nicht wieder
einspielen.

Änderung, erster Durchlauf (Probelauf, ändert nichts):

```bash
docker exec -i "$DB" sh -c 'mysql -t -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' <<'SQL'
START TRANSACTION;
UPDATE users SET is_active = 0 WHERE id = 123;
SELECT id, is_active FROM users WHERE id = 123;
ROLLBACK;
SQL
```

Zweiter Durchlauf: derselbe Block, letzte Zeile `COMMIT;` statt `ROLLBACK;`.

App-Konsole: `docker exec "$APP" php bin/<skript>.php …` (Arbeitsverzeichnis
`/var/www/html`). Logs: `docker logs --since 1h "$APP"`; strukturiert in Grafana/Loki.

## Fallstricke

- **Shell des Eingabeorts.** Auf dem Host läuft bash. Lokal läuft PowerShell, dort gibt es
  kein `<` (`ddev mysql < datei.sql` → ParserError). Stattdessen
  `Get-Content datei.sql -Raw | ddev mysql` oder `cmd /c "ddev mysql < datei.sql"`. Bei jedem
  Befehl dazuschreiben, wo er läuft: **Host**, **lokal (PowerShell)** oder **im Container**.
- **Platzhalter vermeiden.** Was sich ermitteln lässt (Pfad, Container), erst mit einem
  Befehl ermitteln lassen, statt `<pfad-zum-stack>` auszugeben.
- **Copy-&-Paste-Unfälle.** Ein Ordner namens `-p` entsteht, wenn ein umbrochenes
  `-p"$PW"` einzeln ausgeführt wird. Mehrzeilige Befehle nur als Heredoc oder mit `\` am
  Zeilenende ausgeben, in einem Block.
- **MySQL-Benutzer** werden nur beim allerersten Start mit leerem `db_data` angelegt. Wird
  danach `.env` geändert, folgt `Access denied`. Siehe `dist/README.md` → "Troubleshooting a
  duplicated stack".
- **Tabellengrößen aus `information_schema` sind zwischengespeichert** - MySQL hält
  `data_length`/`index_length` bis zu einen Tag (`information_schema_stats_expiry`, Vorgabe
  86 400 s). Nach `OPTIMIZE TABLE` oder einem großen Löschlauf zeigt die Abfrage deshalb
  noch den alten Wert (so beim Anhang-Umzug am 2026-12-01: 310,5 MB statt 0,1 MB). Für den
  echten Wert die Statistik in derselben Sitzung abschalten oder die Datei ansehen:

  ```bash
  docker exec -i "$DB" sh -c 'mysql -t -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' <<'SQL'
  SET SESSION information_schema_stats_expiry = 0;
  SELECT table_name, ROUND((data_length + index_length)/1024/1024, 1) AS mb
  FROM information_schema.TABLES WHERE table_schema = DATABASE() ORDER BY mb DESC LIMIT 10;
  SQL
  ls -lh /var/lib/docker/volumes/chorkuma-chormanager_db_data/_data/choir_db/<tabelle>.ibd
  ```

  Dasselbe gilt für die Speicherübersicht der App (`DatabaseUsageProvider` liest diese
  Werte): Sie kann nach einem Umzug bis zu einen Tag lang zu viel anzeigen.
- **Demo neu aufsetzen** ist erlaubt (nur Seed-Daten). Live **nie**: Dort gibt es nur
  gezielte, gesicherte Korrekturen.
