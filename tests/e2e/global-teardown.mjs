import { E2E_BACKUP_DIR } from './steps/environment.mjs';
import { runInWebContainer } from './steps/shell.mjs';

export default function globalTeardown() {
    runInWebContainer(['rm', '-rf', E2E_BACKUP_DIR]);
    console.log('[e2e] Backup-Verzeichnis des Laufs gelöscht.');
}
