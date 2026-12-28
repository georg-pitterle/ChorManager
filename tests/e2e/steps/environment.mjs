// Wohin ein E2E-Lauf zeigt. Die Suite läuft gegen einen eigenen DDEV-Host, nicht gegen die
// Entwicklungsinstanz: .ddev/nginx_full/nginx-site.conf gibt e2e.chormanager.ddev.site eine
// eigene Datenbank, einen eigenen Dateiablageordner, ein eigenes Backup-Verzeichnis und eine
// eigene APP_URL. So setzt der globalSetup nur diese Datenbank zurück, und die Dev-Daten bleiben
// unangetastet.
//
// Die Werte hier müssen zu denen in der nginx-Konfiguration passen (_environment.spec.mjs).

export const BASE_URL = 'https://e2e.chormanager.ddev.site';

// Der Name fällt unter das Muster db_test%, auf dem der Anwendungsbenutzer Datenbanken
// anlegen darf (.ddev/grant-test-databases.sh).
export const E2E_DATABASE = 'db_test_e2e';

export const E2E_FILES_STORAGE_PATH = '/var/www/html/var/files-e2e';

// Der Crawler klickt auch auf "Backup erstellen". Das Verzeichnis liegt außerhalb des Projekts,
// damit nichts davon in var/backups oder auf dem Rechner landet; geleert vor und nach jedem Lauf.
export const E2E_BACKUP_DIR = '/tmp/chormanager-e2e-backups';

// Vorspann für CLI-Aufrufe im Container (runInWebContainer), die dieselbe Instanz wie der E2E-Host sehen sollen.
export const E2E_CLI_ENV = [
    'env',
    `DB_DATABASE=${E2E_DATABASE}`,
    `FILES_STORAGE_PATH=${E2E_FILES_STORAGE_PATH}`,
    `BACKUP_DIR=${E2E_BACKUP_DIR}`,
    `APP_URL=${BASE_URL}`,
];
