# Choir Manager - Production Deployment with Portainer and SWAG

This directory contains a production stack for Portainer. The web container is not published directly and is intended to be reached through an existing linuxserver.io SWAG instance on the shared Docker network `portainer_network`.

## Deployment Model

- `db` is only reachable on an internal Docker network.
- `app` runs PHP-FPM and database migrations automatically on startup.
- `web` serves the application over HTTP only inside Docker.
- `web` is attached to the external network `portainer_network` so SWAG can reverse proxy to it.
- No public ports are opened by this stack.

## Prerequisites

- Portainer stack deployment or Docker Compose on the target host
- An existing SWAG container attached to `portainer_network`
- At least 2 GB RAM and 5 GB free disk space
- Access to GitHub Container Registry `ghcr.io`

## Portainer Deployment

1. Copy the values from `.env.example` into Portainer stack environment variables.
2. Deploy the stack with `docker-compose.prod.yml`.
3. Ensure the external Docker network `portainer_network` already exists and SWAG is attached to it.
4. Create a SWAG proxy config that forwards your hostname to `http://chormanager-web-prod:80`.

If you deploy without Portainer, create the external network first:

```bash
docker network create portainer_network
docker compose --env-file .env -f docker-compose.prod.yml up -d
```

## Environment Variables

| Variable               | Description                            | Default         | Required |
| ---------------------- | -------------------------------------- | --------------- | -------- |
| `APP_IMAGE_TAG`        | Image tag from GHCR                    | `latest`        | No       |
| `STACK_ID`             | Suffix for the shared-network aliases  | `prod`          | No       |
| `DB_DATABASE`          | MySQL database name                    | -               | **Yes**  |
| `DB_USERNAME`          | MySQL user                             | -               | **Yes**  |
| `DB_PASSWORD`          | MySQL password                         | -               | **Yes**  |
| `DB_PORT`              | Database port used by the app config   | `3306`          | No       |
| `MYSQL_ROOT_PASSWORD`  | MySQL root password                    | -               | **Yes**  |
| `SMTP_HOST`            | SMTP server host                       | -               | **Yes**  |
| `SMTP_PORT`            | SMTP server port                       | `587`           | No       |
| `SMTP_AUTH`            | SMTP authentication enabled (`1/0`)    | `1`             | No       |
| `SMTP_USERNAME`        | SMTP username                          | -               | **Yes**  |
| `SMTP_PASSWORD`        | SMTP password                          | -               | **Yes**  |
| `SMTP_ENCRYPTION`      | SMTP encryption (`tls`, `ssl`, `none`) | `tls`           | No       |
| `SMTP_FROM_EMAIL`      | Sender email address                   | -               | **Yes**  |
| `SMTP_FROM_NAME`       | Sender display name                    | `Chor-Manager`  | No       |
| `SMTP_TIMEOUT`         | Seconds to wait for connect and each SMTP reply | `30`   | No       |
| `SCALEWAY_TEM_TOPIC_ARN` | Topics and Events topic of the Scaleway TEM webhook; empty disables `/mail/delivery/scaleway` | - | No |
| `REMEMBER_ME_DAYS`     | Remember-me cookie lifetime in days    | `30`            | No       |
| `INVITATION_HANDOFF_URL`   | Optional http(s) URL linked in the invitation e-mail | -    | No       |
| `INVITATION_HANDOFF_LABEL` | Link text for the handoff link         | `Erste Schritte`| No       |
| `TZ`                   | Container timezone                     | `Europe/Vienna` | No       |
| `MAIL_CREDENTIAL_KEY`     | Encrypts stored IMAP passwords at rest (`openssl rand -base64 32`)   | -               | **Yes**  |
| `WEBMAIL_SSO_SECRET`      | Shared secret app ⇄ Tachyon plugin (`openssl rand -base64 32`)       | -               | **Yes**  |
| `APP_URL`                 | Public HTTPS URL, used for the webmail SSO redirect                  | -               | **Yes**  |
| `PAGE_VIEW_SECRET`        | Key for the monthly pseudonymous ID in the page view statistics (`openssl rand -base64 32`). Empty counts page views only, no members. See "Usage statistics". | - | No |
| `MAIL_ALLOW_PRIVATE_HOSTS`| Allow IMAP hosts on private/loopback networks (SSRF guard opt-out)   | `0`             | No       |
| `MAIL_ALLOWED_DOMAINS`    | Domains of the mail addresses members may store as mailbox, comma-separated. Empty means no mailbox is allowed. | - | With mailboxes |
| `MAIL_ALLOWED_HOSTS`      | IMAP/SMTP servers members may enter as host, comma-separated, whole names. Empty means no mailbox is allowed. Needed because the webmail keeps its server configuration per domain: a freely chosen host would let one member redirect everybody's credentials. | - | With mailboxes |
| `TRUSTED_PROXIES`         | Reverse proxies whose `X-Forwarded-*` headers are believed, IP or CIDR, comma-separated. Set it to `172.16.0.0/12` (or the subnet of `portainer_network`): SWAG and the stack's own `web` container sit in front, so without it the client address the application sees is a container IP for every request - one shared login rate-limit bucket for all members and a useless `ip` field in every log line. The stack starts without it, which is why it has to be set deliberately. The webmail container receives the same list. | - | **Yes** |
| `WEBMAIL_UPLOAD_MAX_SIZE` | Upload limit inside the webmail container                            | `25M`           | No       |
| `WEBMAIL_MEMORY_LIMIT`    | PHP memory limit inside the webmail container                        | `128M`          | No       |
| `BACKUP_DIR`              | In-app backup directory; must be inside the `backup_data` volume     | `/var/backups/chormanager` | No |
| `BACKUP_MAX_MANUAL`       | Manual backups kept; new ones are refused at the limit               | `5`             | No       |
| `BACKUP_MAX_AUTO`         | Automatic backups kept; the oldest is rotated out                    | `7`             | No       |
| `FEATURE_FILES`           | Enable the file management module (team folders)                     | `false`         | No       |
| `FILES_STORAGE_PATH`      | Storage directory for files; must be inside the `file_data` volume   | `/var/lib/chormanager-files` | No |
| `FILES_MAX_UPLOAD_MB`     | Per-file upload limit; keep below `client_max_body_size`             | `90`            | No       |
| `FILES_MAX_VERSIONS`      | Versions kept per file                                               | `10`            | No       |
| `FILES_TRASH_DAYS`        | Days in the trash before final deletion                              | `30`            | No       |
| `FILES_TOTAL_QUOTA_MB`    | Total limit of `FILES_STORAGE_PATH`: team folders plus attachments   | `0`             | No       |
| `FILES_MAX_ZIP_MB`        | Upper limit for downloading a folder as ZIP                          | `500`           | No       |

`DB_SOCKET` is fixed in the compose file, not a stack variable: the app reaches
MySQL through its Unix socket (see "In-app backup and the auth plugin").

SMTP is configured exclusively via environment variables. It is no longer managed in the application UI.

The mailbox / webmail feature is separate from the transactional SMTP above:
`MAIL_CREDENTIAL_KEY` protects each user's stored IMAP credentials, and
`WEBMAIL_SSO_SECRET` secures the single-sign-on hand-off into the Tachyon
container. `MAIL_CREDENTIAL_KEY` is required as soon as the mailbox settings are
visible in the profile, even if you do not deploy the webmail container.

## SWAG Reverse Proxy Example

Create a SWAG config such as `/config/nginx/proxy-confs/chormanager.subdomain.conf`:

```nginx
server {
    listen 443 ssl;
    listen [::]:443 ssl;

    server_name choir.example.com;

    include /config/nginx/ssl.conf;

    client_max_body_size 100m;

    location / {
        include /config/nginx/proxy.conf;
        include /config/nginx/resolver.conf;
        set $upstream_app chormanager-web-prod;
        set $upstream_port 80;
        set $upstream_proto http;
        proxy_pass $upstream_proto://$upstream_app:$upstream_port;
    }
}
```

Adjust `server_name` to your real hostname and reload SWAG afterwards. If you set
a custom `STACK_ID`, use `chormanager-web-<STACK_ID>` as the `$upstream_app`.

## Duplicating the Stack on the Same Host

Deploy a second stack under a **different Portainer stack name**. Container names,
the `db_data`/`snappymail_data` volumes (`snappymail_data` is a legacy name,
kept deliberately — see "Migration von SnappyMail auf Tachyon" below) and the
`internal`/`egress` networks are project-prefixed, so they isolate
automatically. The only shared surface is the external `portainer_network`;
the `web` and `webmail` aliases on it are suffixed with `STACK_ID`. So for a
duplicate you only change `.env`:

- give it a unique `STACK_ID` (e.g. `prod2`) — this re-points both aliases,
- set a new `APP_URL` / hostname and fresh secrets,
- add a SWAG proxy-conf whose `$upstream_app` / `$upstream_sm` use the same
  `STACK_ID` suffix (`chormanager-web-prod2`, `chormanager-webmail-prod2`).

No compose edits are needed.

### Troubleshooting a duplicated stack

`app` restarting with `Access denied for user '<user>'@'<ip>'` while `db` reports
healthy: MySQL only evaluates `MYSQL_USER` / `MYSQL_PASSWORD` on the very first
start with an empty data directory. If the stack was deployed once before with
different credentials, the volume keeps the old password and later env changes
are ignored silently. Either fix the user in place:

```bash
docker exec -it <stack>-db-1 sh -c '
  mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "
    ALTER USER \"$MYSQL_USER\"@\"%\" IDENTIFIED BY \"$MYSQL_PASSWORD\";
    FLUSH PRIVILEGES;"'
```

or remove the stack's `db_data` volume and redeploy (destroys that stack's
database). Note that `$` in a password is interpolated by Portainer and Compose;
escape it as `$$` or avoid the character.

A failing `app` no longer takes the rest of the stack down: `web` resolves the
FastCGI upstream at request time, so it stays up and answers 502 until `app`
recovers.

The `web` service's own Nginx layer has a fixed `client_max_body_size 100m;` baked
into the image (`nginx.conf`). Keep the SWAG `client_max_body_size` at or below
that value — the effective upload limit is the smallest limit in the proxy chain.

## Webmail (Tachyon)

The mailbox feature lets each user open a webmail client (Tachyon) that logs
straight into their IMAP mailbox via a short-lived single-sign-on token.
Tachyon is the maintained fork of the discontinued SnappyMail.

> **Optional:** Das Webmail ist per `FEATURE_WEBMAIL` steuerbar (Default `false`).
> Bei `FEATURE_WEBMAIL=false` kann der `webmail`-Service samt
> `WEBMAIL_SSO_SECRET` komplett entfallen; Benutzer können stattdessen im
> Profil eine externe Webmail-URL hinterlegen, auf die das Mail-Badge verlinkt.

- The webmail image `ghcr.io/<owner>/chormanager-webmail:latest` is built
  automatically by the GitHub Actions workflow, alongside `app` and `web`. The
  `chormanager-sso` SSO plugin is baked into it (source: `dist/webmail/`), so
  no host-side bind-mounts are needed - it works from the Portainer web editor.
- Add the `webmail` service to the stack on the `proxy` network (it needs
  outbound access to reach IMAP/SMTP servers, so it must NOT sit on the
  internal-only network), plus the `snappymail_data` named volume (Legacy-Name,
  absichtlich beibehalten - siehe Migrationshinweis unten).
- Set `MAIL_CREDENTIAL_KEY`, `WEBMAIL_SSO_SECRET` and `APP_URL` (see the table
  above). `WEBMAIL_SSO_SECRET` is consumed by both `app` and `webmail`
  from the same variable, so the two sides always match.

Route `/webmail/` to Tachyon in your existing SWAG proxy config (same
`server_name` as the app, so the SSO stays same-origin), before the `location /`
block:

```nginx
    location /webmail/ {
        include /config/nginx/proxy.conf;
        include /config/nginx/resolver.conf;
        set $upstream_sm chormanager-webmail-prod;
        # SWAG proxies to a variable upstream (for its resolver). With a variable
        # upstream, proxy_pass does NOT strip the /webmail/ prefix via a trailing
        # slash the way a literal upstream would — it forwards /webmail/?/... to
        # Tachyon unchanged (and can even drop the query), so Tachyon replies
        # with its HTML shell and its JSON/AJAX calls fail with
        # "Invalid Content-Type 'text/html'". Strip the prefix explicitly instead:
        rewrite ^/webmail/(.*) /$1 break;
        proxy_pass http://$upstream_sm:8888;
    }

    location /tachyon/ {
        include /config/nginx/proxy.conf;
        include /config/nginx/resolver.conf;
        set $upstream_sm chormanager-webmail-prod;
        # No URI part on proxy_pass, so the original /tachyon/... asset path is
        # forwarded unchanged (again, don't rely on a trailing slash with a
        # variable upstream).
        proxy_pass http://$upstream_sm:8888;
    }
```

`/webmail/` serves the Tachyon shell (the `/webmail/` prefix stripped by the
`rewrite`); `/tachyon/` passes its version-pinned static assets straight
through. The admin password is auto-generated on first boot inside the volume;
retrieve it if needed with:

```bash
docker compose -f docker-compose.prod.yml exec webmail \
  cat /var/lib/tachyon/_data_/_default_/admin_password.txt
```

### Migration von SnappyMail auf Tachyon

Diese Schritte sind **nicht** durch das Deployment abgedeckt und müssen beim
Umstieg einmalig von Hand erledigt werden. Die Reihenfolge ist bewusst so
gewählt, dass die Anwendung dabei nie ungeplant komplett offline geht.

1. **Datensicherung (empfohlen):** Der erste Start von Tachyon gegen ein von
   SnappyMail 2.38.2 beschriebenes Volume ist der einzige an dieser Migration
   schwer umkehrbare Schritt und wurde lokal nur gegen ein frisches, leeres
   Volume verifiziert. Vor dem Deploy sichern:

   ```bash
   docker run --rm -v <stack>_snappymail_data:/data -v "$PWD":/b alpine tar czf /b/webmail-vol.tgz -C /data .
   ```

   `<stack>` ist dabei der tatsächliche Portainer-Stackname. Das Volume selbst
   wird danach unverändert weiterverwendet (siehe Schritt 5) — es ist weiterhin
   kein Datenexport und keine Volume-Migration nötig, die Sicherung ist nur ein
   Rücksprungpunkt für den Fall, dass Tachyon die bestehenden Daten nicht sauber
   übernimmt.
2. **GHCR-Paket-Sichtbarkeit:** `chormanager-webmail` ist ein neues GHCR-Paket.
   Neue GHCR-Pakete sind standardmäßig privat, daher schlägt der erste Pull auf
   dem Produktionshost mit `denied` fehl. Die Sichtbarkeit muss deshalb einmalig
   genauso gesetzt werden wie zuvor beim Paket `chormanager-snappymail` — ein
   erneuter Pull-Versuch behebt das nicht. Nach dem ersten erfolgreichen
   Workflow-Lauf auf GitHub: Profil bzw. Organisation → **Packages** →
   `chormanager-webmail` → **Package settings** → **Change visibility** → auf
   denselben Wert setzen wie beim alten Paket. Alternativ per CLI:

   ```bash
   gh api -X PATCH /user/packages/container/chormanager-webmail \
     -f visibility=public
   ```

   Danach auf dem Host verifizieren, dass der Pull durchgeht — noch bevor der
   Stack aktualisiert wird:

   ```bash
   docker pull ghcr.io/<owner>/chormanager-webmail:latest
   ```

3. **Portainer-Env:** `WEBMAIL_SSO_SECRET` mit dem bisherigen Wert von
   `SNAPPYMAIL_SSO_SECRET` anlegen — die `SNAPPYMAIL_*`-Variablen dabei
   **noch nicht entfernen**. Portainer speichert Stack-Env-Änderungen, indem es
   einen Redeploy mit dem aktuell hinterlegten Compose-File auslöst, und dieses
   alte Compose-File verlangt `SNAPPYMAIL_SSO_SECRET` weiterhin zwingend über
   `:?set in Portainer` — sowohl für `app` als auch für `webmail`. Wird die
   Variable schon jetzt gelöscht, bricht genau dieser Redeploy ab und reißt die
   gesamte Anwendung mit, nicht nur das Webmail. Der Wert muss auf App- und
   Webmail-Seite identisch bleiben. Wer stattdessen über `--env-file` bzw. die
   `dist/.env`-Datei deployt (siehe "Portainer Deployment" oben), nimmt dieselbe
   Umbenennung dort in der `.env`-Datei vor.
4. **SWAG-Config:** `location /snappymail/` in `location /tachyon/` umbenennen
   und in **beiden** Location-Blöcken den Upstream von
   `chormanager-snappymail-prod` auf `chormanager-webmail-prod` umstellen. Das
   kann vor oder direkt nach dem nächsten Schritt passieren: vorher zeigt
   `/webmail/` kurz auf ein noch nicht existierendes Ziel, direkt danach fehlen
   bis zur Anpassung CSS/JS — in beiden Fällen ist die Lücke kurz und bleibt auf
   das Webmail beschränkt.
5. **Stack neu deployen** mit dem neuen `docker-compose.prod.yml`. Aktiviere
   dabei in Portainer die Option **„Prune services“** (oder entferne den alten
   `snappymail`-Container danach manuell) — Portainer entfernt Services, die aus
   dem Compose-File verschwunden sind, sonst nicht automatisch. Der alte
   Container läuft mit `restart: unless-stopped` einfach weiter, behält seinen
   Netzwerk-Alias und mountet über `/var/lib/snappymail` weiterhin dasselbe
   Volume wie das neue `webmail` unter `/var/lib/tachyon`. Zwei
   Mailserver-Hauptversionen, die gleichzeitig in dasselbe
   `_data_/_default_/`-Verzeichnis schreiben, riskieren eine korrupte
   Konfiguration. Das Volume selbst wird unverändert weiterverwendet, nur unter
   dem neuen Mountpfad `/var/lib/tachyon` — es ist kein Datenexport und keine
   Volume-Migration nötig. Admin-Passwort, Domain-Konfigurationen und
   Benutzereinstellungen bleiben erhalten.
6. **Verifizieren:** `/webmail/` öffnet die Tachyon-Oberfläche, der SSO-Login
   aus dem Profil funktioniert, und `docker compose -f docker-compose.prod.yml
   ps` zeigt keinen `snappymail`-Container mehr.
7. **Aufräumen:** Erst jetzt die nicht mehr benötigten `SNAPPYMAIL_*`-Variablen
   (`SNAPPYMAIL_SSO_SECRET`, `SNAPPYMAIL_UPLOAD_MAX_SIZE`,
   `SNAPPYMAIL_MEMORY_LIMIT`) aus der Portainer-Stack-Env bzw. der `.env`-Datei
   entfernen.
8. **Grafana:** Das Dashboard `dist/grafana/chormanager-logs.json` erneut
   importieren. Ohne den Re-Import bleibt der alte Service-Filter des
   Rohlog-Panels aktiv und die Logzeilen des neuen `webmail`-Containers
   verschwinden dort stillschweigend.

## Operational Notes

- The stack copies the image contents into a named volume before startup so `app` and `web` serve the exact same code.
- The copy step clears the target volume first. That avoids stale files during image updates, which is important for Portainer-based redeployments.
- Database migrations run automatically when `app` starts.
- The internal web service exposes `/healthz`, served by Nginx itself and used for the `web` container health check. The application's own `/health` route is served by PHP and therefore also reports on `app`.

## Maintenance Mode

The `web` container keeps serving while `app` is being replaced, so the maintenance page lives in Nginx, not in the application. There are two layers.

### Automatic, during every update

No action required. While `app` is gone - boot, database wait and Phinx migrations all happen before php-fpm accepts connections - Nginx answers `502`/`504` with a self-contained maintenance page baked into the web image. The status code is preserved, so search engines never index it as content and the response is not cached.

This covers the entire window of a normal image update: pull the new images in Portainer and redeploy, nothing else to do.

### Manual flag, for planned work

For a longer window - database restore, manual repairs, anything not covered by a plain redeploy - set the flag before you start. `maintenance_data` is a named volume mounted at `/maintenance` in the `web` container, so the flag survives recreates:

```bash
docker exec <web-container> touch /maintenance/on   # maintenance page for everyone
docker exec <web-container> rm -f  /maintenance/on  # back to normal
```

Every request then gets `503` plus the maintenance page. `/healthz` stays exempt, so the container does not turn unhealthy while the flag is set.

In Portainer this works without a shell on the host: *Containers → chormanager-web → Console → Connect*, then run the same command.

### Smoke-testing while the flag is set

Create a token file and send its name back as a cookie. The token exists only inside the volume, never in the repository or in an environment variable:

```bash
docker exec <web-container> sh -c 'touch /maintenance/bypass-$(head -c16 /dev/urandom | od -An -tx1 | tr -d " \n")'
docker exec <web-container> ls /maintenance
```

Set the cookie `cm_maint=<token>` in your browser for the site's domain and you reach the application normally while everyone else sees the maintenance page. Remove the token file afterwards:

```bash
docker exec <web-container> rm -f /maintenance/bypass-<token>
```

### Caveat

A failed migration leaves `app` restarting and every visitor on the maintenance page indefinitely, with no other visible symptom - the page is friendly either way. That blind spot is covered by the alert rules below; without them, check `logs -f app` after every update that ships a migration.

## Alerting

### Boot events

The entrypoint writes its lifecycle into the same JSON log stream as the application, so Loki can be queried for the state of a start:

| Event                      | Level    | Meaning                                                  |
|----------------------------|----------|----------------------------------------------------------|
| `app.boot.started`         | INFO     | Container start begun, waiting for the database.          |
| `app.boot.db_wait_timeout` | CRITICAL | Database not reachable in time, start aborted.            |
| `app.boot.migration_failed`| CRITICAL | Phinx migration failed, start aborted. Carries `exit_code` and `detail`.|
| `app.boot.completed`       | INFO     | php-fpm accepts requests.                                 |

These events ignore `APP_LOG_LEVEL` on purpose: they carry the alerting, and a restrictive log level would otherwise switch off start monitoring unnoticed.

### Rules

`grafana/chormanager-alerts.yaml` provisions four rules into the Grafana instance that also holds the dashboard:

| Rule                                          | Fires when                                                                     |
|-----------------------------------------------|--------------------------------------------------------------------------------|
| `Chormanager Chorkuma Errors`                 | Any log line of level ERROR and above within 5 min. Existing rule, taken over unchanged. |
| `ChorManager App startet wiederholt neu`      | 3+ `app.boot.started` within 15 min - crash loop, whatever the cause.           |
| `ChorManager App-Start abgebrochen`           | Any `app.boot.migration_failed` or `app.boot.db_wait_timeout` within 10 min.    |
| `ChorManager Anwendung dauerhaft nicht erreichbar` | Nginx logs upstream failures continuously for 10 min.                      |

The two boot rules read the events above. The last one reads the `web` error log instead and is the net for the case where `app` dies so early that it ships nothing at all - a broken image, a missing environment variable. Its 5-minute window plus `for: 10m` keeps an ordinary update quiet: those errors stop as soon as the new app is up.

All rules are pinned to `stack="chorkuma"`, matching the existing error rule. A duplicated test stack therefore stays quiet; to watch one too, copy the rules with a different `stack` value and a different `uid`.

Install:

1. Mount the file into `/etc/grafana/provisioning/alerting/` of the Grafana container and restart it. Data source UID, folder `Chorkuma` and contact point are already set for the existing instance.
2. Check *Alerting → Alert rules*; all four must show up, marked as provisioned.

A data source recreated from scratch gets a new UID, which then has to be updated in the file.

**Provisioned rules belong to the file.** They are read-only in the UI, changes go through the file plus a restart, and deleting the file deletes the rules from Grafana. `Chormanager Chorkuma Errors` used to be maintained in the UI; it keeps its UID and is adopted on the first provisioning run instead of being duplicated.

All rules notify through the contact point `Chomano Kontakt` and additionally carry `severity: critical` and `app: chormanager` labels. The file deliberately ships no notification policy of its own, because a provisioned policy replaces the entire tree of the instance.

### Not covered

A maintenance flag left switched on. `web` runs with `access_log off;`, so a fully working stack behind the flag produces no log line to alert on. Remove the flag as the last step of planned work.

## Logs and Health

```bash
docker compose -f docker-compose.prod.yml ps
docker compose -f docker-compose.prod.yml logs -f web
docker compose -f docker-compose.prod.yml logs -f app
docker compose -f docker-compose.prod.yml logs -f db
```

### Central log shipping (Grafana Alloy)

A Grafana Alloy instance running in the Loki stack discovers containers
host-wide through the Docker socket and ships their logs to Loki. This stack does
**not** run its own Alloy: Docker discovery is host-wide, so a second instance
would see the same containers and write every line twice.

Each service opts in through Docker labels:

| Label          | Value                 | Purpose                                            |
|----------------|-----------------------|----------------------------------------------------|
| `logs.job`     | `chormanager`         | Opt-in switch. Without it, Alloy skips the rules.   |
| `logs.stack`   | `${STACK_ID:-prod}`   | Separates duplicated stacks (prod vs. test).        |
| `logs.service` | `app` \| `web` \| `db` \| `webmail` | Stable across stacks, unlike the container name. |
| `logs.format`  | `monolog` \| `raw`    | Selects the parsing stage. Only `app` writes JSON.  |

`logs.service` is deliberately not the container name: that name is unique per
stack (`chormanager-prod-app-1`) and therefore useless for comparing prod against
test.

Query the result in Grafana with `{job="chormanager"}`, narrow it down with
`{job="chormanager", service="app", level="ERROR"}`. The log line stays full JSON,
so the Monolog context remains reachable via `| json | event="..."`.

**The logging driver of every service must stay `json-file`.** Alloy reads the
logs through the Docker API; any other driver makes these containers invisible to
it and the stack silently disappears from Loki.

Request logging is switched off on both request-handling services, because the
reverse proxy already logs every request with the real client IP:

- `web` sets `access_log off;` in `nginx.conf`, so only its error log is shipped.
- `app` sets `access.log = /dev/null` in `php-fpm.d/zz-access-log.conf`, which
  overrides the base image's `docker.conf`. Without it, the FastCGI access log
  would write a plain-text line per request into the same stream as the Monolog
  JSON.

The dashboard's Nginx panels read that reverse proxy log from the stream
`service_name="letsencrypt"`. They expect one JSON object per line with the fields
`host`, `status`, `uri`, `request_time` and `upstream_response_time`. The two public
hostnames are part of each query, so a new hostname has to be added there, and
requests from Uptime-Kuma are excluded because a monitor would otherwise dominate
the percentiles on a low-traffic instance.

### Usage statistics (page views, kept 25 months)

`app` writes one line `event: "page_view"` per HTML page a member navigates to:
GET, status 2xx, `text/html`, not fetched by a script (`Sec-Fetch-Dest` other than
`document` or `X-Requested-With: XMLHttpRequest` do not count; `empty` does count when
`Accept` names `text/html`, because that is a navigation the service worker passed on).
Form posts, redirects, JSON, downloads and error pages are not page views. Neither are requests
from scripts, monitors and bots: a missing User-Agent, or one containing `curl/`,
`wget/`, `Uptime-Kuma`, `HeadlessChrome`, `python-`, `Go-http-client`, `okhttp`,
`libwww`, `crawl`, `spider` or `bot` followed by `/`, `;` or `)`. The User-Agent is
only checked, never logged.

```json
{"message":"Seitenaufruf","context":{"event":"page_view","route":"/events/{id}","duration_ms":84,"visitor":"3f9a0c1d2b4e5a67"},"level_name":"INFO","channel":"chormanager","extra":{"service":"chormanager","env":"production"}}
```

These lines are kept 25 months instead of 14 days, so they carry less than every
other line on purpose:

- `route` is the route pattern, never the real path - no record IDs.
- `duration_ms` runs from PHP-FPM accepting the request (`REQUEST_TIME_FLOAT`)
  until the controller has returned: session start, CSRF check and controller
  are in, the transfer to the browser and the deferred mail queue are not.
- `visitor` is `HMAC(PAGE_VIEW_SECRET, month|user_id)`, cut to 16 hex characters.
  It stays the same for a person within a calendar month and changes with the
  next one: daily and monthly active members can be counted, a single member
  cannot be followed across months. Without `PAGE_VIEW_SECRET` the field is left
  out and only page views are counted. Anonymous requests have no `visitor`.
- The line is written by a logger of its own without the request context, so
  `ip`, `path`, `user_id` and `request_id` are absent. It always logs at INFO,
  independent of the runtime log level in the settings.

Mention the statistics in the privacy notice of the installation (purpose: usage
statistics; data: pseudonymous monthly ID and page pattern; retention: 25 months).

**Setup on the host** - three steps, once:

1. **Secret:** set `PAGE_VIEW_SECRET` in the stack env (`openssl rand -base64 32`)
   and redeploy. Changing it later only starts new IDs, nothing breaks.
2. **Alloy:** give the page view lines a label of their own, so Loki can keep that
   stream longer. In the `loki.process` block that handles `job="chormanager"`,
   add before the final `forward_to`:

   ```alloy
   stage.match {
     selector = "{job=\"chormanager\", service=\"app\"} |= \"\\\"event\\\":\\\"page_view\\\"\""
     stage.static_labels {
       values = { retention = "long" }
     }
   }
   ```

   The label is a fixed value, not the event name: one extra stream per stack,
   no label cardinality growth.
3. **Loki:** keep that stream 25 months, everything else as before, and allow
   queries over that range:

   ```yaml
   compactor:
     retention_enabled: true          # already needed for the existing 336h
     delete_request_store: filesystem
   limits_config:
     retention_period: 336h           # unchanged for all other streams
     retention_stream:
       - selector: '{retention="long"}'
         priority: 1
         period: 18288h               # 762 days = 25 months
     max_query_length: 18288h         # default ~30 days would cut off year views
   ```

   Restart Loki and Alloy. Lines from before the change keep the 14 days; the
   statistics start with the first labelled line.

Check it in Grafana Explore with `{job="chormanager", retention="long"}` after
opening a page. Then import `dist/grafana/chormanager-usage.json`: page views,
active members per day, members in the chosen period, pages by views and by
members, the slowest pages (median and p95 per route) and p95 per day. The
daily panels count in UTC days, so a bar covers 01:00 to 01:00 Vienna time
(02:00 in summer); Loki offers no shift that follows daylight saving time. "Aktive Personen" is exact for periods within one calendar month
("Dieser Monat", "Letzter Monat"); across months the same member counts once per
month.

## Backup

### Where in-app backups live

Backups created in the application are stored in the `backup_data` volume,
mounted at `BACKUP_DIR` (default `/var/backups/chormanager`) on the `app`
service. The volume is what makes them survive image updates and stack
recreations — a backup directory in the container's writable layer is discarded
on every recreate, and the application would silently start over with an empty
list. The entrypoint runs `mkdir -p` plus `chown -R www-data:www-data` on that
path at every start, so a freshly created (root-owned) volume needs no manual
preparation.

The console commands that write into `BACKUP_DIR` or the file storage
(`bin/create_backup.php`, `bin/import_backup.php`, `bin/dev_seed.php` on a demo
instance) switch to `www-data` on their own when started as root, e.g. via a plain
`docker exec`. Anything they write therefore stays readable for the application. A package handed to `bin/import_backup.php` must be readable by
`www-data`. If the storage page reports "Permission denied" for a path below
`BACKUP_DIR`, files from an older root run are still there; restarting `app`
fixes the ownership of `BACKUP_DIR` and `FILES_STORAGE_PATH`, as does a manual
`chown -R www-data:www-data` on both paths.

Upgrading a stack that predates the volume: the existing backups are inside the
old container and are lost on redeploy. Download the ones you want to keep
**before** applying the new compose file.

### Copying backups off the host

The volume can be synced as is, e.g. with `rclone copy` from
`/var/lib/docker/volumes/<stack>_backup_data/_data/`. A dump is written as
`<id>.sql.gz.partial` and only renamed to `<id>.sql.gz` once it is complete, so a
sync that runs during a backup never picks up a half-written dump under its final
name. Exclude the in-progress files with `--exclude "*.partial"`; otherwise
`rclone copy` would leave them behind on the target.

### Restoring a downloaded backup

The download only yields the `.sql.gz` dump, not its `.json` metadata sidecar,
which the application needs to list and verify the backup. To make a downloaded
dump restorable again, put both files back into `BACKUP_DIR` under their
original names and recreate the sidecar if you no longer have it:

```bash
docker cp backup_manual_<timestamp>_<hash>.sql.gz <stack>-app-1:/var/backups/chormanager/
docker cp backup_manual_<timestamp>_<hash>.json   <stack>-app-1:/var/backups/chormanager/
docker exec <stack>-app-1 chown www-data:www-data /var/backups/chormanager/backup_manual_<timestamp>_<hash>.*
```

The `sha256` in the sidecar must match the dump (`sha256sum`), otherwise the
restore aborts with an integrity error. Stored IMAP passwords only decrypt if
`MAIL_CREDENTIAL_KEY` still matches the `mail_key_id` recorded in the sidecar;
see the key rotation section in the main `README.md`.

### Attachments on disk

Attachments (song sheets and audio, receipts, task and sponsoring files,
newsletter attachments) are stored in the file storage at `FILES_STORAGE_PATH`,
i.e. in the `file_data` volume, next to the files of the file management
module. The database only holds their metadata. Backups put them into the
shared pool `files/` beside the dumps, where every file is kept once no matter
how many backups reference it; the dumps themselves stay small.

#### Switching an existing installation

Older installations kept attachments as BLOBs in the database. Switching takes
three steps; plan the disk space first.

**Disk space.** With `A` = size of all attachments (the storage page shows it
under "Datenbank > Anhänge") and `D` = size of one dump, the switch needs at
its peak roughly:

- `D` for the manual backup before the deploy (backup volume),
- `A` for the schema migration, which rebuilds the `attachments` table once
  (database volume; the table is locked for the duration - with a few hundred
  megabytes typically well under a minute),
- `A` for the moved files (`file_data`); the space inside the database is only
  freed by `OPTIMIZE TABLE attachments` afterwards,
- `A` for the backup pool `files/` with the next backup.

On a single disk that is about `3 × A + D` free space. If space is tight,
delete an old automatic backup first. Check with:

```bash
df -h /var/lib/docker/volumes
```

**1. Before the deploy:** take a backup. It is the only way back (see below).

```bash
docker exec <stack>-app-1 php bin/create_backup.php --type=manual
```

**2. Deploy** the new image; the migration runs on start.

**3. After the deploy:** move the existing attachments and shrink the table.

```bash
docker exec <stack>-app-1 php bin/move_attachments_to_disk.php --dry-run
docker exec <stack>-app-1 php bin/move_attachments_to_disk.php
docker exec -i <stack>-db-1 sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' <<'SQL'
OPTIMIZE TABLE attachments;
SQL
```

The single quotes around the `mysql` call matter: the password and database
name come from the environment of the database container, not from the host
shell.

The command checks length and checksum of every file it writes, can be
interrupted and re-run at any time, and refuses to start while a backup or
restore holds the backup lock. Until a row is moved it keeps being served from
the database. The next backup is smaller right away; the table itself only
shrinks on disk after `OPTIMIZE TABLE attachments`.

**If it reports `fehlgeschlagen: N`** (exit code 1): those attachments stay in
the database untouched and keep being served from there - nothing is lost.
The log lines `attachment.move.failed` name each attachment id and the reason:
`temp_write` (disk full: free space, run again), `checksum_mismatch` (storage
returned something else than written: check the `file_data` volume, run
again), `length_mismatch` (the recorded size does not match the BLOB: the row
itself is inconsistent and stays in the database; fix or re-upload that
attachment). Rows deleted during the run are reported as skipped, not failed.

**If the command was killed midway**, the file of the attachment in progress
may be left on disk without a row. It is harmless; remove such leftovers with:

```bash
docker exec <stack>-app-1 php bin/purge_file_trash.php --orphans --dry-run
docker exec <stack>-app-1 php bin/purge_file_trash.php --orphans
```

This works whether or not the file management module is enabled.

Restoring a dump from before the switch brings the BLOB rows back. They are
served as they are; run `bin/move_attachments_to_disk.php` again to move them.

**Do not roll back to an image from before the switch.** It only reads the BLOB
column and would deliver every attachment uploaded since the deploy as an empty
file. Going back is only possible together with restoring the backup from
step 1 - a backup taken after the deploy does not help: its attachments are on
disk, where the old image does not look.

### Manual dump / restore

A plain `mysqldump` holds the database only. Attachments and the files of the
file management module live in the `file_data` volume (`FILES_STORAGE_PATH`)
and are **not** part of it - back that volume up as well, or use the in-app
backup, which includes both.

```bash
docker compose -f docker-compose.prod.yml exec db \
  mysqldump -u root -p"$MYSQL_ROOT_PASSWORD" --single-transaction --set-gtid-purged=OFF \
  "$DB_DATABASE" > backup.sql
```

MySQL 9.7 runs with `gtid_mode=ON` by default. Without `--set-gtid-purged=OFF` the
dump carries `SET @@GLOBAL.GTID_PURGED`, which a running server refuses on restore.

Restore:

```bash
docker compose -f docker-compose.prod.yml exec -T db \
  mysql -u root -p"$MYSQL_ROOT_PASSWORD" "$DB_DATABASE" < backup.sql
```

### In-app backup and the auth plugin

The in-app backup feature shells out to `mysqldump` from the `app` image. That
image is Alpine-based, whose `mysql-client` is really the MariaDB client. MySQL
9.7 only offers `caching_sha2_password`; the client plugin for it comes from
`mariadb-connector-c`, which the `app` image installs. Without it, backups fail
with `error 1045 ... Plugin caching_sha2_password could not be loaded`.

A full `caching_sha2_password` login needs a secure connection. Over TCP that
means TLS, and the MariaDB client rejects MySQL's self-signed certificate
(`error 2026 ... self-signed certificate in certificate chain`). The app
therefore talks to MySQL through its Unix socket: `db` and `app` share the
`db_socket` volume at `/var/run/mysqld`, and `DB_SOCKET` points the app,
Phinx and the backup at `mysqld.sock`. A socket connection counts as secure and
needs no certificate. Keep both mounts and `DB_SOCKET` together - without them
the app falls back to TCP and backups fail with error 2026.

### Updating the database image

The `db` service carries the label `com.centurylinklabs.watchtower.enable: "false"`.
If the host runs Watchtower, it keeps updating `app` and `web` (stateless, a
recreate costs a few seconds) but leaves the database alone. A new MySQL image,
even a patch release of the same tag, may convert the data directory on its first
start, and the only way back is a backup. Watchtower also restarts every container
that depends on the one it updates, so an unattended database update takes the
whole stack down: on 2026-12-03 that cost the live instance about three minutes at
02:15, with no backup taken beforehand.

The label only takes effect once the stack is redeployed with the current compose
file. Check it on the host:

```bash
docker inspect -f '{{ index .Config.Labels "com.centurylinklabs.watchtower.enable" }}' <stack>-db-1
```

It must print `false`. Watchtower started with `--label-enable` updates only
containers labelled `true`; there the label changes nothing.

To update the database deliberately, in a quiet hour:

1. Back up: `docker exec <stack>-app-1 php bin/create_backup.php --type=manual`.
2. In Portainer, open the stack and redeploy it with "Re-pull image" enabled.
3. Watch `docker logs -f <stack>-db-1` until MySQL reports it is ready for
   connections and the healthcheck turns healthy; `app` waits for that.
4. Load the app and run an in-app backup - that proves the socket and the
   credentials still work.

A major version (for example 9.7 to 10.x) is never just a re-pull: change the tag
in the compose file and read that release's upgrade notes first, as in the section
below.

### Upgrading from MySQL 8.4 to 9.7

MySQL 9 removed `mysql_native_password`. Earlier versions of this compose file
forced every account onto it, so on an existing `db_data` volume the app user and
`root` usually still use it - and **cannot log in at all** once 9.7 starts. The
first 9.7 start also upgrades the data directory; there is no way back to 8.4
other than restoring a backup. Do the steps in this order:

1. **Back up**, still on the old stack: an in-app backup and a manual dump (see
   above), and copy both off the host.
2. **Stop the `app` container.** From the next step on its accounts change; the
   upgrade is a maintenance window.
3. **Find accounts on the removed plugin**:

   ```bash
   docker exec -it <stack>-db-1 sh -c '
     mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "
       SELECT user, host, plugin FROM mysql.user WHERE plugin = \"mysql_native_password\";"'
   ```

4. **Move each listed account to `caching_sha2_password`**, typically the app
   user and both `root` accounts:

   ```bash
   docker exec -it <stack>-db-1 sh -c '
     mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "
       ALTER USER \"$MYSQL_USER\"@\"%\" IDENTIFIED WITH caching_sha2_password BY \"$MYSQL_PASSWORD\";
       ALTER USER \"root\"@\"%\" IDENTIFIED WITH caching_sha2_password BY \"$MYSQL_ROOT_PASSWORD\";
       ALTER USER \"root\"@\"localhost\" IDENTIFIED WITH caching_sha2_password BY \"$MYSQL_ROOT_PASSWORD\";"'
   ```

   Repeat step 3 - it must return no rows.
5. **Switch to the new compose file** and redeploy the whole stack: `mysql:9.7`
   without the native-password flags, the shared `db_socket` volume and
   `DB_SOCKET`, and the current `app` image. Watch the `db` log until the
   upgrade finishes and the healthcheck turns healthy; `app` waits for that.
6. **Verify**: `SELECT VERSION();` reports `9.7.x`, the app loads, and an in-app
   backup succeeds - that one proves the socket and the client plugin.

An account missed in step 4 fails on 9.7 with `ERROR 1524 ... Plugin
'mysql_native_password' is not loaded`. As long as `root` still logs in, run the
`ALTER USER` from step 4 for it as `root`. If `root` itself was missed, start
`db` once with `--skip-grant-tables` added to `command`, run
`mysql -uroot -e "FLUSH PRIVILEGES; ALTER USER ..."` inside the container (no
password needed in that mode), then remove the flag and redeploy.

## Security Notes

- Keep all secrets in Portainer stack variables or an external secret store, never in Git.
- Do not publish MySQL or the internal web container directly to the host.
- Terminate TLS in SWAG and serve the app only through HTTPS.
- Update image tags deliberately instead of relying on long-unpatched `latest` deployments.
