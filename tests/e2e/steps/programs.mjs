import { expect } from '@playwright/test';

// Bausteine für den Programmplaner. Selektoren aus templates/songs/create.twig und
// templates/songs/detail.twig (Lied anlegen, Projekt zuordnen), templates/programs/create.twig
// (Programm anlegen: #program-project, Radios name="start"), templates/programs/_palette.twig
// (Palette: data-palette-type, data-palette-song, data-palette-toggle), templates/programs/_item_row.twig
// (Zeile: .program-item-main, Editor mit Feldern "item-{id}-…", data-move, data-item-delete) sowie
// Einfügestellen und Rückgängig-Leiste aus public/js/program-planner.js (data-slot, data-program-undo).

export async function programsModuleEnabled(page) {
    return (await page.request.get('/programs')).status() !== 404;
}

/** Legt ein Lied im Repertoire an und ordnet es dem Projekt zu. Liefert die Lied-ID. */
export async function createSongInProject(page, song, projectName) {
    await page.goto('/song-library/create');
    await page.locator('#title').fill(song.title);
    await page.locator('#composer').fill(song.composer);
    await page.locator('#duration').fill(song.duration);
    await page.locator('form button[type="submit"]', { hasText: 'Lied anlegen' }).click();
    await page.waitForURL(/\/song-library\/\d+$/);
    const songId = Number(page.url().split('/').pop());

    const assign = page.locator('form[action="/song-library/assignments"]');
    await assign.locator('select[name="project_id"]').selectOption({ label: projectName });
    await assign.locator('button[type="submit"]').click();
    await page.waitForURL(`**/song-library/${songId}`);

    return songId;
}

/** Legt am Termin ein Programm mit allen Liedern des Projekts an. Liefert die Programm-ID. */
export async function createProgramWithAllSongs(page, eventId, projectName) {
    await page.goto(`/programs/create?event_id=${eventId}`);
    await page.locator('#program-project').selectOption({ label: projectName });
    await page.locator('#program-start-all').check();
    await page.locator('form.program-create-form button[type="submit"]').click();
    await page.waitForURL(/\/programs\/\d+$/);

    return Number(page.url().split('/').pop());
}

/**
 * Der Programmpunkt mit genau diesem Titel. Über den Titel, nicht über hasText auf der
 * ganzen Zeile: Die Liedauswahl im Editor jedes Punkts nennt alle Projektlieder.
 */
export function programItem(page, title) {
    return page.locator('.program-item[data-item-id]', {
        has: page.locator('.program-item-name', { hasText: new RegExp(`^${title}$`) }),
    });
}

/** Titel der gespeicherten Programmpunkte in der angezeigten Reihenfolge. */
export async function programItemTitles(page) {
    return page.locator('.program-item[data-item-id] .program-item-name').allTextContents();
}

/** Antwort einer Schreibroute des Planers (Anlegen, Speichern, Entfernen). */
function itemWrite(page, pattern) {
    return page.waitForResponse((response) => response.request().method() === 'POST'
        && pattern.test(new URL(response.url()).pathname));
}

/**
 * Wartet, bis ein angelegter Punkt gespeichert ist UND in der Liste steht. Die Antwort allein
 * genügt nicht: Die Seite setzt die Zeile erst danach ein, und eine Abfrage dazwischen trifft
 * noch die alte Liste - `.last()` lieferte so statt des neuen Punkts den davor.
 *
 * @param {import('@playwright/test').Page} page
 * @param {() => Promise<void>} trigger löst das Anlegen aus
 */
export async function awaitCreatedItem(page, trigger) {
    const created = itemWrite(page, /\/programs\/\d+\/items$/);
    await trigger();
    const response = await created;
    expect(response.status()).toBe(201);
    const { item_id: itemId } = await response.json();
    await expect(page.locator(`.program-item[data-item-id="${itemId}"]`)).toBeVisible();
}

/** Am Handy liegt die Palette zugeklappt in der Leiste unten; dann erst aufklappen. */
export async function openPalette(page) {
    const toggle = page.locator('[data-palette-toggle]');
    if (await toggle.isVisible()) {
        await toggle.click();
    }
}

/** Klappt die Palette am Handy wieder zu, damit sie den Ablauf nicht verdeckt. */
export async function closePalette(page) {
    const toggle = page.locator('[data-palette-toggle]');
    if (await toggle.isVisible() && (await toggle.getAttribute('aria-expanded')) === 'true') {
        await toggle.click();
    }
}

/**
 * Wählt einen Eintrag der Palette (Art oder Projektlied) und tippt auf die Einfügestelle
 * (ab 1). Für Arten, die sofort gespeichert werden, wartet der Baustein auf die neue Zeile.
 */
export async function insertFromPalette(page, entry, position, { draft = false, wait = !draft } = {}) {
    await openPalette(page);
    const selector = entry.songId
        ? `[data-palette-song="${entry.songId}"]`
        : `[data-palette-type="${entry.type}"]`;
    await page.locator(selector).click();
    const slot = page.locator(`[data-slot="${position}"]`);
    if (!wait) {
        await slot.click();
        return;
    }
    await awaitCreatedItem(page, () => slot.click());
}

/** Öffnet die Zeile zum Bearbeiten, falls sie zu ist. */
export async function openItem(page, title) {
    const item = programItem(page, title);
    if (!(await item.locator('.program-item-editor').evaluate((editor) => editor.open))) {
        await item.locator('.program-item-main').click();
    }
    await expect(item.locator('.program-item-editor-actions')).toBeVisible();
    return item;
}

/** Füllt ein Feld der offenen Zeile und wartet, bis das automatische Speichern geantwortet hat. */
export async function fillAndLeave(page, field, value) {
    await field.fill(value);
    const saved = itemWrite(page, /\/programs\/\d+\/items\/\d+$/);
    await field.press('Tab');
    return (await saved).status();
}

/** Entfernt den Punkt über die offene Zeile; die Seite lädt dabei nicht neu. */
export async function removeItem(page, title) {
    const item = await openItem(page, title);
    const itemId = await item.getAttribute('data-item-id');
    const removed = itemWrite(page, /\/programs\/\d+\/items\/\d+\/delete$/);
    await item.locator('[data-item-delete] button').click();
    expect((await removed).status()).toBe(200);
    // Die Zeile verschwindet erst nach der Antwort (siehe awaitCreatedItem).
    await expect(page.locator(`.program-item[data-item-id="${itemId}"]`)).toHaveCount(0);
}

/**
 * Schiebt den Punkt mit diesem Titel per Knopf in der offenen Zeile eine Stelle nach
 * oben. Gewartet wird auf "Reihenfolge gespeichert"; danach lädt der Baustein neu,
 * damit die folgende Prüfung den Stand des Servers sieht.
 */
export async function moveItemUp(page, title) {
    const item = await openItem(page, title);
    await item.locator('[data-move="up"]').click();
    await expect(page.locator('[data-reorder-status]')).toHaveText('Reihenfolge gespeichert');
    await page.reload();
    await expect(page.locator('.program-item').first()).toBeVisible();
}
