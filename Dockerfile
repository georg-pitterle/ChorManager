# Frontend-Abhängigkeiten einmal bauen, nicht je Architektur.
#
# Das Abbild entsteht für linux/amd64 und linux/arm64. Der Deploy baut jede
# Plattform auf einem eigenen, nativen Runner (.github/workflows/deploy.yml).
# Ein Multi-Arch-Build auf einer Maschine - lokal etwa - emuliert den fremden
# Zweig dagegen mit QEMU. Ohne diese Stufe liefe `npm ci` dort emuliert - um
# ein Vielfaches langsamer, und die Downloads brachen mit ECONNRESET ab, weil
# npms voreingestellte Zeitgrenzen für emulierte Läufe zu knapp sind.
#
# `--platform=$BUILDPLATFORM` heftet diese Stufe an die Maschine, die den Build
# ausführt. Sie läuft damit je Maschine einmal und nativ. Das ist zulässig, weil alle
# Produktionspakete reine JS- und CSS-Dateien sind (Bootstrap, TinyMCE,
# FullCalendar, Icons) - ihr Ergebnis ist auf beiden Architekturen dasselbe.
# Käme je ein Paket mit kompilierten Bestandteilen dazu, müsste es an dieser
# Stelle wieder architekturabhängig gebaut werden.
FROM --platform=$BUILDPLATFORM node:26-alpine AS assets

WORKDIR /assets

COPY package.json package-lock.json* ./
RUN npm ci --omit=dev --no-audit --no-fund

FROM php:8.5-fpm-alpine

# Install system dependencies
# Node fehlt hier bewusst: die Frontend-Pakete werden in der assets-Stufe
# installiert und fertig herüberkopiert. Zur Laufzeit ruft nichts node auf -
# bin/copy-assets.php ist PHP -, also gehört die Werkzeugkette nicht ins Abbild.
#
# mysql-client ist unter Alpine der MariaDB-Client; das App-Backup ruft daraus
# mysqldump und mysql auf. MySQL 9.7 kennt nur noch caching_sha2_password, und
# das Client-Plugin dafür liefert erst mariadb-connector-c mit - ohne es bricht
# jede Anmeldung mit Fehler 1045 ab.
RUN apk add --no-cache \
    git \
    curl \
    mysql-client \
    mariadb-connector-c \
    libzip \
    libpng \
    libjpeg-turbo \
    freetype \
    libzip-dev \
    mariadb-dev \
    oniguruma-dev \
    libpng-dev \
    libjpeg-turbo-dev \
    freetype-dev

# Build and enable PHP extensions
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
    mbstring \
    pdo_mysql \
    gd \
    exif \
    zip \
    pcntl \
    bcmath \
    && apk del --no-cache \
    libzip-dev \
    mariadb-dev \
    oniguruma-dev \
    libpng-dev \
    libjpeg-turbo-dev \
    freetype-dev

# Einhängepunkt für das Socket-Volume von MySQL (DB_SOCKET in
# dist/docker-compose.prod.yml). Hängt die App das leere Volume vor der
# Datenbank ein, übernimmt es Rechte von hier; mit 1777 wie im mysql-Image darf
# mysqld seinen Socket trotzdem anlegen.
RUN mkdir -p /var/run/mysqld && chmod 1777 /var/run/mysqld

# Composer 2, auf die Hauptversion festgelegt: `latest` hätte beim nächsten Build
# ungefragt eine neue Hauptversion gezogen. Kleinere Versionen zieht der Build mit.
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# (Alpine image) Install additional PHP extensions if needed
# Note: Alpine uses apk, so apt-get is not available.
# The required extensions are installed via apk packages above.

# Set working directory
WORKDIR /var/www/html

# Copy composer files
COPY composer.json composer.lock* ./

# Copy Composer patch definitions before install so patches can be applied
COPY patches/ ./patches/
COPY patches.lock.json ./

# Die Frontend-Abhängigkeiten kommen fertig aus der assets-Stufe. Sie werden
# gleich von bin/copy-assets.php nach public/vendor/ ausgelesen.
COPY --from=assets /assets/node_modules ./node_modules

# Install PHP dependencies. --no-scripts: composer.json's post-install-cmd
# runs bin/copy-assets.php, which needs the app source tree (COPY . . below)
# and would fail this early. The explicit copy-assets RUN step further down
# already runs it at the correct point in the build.
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-scripts

# Copy application code
COPY . .

# Now run the copy-assets script
RUN php bin/copy-assets.php

# Copy entrypoint script
COPY entrypoint.sh /usr/local/bin/entrypoint.sh
COPY bin/mail-queue-worker.sh /usr/local/bin/mail-queue-worker.sh
COPY bin/registration-reminder-worker.sh /usr/local/bin/registration-reminder-worker.sh
COPY bin/notification-reminder-worker.sh /usr/local/bin/notification-reminder-worker.sh
COPY bin/file-trash-worker.sh /usr/local/bin/file-trash-worker.sh
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/mail-queue-worker.sh \
    /usr/local/bin/registration-reminder-worker.sh /usr/local/bin/notification-reminder-worker.sh \
    /usr/local/bin/file-trash-worker.sh

# PHP upload limits are set to unlimited (0) because the Nginx layer already
# enforces the effective request body size limit via the fixed
# client_max_body_size in nginx.conf (see dist/README.md for the SWAG-side
# limit that must match).
# memory_limit is raised to 512M so GD can decode large smartphone JPEGs in RAM.
# max_execution_time and max_input_time are raised to match the Nginx
# fastcgi_read_timeout of 120s for slow mobile connections.
# max_file_uploads must match UploadFileCountGuard::MAX_FILES: beyond it PHP drops
# the remaining files and the guard rejects the request.
# The image ships without a php.ini, so PHP's built-in default display_errors=1
# applied: warnings (with server paths) went to the browser and broke the
# session headers. Errors go to the log instead (stderr via FPM).
RUN echo "upload_max_filesize = 0" >> /usr/local/etc/php/conf.d/uploads.ini \
    && echo "post_max_size = 0" >> /usr/local/etc/php/conf.d/uploads.ini \
    && echo "memory_limit = 512M" >> /usr/local/etc/php/conf.d/uploads.ini \
    && echo "max_execution_time = 120" >> /usr/local/etc/php/conf.d/uploads.ini \
    && echo "max_input_time = 120" >> /usr/local/etc/php/conf.d/uploads.ini \
    && echo "max_file_uploads = 50" >> /usr/local/etc/php/conf.d/uploads.ini \
    && echo "display_errors = Off" >> /usr/local/etc/php/conf.d/uploads.ini \
    && echo "display_startup_errors = Off" >> /usr/local/etc/php/conf.d/uploads.ini \
    && echo "log_errors = On" >> /usr/local/etc/php/conf.d/uploads.ini

# The base image's php-fpm.d/docker.conf points the FastCGI access log at
# stderr, so every request adds a plain-text line to the same container stream
# that carries the structured Monolog JSON. The reverse proxy already logs every
# request with the real client IP, so this pool override drops the duplicate and
# keeps the app stream to application events. Filename starts with zz- because
# php-fpm.d/*.conf is read in alphabetical order and the last value wins.
RUN printf '[www]\naccess.log = /dev/null\n' > /usr/local/etc/php-fpm.d/zz-access-log.conf

# Poolgröße. Der Standard des Basis-Images (pm.max_children = 5) war bei jeder
# Scanner-Welle ausgeschöpft (Log-Analyse 2026-12-06), echte Anfragen standen dann
# in der Schlange. Zwölf Prozesse bleiben auch im schlechtesten Fall im Rahmen:
# ein Prozess braucht im Leerlauf einige zehn MB, memory_limit = 512M ist nur die
# Obergrenze einer einzelnen Bildverarbeitung. Die Scanner-Pfade selbst weist
# nginx.conf schon vor PHP ab; der größere Pool fängt den Rest ab.
RUN printf '[www]\npm = dynamic\npm.max_children = 12\npm.start_servers = 3\npm.min_spare_servers = 2\npm.max_spare_servers = 6\n' \
    > /usr/local/etc/php-fpm.d/zz-pool-size.conf

# Der Code gehört root und ist für alle nur lesbar; www-data, unter dem PHP-FPM
# läuft, besitzt allein var/. Vorher gehörte der ganze Baum www-data - eine
# Schreiblücke irgendwo in der Anwendung hätte dann src/ oder public/index.php
# überschreiben können, und die nächste Anfrage hätte den neuen Code ausgeführt.
#
# Was zur Laufzeit sonst beschrieben wird, liegt auf den Volumes (Sicherungen,
# Dateiablage, Sitzungen), die entrypoint.sh selbst www-data übergibt, oder im
# Temp-Verzeichnis des Systems. bin/copy-assets.php schreibt nach public/, läuft
# aber im entrypoint als root, bevor PHP-FPM startet.
RUN mkdir -p /var/www/html/var \
    && chown -R root:root /var/www/html \
    && chmod -R u=rwX,go=rX /var/www/html \
    && chown -R www-data:www-data /var/www/html/var

# Expose port 9000 for PHP-FPM
EXPOSE 9000

# Set entrypoint
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
