#!/bin/bash
#
# SessionStart-Hook für Claude Code im Web.
#
# Der Container ist flüchtig: Das Repo wird bei jedem Sitzungsstart frisch
# geklont, installierte Pakete aus früheren Sitzungen sind weg. Ohne diesen Hook
# fehlt vor allem die Datenbank - PHPUnit-Feature-Tests und `phinx migrate`
# laufen dann nicht, und der Agent kann seine eigenen Änderungen nicht prüfen.
#
# Das Skript ist idempotent: Was schon da ist, wird übersprungen.
set -euo pipefail

# Lokale Entwicklung (DDEV) bringt Datenbank und Abhängigkeiten selbst mit.
if [ "${CLAUDE_CODE_REMOTE:-}" != "true" ]; then
    exit 0
fi

PROJECT_DIR="${CLAUDE_PROJECT_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"
cd "$PROJECT_DIR"

DB_NAME="db"
DB_USER="db"
DB_PASS="db"
DB_HOST="127.0.0.1"
DB_PORT="3306"
# Wie in Produktion läuft die Anwendung über den Socket, nicht über TCP.
DB_SOCKET="/var/run/mysqld/mysqld.sock"

# PHP-Erweiterungen, die das Projekt braucht: pdo_mysql für Eloquent und Phinx,
# sqlite3 für die Tests mit In-Memory-Datenbank, der Rest für PDF, Mail und Twig.
# sodium ist in die sury-Binary eingebaut und braucht kein eigenes Paket.
# Die Auswahl folgt dem Dockerfile der Produktion.
PHP_REQUIRED_SUFFIXES=(bcmath cli common curl gd mbstring mysql sqlite3 xml zip)

# Hat das Cloud-Image, das Produktions-Image aber nicht. Bliebe es an, liefe Code
# damit hier grün und bräche in Produktion ab.
PHP_EXTENSIONS_NOT_IN_PRODUCTION=(intl)

# Angenehm, aber nicht notwendig - und nicht in jeder Version einzeln paketiert:
# php8.4-opcache gibt es, php8.5-opcache nicht (dort steckt OPcache schon drin).
# Deshalb werden diese übersprungen, wenn die Zielversion sie nicht kennt.
PHP_OPTIONAL_SUFFIXES=(opcache readline)

# Die Quelle, aus der PHP in der verlangten Version kommt. Im Image ist sie nicht
# eingetragen - ensure_php_package_source() trägt sie nach.
PHP_PACKAGE_SOURCE_HOST="ppa.launchpadcontent.net"
PHP_PACKAGE_SOURCE="https://${PHP_PACKAGE_SOURCE_HOST}/ondrej/php/ubuntu/dists/noble/InRelease"
PHP_PACKAGE_REPOSITORY="https://${PHP_PACKAGE_SOURCE_HOST}/ondrej/php/ubuntu"
PHP_PACKAGE_SUITE="noble"
PHP_PACKAGE_SOURCE_LIST="/etc/apt/sources.list.d/ondrej-php.list"
PHP_PACKAGE_KEYRING="/etc/apt/keyrings/ondrej-php.asc"

# Der Signierschlüssel kommt vom Keyserver, nicht von launchpad.net: Dessen API
# ist aus der Remote-Umgebung mit 403 gesperrt, keyserver.ubuntu.com antwortet.
PHP_PACKAGE_KEY_HOST="keyserver.ubuntu.com"
PHP_PACKAGE_KEY_URL="https://${PHP_PACKAGE_KEY_HOST}/pks/lookup?op=get&search="
PHP_PACKAGE_KEY_FINGERPRINT="14AA40EC0831756756D7F66C4F4EA0AAE5267A6C"

APT_UPDATED=0
LOG_DIR="/var/log"

log() { printf '[session-start] %s\n' "$1"; }

ensure_apt_updated() {
    if [ "$APT_UPDATED" -eq 0 ]; then
        # Der Paketindex im Image ist älter als die Spiegel; ohne update schlagen
        # die Downloads mit 404 fehl.
        apt-get update -qq || true
        APT_UPDATED=1
    fi
}

# Erste unkommentierte Zuweisung eines Schlüssels aus .env, ohne Anführungszeichen.
# Leer, wenn die Datei fehlt oder der Schlüssel nicht gesetzt ist - der Aufrufer
# setzt dann seinen Vorgabewert ein.
env_value() {
    [ -f .env ] || return 0

    sed -n "s/^$1=//p" .env \
        | head -n1 \
        | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'\$//"
}

# Legt ein Verzeichnis an und übergibt es dem Benutzer von PHP-FPM. Rekursiv, weil
# ältere Läufe als root schon Dateien darin hinterlassen haben können; 750 wie in
# entrypoint.sh.
claim_for_web_user() {
    mkdir -p "$1"
    chown -R www-data:www-data "$1"
    chmod 750 "$1"
}

# "8.5" >= "8.4"? Nutzt sort -V, damit 8.10 nicht kleiner als 8.9 wirkt.
version_at_least() {
    [ "$(printf '%s\n%s\n' "$2" "$1" | sort -V | head -n1)" = "$2" ]
}

# ------------------------------------------------------------------ MySQL ----
# Die Datenbank ist der Dienst `db` aus dist/docker-compose.prod.yml: dasselbe
# Image, dieselben Startparameter. Bis 2026-12 lief hier MariaDB aus den
# Ubuntu-Paketen - "Tests grün" hieß damit nicht "grün auf MySQL", und eine
# Migration, die auf MariaDB lief, brach in Produktion ab.
#
# Deshalb gibt es auch keinen Rückfall auf ein anderes Datenbanksystem: Ist das
# Image nicht zu holen, scheitert der Hook laut, statt still gegen das falsche
# System zu prüfen.
DB_COMPOSE_ENV="$LOG_DIR/chormanager-db-compose.env"
DB_LOG="$LOG_DIR/mysql-session-start.log"

db_compose() {
    docker compose --project-name chormanager-cloud --env-file "$DB_COMPOSE_ENV" \
        --file dist/docker-compose.prod.yml \
        --file .claude/hooks/cloud-database.compose.yml "$@"
}

ensure_docker_running() {
    docker info >/dev/null 2>&1 && return 0

    log "Docker starten"
    # Ein eingefrorener Container bringt die PID-Datei mit, den Prozess nicht. Trägt
    # inzwischen ein anderer diese Nummer, verweigert dockerd den Start.
    pgrep -x dockerd >/dev/null 2>&1 || rm -f /var/run/docker.pid
    nohup dockerd >"$LOG_DIR/dockerd-session-start.log" 2>&1 &
    for _ in $(seq 1 30); do
        docker info >/dev/null 2>&1 && return 0
        sleep 1
    done
    return 1
}

# Docker Hub begrenzt anonyme Abrufe je IP, und die teilen sich viele Sitzungen.
# Amazon spiegelt die offiziellen Images unter demselben Namen und Tag.
ensure_database_image() {
    local image="$1"
    docker image inspect "$image" >/dev/null 2>&1 && return 0

    log "$image holen"
    docker pull --quiet "$image" >>"$DB_LOG" 2>&1 && return 0

    log "Docker Hub liefert nicht, versuche den Spiegel"
    docker pull --quiet "public.ecr.aws/docker/library/$image" >>"$DB_LOG" 2>&1 \
        && docker tag "public.ecr.aws/docker/library/$image" "$image"
}

# Über TCP und mit dem Anwendungsbenutzer: Beim ersten Start läuft im Image erst
# ein vorläufiger Server ohne Netz, der auf dem Socket schon antwortet.
database_answers() {
    php -r '
        try {
            new PDO("mysql:host=$argv[1];port=$argv[2];dbname=$argv[3]", $argv[4], $argv[5]);
        } catch (Throwable) {
            exit(1);
        }
    ' "$DB_HOST" "$DB_PORT" "$DB_NAME" "$DB_USER" "$DB_PASS" 2>/dev/null
}

start_database() {
    # Compose verlangt jede Pflichtvariable der Datei, auch die der anderen
    # Dienste. Sie werden ausgelesen statt aufgezählt, damit eine neue den Hook
    # nicht bricht. Gestartet wird nur `db`.
    {
        grep -oE '\$\{[A-Z_]+:\?' dist/docker-compose.prod.yml | sed -E 's/^\$\{([A-Z_]+):\?$/\1=unused/' | sort -u \
            | grep -vE '^(DB_DATABASE|DB_USERNAME|DB_PASSWORD|MYSQL_ROOT_PASSWORD)='
        echo "DB_DATABASE=$DB_NAME"
        echo "DB_USERNAME=$DB_USER"
        echo "DB_PASSWORD=$DB_PASS"
        echo "MYSQL_ROOT_PASSWORD=root"
    } >"$DB_COMPOSE_ENV"

    ensure_docker_running || { log "FEHLER: Docker startet nicht, siehe $LOG_DIR/dockerd-session-start.log"; return 1; }

    local image
    image="$(db_compose config --images db 2>>"$DB_LOG" | head -n1)"
    [ -n "$image" ] || { log "FEHLER: Compose-Datei nicht lesbar, siehe $DB_LOG"; return 1; }
    ensure_database_image "$image" || { log "FEHLER: $image ist nicht zu holen, siehe $DB_LOG"; return 1; }

    # Ein zwischengespeicherter Container kann noch die alte MariaDB mitbringen;
    # sie hielte Port und Socket besetzt.
    if pgrep -x mariadbd >/dev/null 2>&1; then
        log "Alte MariaDB beenden"
        mariadb-admin shutdown >>"$DB_LOG" 2>&1 || true
        for _ in $(seq 1 30); do
            pgrep -x mariadbd >/dev/null 2>&1 || break
            sleep 1
        done
    fi

    install -d -m 1777 /var/run/mysqld
    chmod 1777 /var/run/mysqld
    db_compose up --detach db >>"$DB_LOG" 2>&1 || { log "FEHLER: $image startet nicht, siehe $DB_LOG"; return 1; }

    for _ in $(seq 1 120); do
        if database_answers; then
            log "$image läuft"
            return 0
        fi
        sleep 1
    done
    log "FEHLER: $image antwortet nicht, siehe 'docker logs chormanager-cloud-db-1'"
    return 1
}

# Die Suite läuft nicht gegen die Entwicklungsdatenbank: tests/bootstrap.php
# leitet den Namen ab (`db` wird zu `db_test`) und legt sie bei Bedarf selbst an,
# paratest hängt je Prozess ein Token an (`db_test_1` und so weiter). Beides
# braucht Rechte auf Datenbanken, die es beim Sitzungsstart noch gar nicht gibt -
# deshalb ein Muster statt einzelner Namen. Datenbank und Benutzer selbst legt
# das Image an.
#
# Das `_` ist als `\_` maskiert, weil es in GRANT sonst als Platzhalter für ein
# beliebiges Zeichen gilt: `db_test%` würde auch `dbXtest` treffen.
grant_test_databases() {
    db_compose exec -T -e MYSQL_PWD=root db mysql -uroot >>"$DB_LOG" 2>&1 <<SQL
GRANT ALL PRIVILEGES ON \`${DB_NAME}\_test%\`.* TO '${DB_USER}'@'%';
SQL
}

# Das App-Backup ruft mysqldump auf; in Produktion ist das wie hier der
# MariaDB-Client, nur der Server ist MySQL.
if ! command -v mysqldump >/dev/null 2>&1; then
    log "Datenbank-Client installieren"
    ensure_apt_updated
    DEBIAN_FRONTEND=noninteractive apt-get install -y -qq mariadb-client
fi

# Gestartet wird erst nach der PHP-Einrichtung weiter unten: Die Probe, ob die
# Datenbank antwortet, braucht pdo_mysql.

# --------------------------------------------------------------------- PHP ----
# Das Image bringt das PHP von Ubuntu 24.04 mit, also 8.3 - und dabei bleibt es:
# Eine LTS friert die Minor-Version für ihre ganze Laufzeit ein und backportet
# nur Sicherheitsfixes. composer.json verlangt ^8.5, das kommt aus Ubuntu nie.
#
# Die Version gibt es im ondrej/php-PPA (8.5.11 für noble, Stand 10/2026), nur
# ist die Quelle im Image nicht eingetragen: sources.list.d kennt ausschließlich
# ubuntu.sources und docker.list. Deshalb trägt ensure_php_package_source() sie
# nach, bevor installiert wird.
#
# Hier stand zuvor, die Netzwerkrichtlinie blocke ppa.launchpadcontent.net mit
# 403 - das trifft nicht mehr zu, der Host antwortet mit 200. Sichtbar wurde die
# veraltete Begründung nicht, weil apt mit "Unable to locate package php8.5-..."
# scheiterte, und das sah wie ein gesperrter Spiegel aus. Es war die fehlende
# Quelle.
#
# Der Hook versucht das Upgrade bei jedem Start und fällt zurück, wenn etwas
# davon nicht erreichbar ist - dann läuft die Sitzung auf dem PHP des Images
# weiter, mit --ignore-platform-req=php für Composer.
required_php="$(
    php -r '
        $manifest = json_decode(file_get_contents("composer.json"), true);
        $constraint = $manifest["require"]["php"] ?? "";
        echo preg_match("/(\d+)\.(\d+)/", $constraint, $m) === 1 ? $m[1] . "." . $m[2] : "";
    ' 2>/dev/null || true
)"
current_php="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"

composer_platform_args=()

# Trägt das ondrej/php-PPA als Paketquelle nach, samt Signierschlüssel.
#
# Idempotent: Ist die Quelle schon da, bleibt es dabei. Geschrieben wird die
# Quelldatei erst, wenn der Schlüssel geholt *und* sein Fingerabdruck geprüft
# ist - eine halbe Einrichtung wäre schlimmer als keine, weil dann jedes
# folgende `apt-get update` der Sitzung darüber stolpert.
#
# Scheitert etwas, kommt 1 zurück und der Aufrufer fällt auf das PHP des Images
# zurück.
ensure_php_package_source() {
    if [ -f "$PHP_PACKAGE_SOURCE_LIST" ]; then
        log "Paketquelle für PHP ist eingetragen"
        return 0
    fi

    log "Paketquelle für PHP nachtragen (ondrej/php)"

    local keyring_tmp
    keyring_tmp="$(mktemp)"

    if ! curl --silent --show-error --fail --max-time 30 --output "$keyring_tmp" \
        "${PHP_PACKAGE_KEY_URL}0x${PHP_PACKAGE_KEY_FINGERPRINT}" \
        2>>"$LOG_DIR/php-upgrade-session-start.log"; then
        log "Signierschlüssel nicht abrufbar von ${PHP_PACKAGE_KEY_HOST}"
        rm -f "$keyring_tmp"
        return 1
    fi

    # Der Keyserver antwortet auf eine unbekannte Suche mit einer HTML-Seite und
    # Status 200. Ohne diese Prüfung landete sie als "Schlüssel" in den Keyrings.
    if ! grep -q 'BEGIN PGP PUBLIC KEY BLOCK' "$keyring_tmp"; then
        log "Antwort von ${PHP_PACKAGE_KEY_HOST} ist kein PGP-Schlüssel"
        rm -f "$keyring_tmp"
        return 1
    fi

    # Und es muss der erwartete Schlüssel sein, nicht irgendeiner.
    if ! gpg --show-keys --with-colons "$keyring_tmp" 2>/dev/null \
        | grep -q "^fpr:\{1,\}${PHP_PACKAGE_KEY_FINGERPRINT}:"; then
        log "Fingerabdruck passt nicht zu ${PHP_PACKAGE_KEY_FINGERPRINT}"
        rm -f "$keyring_tmp"
        return 1
    fi

    install -d -m 0755 /etc/apt/keyrings
    install -m 0644 "$keyring_tmp" "$PHP_PACKAGE_KEYRING"
    rm -f "$keyring_tmp"

    printf 'deb [signed-by=%s] %s %s main\n' \
        "$PHP_PACKAGE_KEYRING" "$PHP_PACKAGE_REPOSITORY" "$PHP_PACKAGE_SUITE" \
        > "$PHP_PACKAGE_SOURCE_LIST"

    # Der Index muss die neue Quelle noch lesen; ein früheres update in dieser
    # Sitzung kannte sie nicht.
    #
    # Der Schlüssel des PPA ist rsa1024, apt meldet dazu "uses weak algorithm".
    # Heute eine Warnung, in einer künftigen apt-Version ein Fehler - dann
    # scheitert das update und der Rückfall unten greift.
    APT_UPDATED=0
    ensure_apt_updated

    return 0
}

install_php_version() {
    local version="$1"
    local packages=() skipped=() suffix package

    ensure_apt_updated

    # Nur wenn die gewünschte Version im Index fehlt: Ist sie schon da, braucht
    # es keine zusätzliche Quelle.
    if ! apt-cache show "php${version}-cli" >/dev/null 2>&1; then
        ensure_php_package_source || return 1
    fi

    for suffix in "${PHP_REQUIRED_SUFFIXES[@]}"; do
        packages+=("php${version}-${suffix}")
    done

    # Optionale Pakete nur mitnehmen, wenn es sie für diese Version gibt - sonst
    # bricht apt am ersten unbekannten Namen ab und das ganze Upgrade fällt aus.
    for suffix in "${PHP_OPTIONAL_SUFFIXES[@]}"; do
        package="php${version}-${suffix}"
        if apt-cache show "$package" >/dev/null 2>&1; then
            packages+=("$package")
        else
            skipped+=("$package")
        fi
    done

    if [ "${#skipped[@]}" -gt 0 ]; then
        log "Nicht paketiert für PHP ${version}, wird übersprungen: ${skipped[*]}"
    fi

    if ! DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "${packages[@]}" \
        >"$LOG_DIR/php-upgrade-session-start.log" 2>&1; then
        return 1
    fi

    activate_php_version "$version"
}

# Schaltet /usr/bin/php auf die Zielversion um und prüft, dass sie auch trägt.
# Eine falsche Version oder eine fehlende Erweiterung würde sonst jeden Testlauf
# der Sitzung kippen - dann lieber zurück auf die alte Binary.
activate_php_version() {
    local version="$1" previous
    previous="$(readlink -f /usr/bin/php || true)"

    if ! update-alternatives --set php "/usr/bin/php${version}" >/dev/null 2>&1; then
        return 1
    fi

    if ! php -r '
        $wanted = $argv[1];
        if (PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION !== $wanted) {
            fwrite(STDERR, "unerwartete Version: " . PHP_VERSION . "\n");
            exit(1);
        }
        foreach (["pdo_mysql", "sqlite3", "mbstring", "xml", "curl", "sodium"] as $extension) {
            if (!extension_loaded($extension)) {
                fwrite(STDERR, "fehlende Erweiterung: {$extension}\n");
                exit(1);
            }
        }
    ' "$version" 2>>"$LOG_DIR/php-upgrade-session-start.log"; then
        [ -n "$previous" ] && update-alternatives --set php "$previous" >/dev/null 2>&1 || true
        return 1
    fi

    return 0
}

php_fallback_notice() {
    log "Composer läuft solange mit --ignore-platform-req=php (PHP $(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;') statt $1)."
    composer_platform_args+=(--ignore-platform-req=php)
}

if [ -z "$required_php" ]; then
    log "PHP-Anforderung aus composer.json nicht lesbar, bleibe bei PHP $current_php"
elif version_at_least "$current_php" "$required_php"; then
    log "PHP $current_php erfüllt die Anforderung (>= $required_php)"
elif command -v "php${required_php}" >/dev/null 2>&1; then
    log "PHP $required_php ist installiert, wird aktiviert"
    if activate_php_version "$required_php"; then
        log "PHP $(php -r 'echo PHP_VERSION;') aktiv"
    else
        log "PHP $required_php ließ sich nicht aktivieren (siehe $LOG_DIR/php-upgrade-session-start.log)."
        php_fallback_notice "$required_php"
    fi
else
    log "PHP $current_php < $required_php - versuche PHP $required_php zu installieren"
    if install_php_version "$required_php"; then
        log "PHP $(php -r 'echo PHP_VERSION;') aktiv"
    else
        # Nicht raten, warum: Die Paketquelle einmal direkt anfragen. Ein 403 auf
        # dem CONNECT-Tunnel heißt Netzwerkrichtlinie, alles andere ist ein echtes
        # Paketproblem und gehört anders behandelt.
        if curl --silent --show-error --max-time 20 --output /dev/null \
            "$PHP_PACKAGE_SOURCE" >/dev/null 2>&1; then
            log "PHP $required_php nicht installierbar, obwohl die Paketquelle erreichbar ist."
            log "Das ist kein Netzproblem - siehe $LOG_DIR/php-upgrade-session-start.log."
        else
            log "PHP $required_php nicht installierbar: $PHP_PACKAGE_SOURCE_HOST ist von hier nicht erreichbar."
            log "Die Netzwerkrichtlinie der Umgebung muss den Host freigeben, dann zieht die nächste Sitzung PHP $required_php von selbst."
        fi
        php_fallback_notice "$required_php"
    fi
fi

# PHP so einstellen wie das Produktions-Image: fehlende Erweiterungen nachziehen,
# überzählige abschalten, Grenzwerte aus dem Dockerfile übernehmen. Die Werte
# werden dort gelesen, damit sie nicht an zwei Stellen stehen. Die Anzeige von
# Fehlern bleibt an und die Laufzeit unbegrenzt - beides betrifft dort FPM, hier
# läuft die Konsole.
align_php_with_production() {
    local version ini extension
    version="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"
    ini="/etc/php/${version}/cli/conf.d/99-chormanager-production.ini"

    if ! php -m | grep -qix bcmath; then
        ensure_apt_updated
        DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "php${version}-bcmath" \
            >>"$LOG_DIR/php-upgrade-session-start.log" 2>&1 \
            || log "WARNUNG: php${version}-bcmath fehlt, das Produktions-Image hat es"
    fi
    for extension in "${PHP_EXTENSIONS_NOT_IN_PRODUCTION[@]}"; do
        rm -f "/etc/php/${version}/cli/conf.d/"*"-${extension}.ini"
    done

    sed -nE 's/.*echo "((memory_limit|upload_max_filesize|post_max_size|max_file_uploads) = [^"]+)".*/\1/p' \
        Dockerfile >"$ini"
    log "PHP-Grenzwerte und Erweiterungen wie im Produktions-Image"
}
align_php_with_production

start_database || exit 1
grant_test_databases || { log "FEHLER: Rechte für die Testdatenbanken fehlen, siehe $DB_LOG"; exit 1; }

# -------------------------------------------------------------------- .env ----
# Tests lesen die Zugangsdaten über Dotenv aus .env, phinx.php dagegen über
# getenv() - beides muss gesetzt sein.
if [ ! -f .env ]; then
    log ".env aus .env.example erzeugen"
    sed -e "s|^DB_HOST=.*|DB_HOST=${DB_HOST}|" -e "s|^DB_SOCKET=.*|DB_SOCKET=${DB_SOCKET}|" .env.example > .env
else
    log ".env vorhanden, gesetzte Werte bleiben"
fi

# Nach einem Pull kann .env.example Schlüssel mitbringen, die es beim Anlegen der
# .env noch nicht gab. Fehlt so einer, läuft die Anwendung in einen Fehler, der
# nach allem Möglichen aussieht, nur nicht nach einer unvollständigen .env.
#
# Ergänzt werden ausschließlich fehlende Schlüssel; ein bereits gesetzter Wert
# wird nie überschrieben. Danach bekommen die beiden Geheimnisse einen
# Wegwerfwert, falls sie leer sind - MailCredentialCryptoService wirft sonst.
# .env ist per .gitignore ausgeschlossen.
php -r '
    $target = ".env";
    $contents = file_get_contents($target);

    $keysIn = static function (string $text): array {
        $keys = [];
        foreach (preg_split("/\R/", $text) as $line) {
            if (preg_match("/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=/", $line, $match) === 1) {
                $keys[$match[1]] = $line;
            }
        }
        return $keys;
    };

    $present = $keysIn($contents);
    $missing = array_diff_key($keysIn(file_get_contents(".env.example")), $present);

    if ($missing !== []) {
        $contents = rtrim($contents, "\n") . "\n" . implode("\n", $missing) . "\n";
        echo "[session-start] .env um fehlende Schlüssel ergänzt: ", implode(", ", array_keys($missing)), "\n";
    }

    foreach (["MAIL_CREDENTIAL_KEY", "WEBMAIL_SSO_SECRET"] as $secret) {
        $pattern = "/^" . $secret . "=[ \t]*$/m";
        if (preg_match($pattern, $contents) === 1) {
            $contents = preg_replace($pattern, $secret . "=" . base64_encode(random_bytes(32)), $contents, 1);
            echo "[session-start] ", $secret, " mit einem Wegwerfwert belegt\n";
        }
    }

    file_put_contents($target, $contents);
'

if [ -n "${CLAUDE_ENV_FILE:-}" ]; then
    {
        echo "export DB_HOST=${DB_HOST}"
        echo "export DB_DATABASE=${DB_NAME}"
        echo "export DB_USERNAME=${DB_USER}"
        echo "export DB_PASSWORD=${DB_PASS}"
        echo "export DB_PORT=${DB_PORT}"
        echo "export DB_SOCKET=${DB_SOCKET}"
        # Der Container läuft als root; ohne das Flag bricht jeder Composer-Aufruf
        # in der Sitzung mit "Do not run Composer as root/super user" ab.
        # Begründung samt Plugin-Folgen steht im Composer-Abschnitt weiter unten.
        echo "export COMPOSER_ALLOW_SUPERUSER=1"
    } >> "$CLAUDE_ENV_FILE"
fi

# ---------------------------------------------------------------- Composer ----
# Der Container läuft als root. Ohne dieses Flag bricht Composer ab bzw. schaltet
# alle Plugins ab ("Composer plugins have been disabled for safety in this
# non-interactive session"). Seit cweagans/composer-patches im Dezember 2026
# entfernt wurde, nutzt das Projekt kein Composer-Plugin mehr; kommt wieder eines
# dazu, liefe es im Container ohne das Flag stillschweigend nicht.
#
# Gilt für den Rest des Skripts; in die Sitzungsumgebung geht dieselbe Variable
# weiter oben über CLAUDE_ENV_FILE, damit `composer test`, `composer phpcs` und
# `composer test:parallel` im Container ohne Präfix laufen.
export COMPOSER_ALLOW_SUPERUSER=1

# `composer install` läuft bei jedem Start, nicht nur wenn vendor/ ganz fehlt.
#
# Die alte Prüfung auf vendor/autoload.php konnte nur "gar keine Abhängigkeiten"
# erkennen, nicht "vendor/ ist gegenüber composer.lock veraltet". Das Image
# bringt ein vorgebackenes vendor/ mit; kommt im Repo eine Abhängigkeit dazu,
# fehlt sie in jeder Sitzung, ohne dass es auffällt. Genau so fehlte paratest,
# nachdem es mit e7a3e43 dazukam - die volle Suite lief seitdem nur sequenziell
# und damit ohne den strengeren parallelen Lauf.
#
# Der Aufruf ist billig, wenn nichts zu tun ist: Composer vergleicht zuerst
# lokal gegen vendor/composer/installed.json und geht nur ins Netz, wenn
# tatsächlich ein Paket fehlt.
if [ -f vendor/autoload.php ]; then
    log "Composer-Abhängigkeiten abgleichen"
    # Ein fehlgeschlagener Abgleich darf die Sitzung nicht kippen - das
    # vorhandene vendor/ trägt in aller Regel weiter. Ohne vendor/ ist derselbe
    # Fehler dagegen das Ende, siehe unten.
    if ! composer install --no-interaction --no-progress \
        "${composer_platform_args[@]+"${composer_platform_args[@]}"}"; then
        log "WARNUNG: Abgleich fehlgeschlagen, Sitzung läuft mit dem vorhandenen vendor/ weiter."
    fi
else
    log "Composer-Abhängigkeiten installieren"
    composer install --no-interaction --no-progress "${composer_platform_args[@]+"${composer_platform_args[@]}"}"
fi

# -------------------------------------------------------- Frontend-Assets ----
# Die Oberfläche lädt Bootstrap, FullCalendar, TinyMCE und PDF.js ausschließlich
# aus public/vendor - instructions/template-hygiene.md verbietet CDNs. Dorthin
# kommen sie über bin/copy-assets.php aus node_modules; public/vendor ist nicht
# eingecheckt. Ohne diesen Schritt startet die Anwendung zwar, zeigt aber eine
# Seite ohne Stile und ohne Kalender.
#
# `composer install` ruft copy-assets.php als Post-Install-Skript bereits auf -
# es steigt ohne node_modules nur aus. Deshalb hier: erst npm, dann die Assets.
#
# --omit=dev lässt @playwright/test weg: Das ist die einzige devDependency, und die
# e2e-Suite läuft nur bei Bedarf. bin/e2e-cloud.sh installiert sie dann selbst nach.
if [ -f package-lock.json ]; then
    if [ ! -d node_modules ]; then
        log "npm-Pakete installieren"
    else
        log "npm-Pakete abgleichen"
    fi

    # Wie bei Composer: Ein Fehler hier darf die Sitzung nicht kippen. PHPUnit,
    # phpcs und phinx laufen auch ohne Frontend-Assets.
    if npm ci --omit=dev --no-audit --no-fund >"$LOG_DIR/npm-session-start.log" 2>&1; then
        if php bin/copy-assets.php >>"$LOG_DIR/npm-session-start.log" 2>&1; then
            log "Frontend-Assets liegen in public/vendor"
        else
            log "WARNUNG: Assets ließen sich nicht kopieren, siehe $LOG_DIR/npm-session-start.log"
        fi
    else
        log "WARNUNG: npm ci fehlgeschlagen, Oberfläche bleibt ohne Assets (siehe $LOG_DIR/npm-session-start.log)"
    fi
fi

# ------------------------------------------------- Schreibverzeichnisse ----
# Drei Konsolenbefehle legen root ab und laufen als www-data weiter
# (App\Util\RootPrivilegeDrop::enforceForCli in bin/dev_seed.php,
# bin/create_backup.php und bin/import_backup.php). Im frischen Container
# gehören die Verzeichnisse, in die sie schreiben, aber root - und root legt
# seine Rechte hier gerade ab. `php bin/dev_seed.php` scheiterte deshalb an
# "Could not create storage directory" und danach an "Another backup operation
# is running"; letzteres sah nach einer hängenden Sperre aus, war aber nur eine
# Sperrdatei, die www-data nicht anlegen durfte.
#
# In Produktion erledigt das entrypoint.sh bei jedem Start (dort mit derselben
# Begründung: ein frisch angelegtes Named Volume kommt als root:root). Der
# Cloud-Container hat keinen Entrypoint, also steht es hier - mit denselben
# Rechten, damit sich beide Umgebungen gleich verhalten.
#
# Die Vorgabewerte sind die aus src/Settings.php, nicht die aus entrypoint.sh:
# Dort liegt das Projekt unter /var/www/html, hier unter $PROJECT_DIR.
#
# Was die Tests als root in diesen Verzeichnissen anlegen, gehört danach wieder
# root. Das stört niemanden - root schreibt ohnehin überall - und der nächste
# Sitzungsstart zieht die Rechte erneut nach.
if id -u www-data >/dev/null 2>&1; then
    log "Schreibverzeichnisse auf www-data umschreiben"

    backup_dir="$(env_value BACKUP_DIR)"
    files_dir="$(env_value FILES_STORAGE_PATH)"

    claim_for_web_user "${backup_dir:-$PROJECT_DIR/var/backups}"
    claim_for_web_user "${files_dir:-$PROJECT_DIR/var/files}"

    # Die übrigen Schreibziele liegen immer im Projekt: var/cache (Office-
    # Discovery, Scaleway-Zertifikate, Speicherübersicht), var/tmp (Backup-Pakete
    # in BackupPackageService), var/rate-limits (RateLimiterService) und
    # var/htmlpurifier (HtmlSanitizer).
    for runtime_dir in cache tmp rate-limits htmlpurifier; do
        claim_for_web_user "$PROJECT_DIR/var/$runtime_dir"
    done
else
    log "WARNUNG: Benutzer www-data fehlt; dev_seed und Backup-Befehle bleiben bei root"
fi

# -------------------------------------------------------------- Migrationen ----
log "Migrationen ausführen"
DB_HOST="$DB_HOST" DB_DATABASE="$DB_NAME" DB_USERNAME="$DB_USER" \
    DB_PASSWORD="$DB_PASS" DB_PORT="$DB_PORT" DB_SOCKET="$DB_SOCKET" \
    ./vendor/bin/phinx migrate

log "Bereit: phpunit, paratest, phpcs, twigcs und phinx können laufen; Oberfläche hat ihre Assets."
