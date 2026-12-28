import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import {
    BASE_URL, E2E_BACKUP_DIR, E2E_CLI_ENV, E2E_DATABASE, E2E_FILES_STORAGE_PATH,
} from './environment.mjs';

const nginx = fs.readFileSync(new URL('../../../.ddev/nginx_full/nginx-site.conf', import.meta.url), 'utf8');

// Fehlt ein Wert auf einer der beiden Seiten, schreibt der Lauf still in die Entwicklungsdaten:
// So landeten die Backups des Crawlers in var/backups.
for (const [name, value] of Object.entries({
    DB_DATABASE: E2E_DATABASE,
    FILES_STORAGE_PATH: E2E_FILES_STORAGE_PATH,
    BACKUP_DIR: E2E_BACKUP_DIR,
    APP_URL: BASE_URL,
})) {
    test(`E2E-Host und CLI-Aufrufe bekommen denselben Wert für ${name}`, () => {
        const variable = nginx.match(new RegExp(`fastcgi_param ${name} \\$(\\w+) if_not_empty;`))?.[1];
        expect(variable).toBeTruthy();
        expect(nginx).toContain(`set $${variable} "${value}";`);
        expect(E2E_CLI_ENV).toContain(`${name}=${value}`);
    });
}
