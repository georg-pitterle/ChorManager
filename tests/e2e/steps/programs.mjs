import { expect } from '@playwright/test';

// Bausteine für den Programmplaner. Selektoren aus templates/songs/create.twig und
// templates/songs/detail.twig (Lied anlegen, Projekt zuordnen), templates/programs/create.twig
// (Programm anlegen: #program-project, Radios name="start") und templates/programs/_item_form.twig
// (Punktformular, Felder mit Präfix "new-item-").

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

/** Klappt das Formular "Punkt hinzufügen" am Ende des Ablaufs auf (show.twig, details.program-add). */
export async function openAddItemForm(page) {
    const add = page.locator('details.program-add');
    if ((await add.getAttribute('open')) === null) {
        await add.locator('summary').click();
    }
    return add.locator('form');
}

/** Fügt über das Formular "Punkt hinzufügen" einen Punkt hinzu. */
export async function addProgramItem(page, { typeLabel, title, composer, performers, duration, notes }) {
    const form = await openAddItemForm(page);
    await form.locator('#new-item-type').selectOption({ label: typeLabel });
    if (title !== undefined) {
        await form.locator('#new-item-title').fill(title);
    }
    if (composer !== undefined) {
        await form.locator('#new-item-composer').fill(composer);
    }
    if (performers !== undefined) {
        await form.locator('#new-item-performers').fill(performers);
    }
    if (duration !== undefined) {
        await form.locator('#new-item-duration').fill(duration);
    }
    if (notes !== undefined) {
        await form.locator('#new-item-notes').fill(notes);
    }
    await form.locator('button[type="submit"]').click();
    await page.waitForURL(/\/programs\/\d+$/);
}

/**
 * Der Programmpunkt mit genau diesem Titel. Über den Titel, nicht über hasText auf der
 * ganzen Zeile: Die Liedauswahl im Editor jedes Punkts nennt alle Projektlieder.
 */
export function programItem(page, title) {
    return page.locator('.program-item', {
        has: page.locator('.program-item-name', { hasText: new RegExp(`^${title}$`) }),
    });
}

/** Titel der Programmpunkte in der angezeigten Reihenfolge. */
export async function programItemTitles(page) {
    return page.locator('.program-item .program-item-name').allTextContents();
}

/**
 * Schiebt den Punkt mit diesem Titel per Knopf eine Stelle nach oben. Die Seite lädt
 * dabei nicht neu; gewartet wird auf die Meldung "Reihenfolge gespeichert", danach
 * lädt der Baustein selbst neu, damit die folgende Prüfung den Stand des Servers sieht.
 */
export async function moveItemUp(page, title) {
    const item = programItem(page, title);
    await item.locator('[data-move="up"]').click();
    await expect(page.locator('[data-reorder-status]')).toHaveText('Reihenfolge gespeichert');
    await page.reload();
    await expect(page.locator('.program-item').first()).toBeVisible();
}
