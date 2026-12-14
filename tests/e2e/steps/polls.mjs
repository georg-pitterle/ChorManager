import { execFileSync } from 'node:child_process';
import { E2E_CLI_ENV, E2E_DATABASE } from './environment.mjs';
import { ddevPhp, resolveBash } from './shell.mjs';

// Bausteine für Umfragen. Selektoren aus templates/polls/form.twig (Formular) und
// templates/polls/_ballot.twig (Stimmzettel).

export async function pollsModuleEnabled(page) {
    return (await page.request.get('/polls')).status() !== 404;
}

/**
 * Füllt das Formular "Neue Umfrage" aus und schickt es ab. Die Zielgruppe bleibt bei der
 * Vorgabe "Alle Mitglieder". `reminderDays` ist der rohe Feldinhalt, damit sich auch
 * ungültige Eingaben durchspielen lassen.
 */
export async function submitNewPoll(page, { title, options, closesOn, reminderDays }) {
    await page.goto('/polls/create');
    const form = page.locator('form.poll-form');
    await form.locator('#poll_title').fill(title);
    const optionInputs = form.locator('input[name="options[]"]');
    for (const [index, label] of options.entries()) {
        await optionInputs.nth(index).fill(label);
    }
    await form.locator('#poll_closes_on').fill(closesOn);
    if (reminderDays !== undefined) {
        await form.locator('#poll_reminder_days_before').fill(reminderDays);
    }
    // Das Feld hat min/max; der Browser hielte eine 31 sonst schon vor dem Absenden auf.
    // Geprüft werden soll hier aber die Regel des Servers.
    await form.evaluate((element) => { element.noValidate = true; });
    await form.locator('button[type="submit"]').click();
    await page.waitForLoadState('networkidle');
}

/** Legt eine Umfrage an und gibt ihre Id zurück. */
export async function createPoll(page, poll) {
    await submitNewPoll(page, poll);
    await page.waitForURL(/\/polls\/\d+$/);

    return Number(new URL(page.url()).pathname.split('/').pop());
}

export async function voteFor(page, pollId, optionLabel) {
    await page.goto(`/polls/${pollId}`);
    const ballot = page.locator('form.poll-ballot');
    await ballot.locator('label.poll-ballot__row', { hasText: optionLabel }).click();
    // Auf die Antwort des Abstimmens warten, nicht auf die Adresse: Die Seite steht schon
    // auf /polls/<id>, ein Warten auf die URL kehrte sofort zurück - und wer danach den
    // Kontext schließt, verliert womöglich die Stimme.
    const [response] = await Promise.all([
        page.waitForResponse((r) => r.url().endsWith(`/polls/${pollId}/vote`) && r.request().method() === 'POST'),
        ballot.locator('button[type="submit"]').click(),
    ]);
    if (response.status() >= 400) {
        throw new Error(`voteFor: Abstimmen bei Umfrage ${pollId} scheiterte mit ${response.status()}.`);
    }
    await page.waitForLoadState('networkidle');
}

/**
 * Verlegt den Start der Umfrage auf gestern. Am Starttag erinnert der Chor-Manager
 * absichtlich nicht - die Zielgruppe hat da gerade die Startmail bekommen. Ohne diesen
 * Griff müsste das Szenario einen Tag warten.
 */
export function backdatePollStart(pollId) {
    const php = `$pdo=new PDO("mysql:host=db;dbname=${E2E_DATABASE}","db","db");`
        + `$s=$pdo->prepare("UPDATE polls SET created_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id=?");`
        + `$s->execute([${Number(pollId)}]);echo $s->rowCount();`;
    if (ddevPhp(php).trim() !== '1') {
        throw new Error(`backdatePollStart: Umfrage ${pollId} nicht gefunden.`);
    }
}

/**
 * Ein Durchgang der stündlichen Erinnerungs-Routine gegen die E2E-Instanz.
 *
 * Wirkt auf die ganze geteilte Datenbank: Er verschickt auch fällige Aufgaben- und
 * Sponsoring-Erinnerungen parallel laufender Szenarien und setzt deren Merkzettel.
 * Szenarien, die Erinnerungen prüfen, schauen deshalb nur auf ihre eigenen Betreffs.
 */
export function runNotificationReminders() {
    execFileSync(
        resolveBash(),
        ['-lc', `ddev exec ${E2E_CLI_ENV} php bin/send_notification_reminders.php`],
        { encoding: 'utf8' }
    );
}
