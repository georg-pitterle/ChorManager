import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

// Auf Windows löst ein blankes `bash` je nach Terminal/Kontext auf WSL-bash auf - z. B. im
// VS-Code-Terminal gewinnt C:\Windows\System32\bash.exe (WSL), dessen `/bin/bash` hier fehlt:
//   "WSL ... execvpe(/bin/bash) failed: No such file or directory".
// Für fresh-db.sh brauchen wir aber Git Bash. Diese Funktion liefert den
// Pfad zu Git Bash (per E2E_BASH überschreibbar) und fällt nur zur Not auf blankes `bash` zurück.
export function resolveBash() {
    if (process.platform !== 'win32') {
        return 'bash';
    }
    const candidates = [
        process.env.E2E_BASH,
        'C:\\Program Files\\Git\\bin\\bash.exe',
        'C:\\Program Files\\Git\\usr\\bin\\bash.exe',
        'C:\\Program Files (x86)\\Git\\bin\\bash.exe',
        process.env.LOCALAPPDATA && path.join(process.env.LOCALAPPDATA, 'Programs', 'Git', 'bin', 'bash.exe'),
    ].filter(Boolean);
    for (const candidate of candidates) {
        if (fs.existsSync(candidate)) {
            return candidate;
        }
    }
    return 'bash';
}

// Der Name steht so in ddev: ddev-<Projektname>-web.
const WEB_CONTAINER = 'ddev-ChorManager-web';

/**
 * Führt einen Befehl im Web-Container aus und liefert seine Ausgabe.
 *
 * Direkt über docker statt über ddev: Ein ddev-Aufruf prüft jedes Mal das ganze Projekt und
 * braucht lokal Sekunden, docker exec Bruchteile davon - und ein Lauf ruft rund 90-mal auf.
 * Benutzer und Umgebung sind dieselben, ddev legt beides am Container fest. Ohne Bash
 * dazwischen kommen die Argumente an, wie sie hier stehen.
 *
 * E2E_CONTAINER_CLI=ddev setzt nur bin/e2e-cloud.sh: Im Cloud-Container gibt es keinen
 * Web-Container, sondern den Ersatz tests/e2e/cloud/ddev, der die Argumente unverändert
 * weiterreicht. Das echte ddev tut das nicht, lokal taugt der Schalter deshalb nicht.
 */
export function runInWebContainer(args) {
    const [command, prefix] = process.env.E2E_CONTAINER_CLI === 'ddev'
        ? ['ddev', ['exec']]
        : ['docker', ['exec', '-w', '/var/www/html', WEB_CONTAINER]];

    return execFileSync(command, [...prefix, ...args], { encoding: 'utf8' });
}

/** Führt ein PHP-Schnipsel im Web-Container aus (für die DB-Helfer der Bausteine). */
export function containerPhp(php) {
    return runInWebContainer(['php', '-r', php]);
}
