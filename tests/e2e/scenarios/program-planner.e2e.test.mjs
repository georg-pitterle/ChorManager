import { test, expect } from '@playwright/test';
import {
    CHANGEOVER,
    GUEST_SONG,
    PROGRAM_EVENT,
    PROGRAM_PROJECT,
    PROGRAM_SONGS,
    SHENANDOAH_DURATION,
} from '../data/programs.mjs';
import { createProject } from '../steps/projects.mjs';
import { createEvent, findEventId } from '../steps/events.mjs';
import {
    createProgramWithAllSongs,
    closePalette,
    createSongInProject,
    fillAndLeave,
    insertFromPalette,
    moveItemUp,
    openItem,
    openPalette,
    programItem,
    programItemTitles,
    programsModuleEnabled,
    removeItem,
} from '../steps/programs.mjs';

// Programmplaner: ein Konzert mit Gastchor planen - Projektlieder übernehmen, aus der Palette
// einfügen, in der Zeile bearbeiten (automatisch gespeichert), entfernen und zurückholen,
// umsortieren und die Ausgabe fürs Programmheft prüfen. Läuft auch mit E2E_VIEWPORT=mobile:
// Dann liegt die Palette in der Leiste unten und klappt erst auf.

const [ABENDLIED, SHENANDOAH] = PROGRAM_SONGS;

test('Programmplaner: Konzert mit Gastchor planen und Programmheft ausgeben', async ({ page }) => {
    test.setTimeout(240_000);
    test.skip(!(await programsModuleEnabled(page)), 'FEATURE_PROGRAMS ist in dieser Umgebung aus.');

    const songIds = await test.step('Projekt mit zwei Liedern, eines ohne Dauer', async () => {
        await createProject(page, PROGRAM_PROJECT);
        const ids = [];
        for (const song of PROGRAM_SONGS) {
            ids.push(await createSongInProject(page, song, PROGRAM_PROJECT.name));
        }
        return ids;
    });

    const eventId = await test.step('Konzerttermin anlegen', async () => {
        await createEvent(page, PROGRAM_EVENT);
        return findEventId(page, PROGRAM_EVENT.title);
    });

    const programId = await test.step('Programm mit allen Projektliedern anlegen', async () => {
        const id = await createProgramWithAllSongs(page, eventId, PROGRAM_PROJECT.name);
        expect(await programItemTitles(page)).toEqual([ABENDLIED.title, SHENANDOAH.title]);
        await expect(page.locator('.program-item-start').first()).toHaveText('19:30');
        await expect(programItem(page, SHENANDOAH.title)).toContainText('Dauer fehlt');
        await expect(page.locator('[data-program-total]')).toContainText('Ende ≈ 19:34 · Termin bis 21:30');
        await openPalette(page);
        await expect(page.locator('[data-palette-songs-done]')).toBeVisible();
        await closePalette(page);
        return id;
    });

    await test.step('Entfernen ohne Rückfrage, Rückgängig holt den Punkt an dieselbe Stelle', async () => {
        await removeItem(page, ABENDLIED.title);
        expect(await programItemTitles(page)).toEqual([SHENANDOAH.title]);
        await openPalette(page);
        await expect(page.locator(`[data-palette-song="${songIds[0]}"]`)).toBeVisible();
        await closePalette(page);

        const restored = page.waitForResponse((response) => response.url().endsWith(`/programs/${programId}/items`));
        await page.locator('[data-program-undo] button', { hasText: 'Rückgängig' }).click();
        expect((await restored).status()).toBe(201);
        expect(await programItemTitles(page)).toEqual([ABENDLIED.title, SHENANDOAH.title]);
        await expect(page.locator(`[data-palette-song="${songIds[0]}"]`)).toBeHidden();
    });

    await test.step('Projektlied aus der Palette an Stelle 1 einfügen', async () => {
        await removeItem(page, SHENANDOAH.title);
        await insertFromPalette(page, { songId: songIds[1] }, 1);
        expect(await programItemTitles(page)).toEqual([SHENANDOAH.title, ABENDLIED.title]);
        await expect(page.locator(`[data-palette-song="${songIds[1]}"]`)).toBeHidden();
    });

    await test.step('Lied des Gastchors: ohne Titel nichts gespeichert, mit Titel schon', async () => {
        await insertFromPalette(page, { type: 'external_song' }, 3, { draft: true });
        const draftTitle = page.locator('.program-item--draft input');
        await expect(draftTitle).toBeFocused();
        await draftTitle.press('Tab');
        await expect(page.locator('.program-item[data-item-id]')).toHaveCount(2);

        const created = page.waitForResponse((response) => response.url().endsWith(`/programs/${programId}/items`));
        await draftTitle.fill(GUEST_SONG.title);
        await draftTitle.press('Enter');
        expect((await created).status()).toBe(201);

        const item = await openItem(page, GUEST_SONG.title);
        const itemId = await item.getAttribute('data-item-id');
        expect(await fillAndLeave(page, page.locator(`#item-${itemId}-composer`), GUEST_SONG.composer)).toBe(200);
        expect(await fillAndLeave(page, page.locator(`#item-${itemId}-duration`), GUEST_SONG.duration)).toBe(200);
        expect(await fillAndLeave(page, page.locator(`#item-${itemId}-performers`), GUEST_SONG.performers))
            .toBe(200);

        await page.reload();
        expect(await programItemTitles(page)).toEqual([SHENANDOAH.title, ABENDLIED.title, GUEST_SONG.title]);
        await expect(programItem(page, GUEST_SONG.title)).toContainText(GUEST_SONG.composer);
    });

    await test.step('Pause zwischen die Lieder: Trenner mit Teilsumme', async () => {
        await insertFromPalette(page, { type: 'break' }, 2);
        const pause = programItem(page, 'Pause');
        await expect(pause.locator('[data-part-total]')).toHaveText('1. Teil · ≈ 0 min');
        await expect(page.locator('[data-program-final-part]')).toHaveText('2. Teil · 8 min');

        const pauseId = await pause.getAttribute('data-item-id');
        expect(await fillAndLeave(page, page.locator(`#item-${pauseId}-duration`), '20')).toBe(200);
        await expect(pause).toContainText('Pause · 20 min');
    });

    await test.step('Umbau ergänzen und vor das Gastchor-Lied schieben', async () => {
        await insertFromPalette(page, { type: 'changeover' }, 5);
        const item = page.locator('.program-item[data-item-id]').last();
        const itemId = await item.getAttribute('data-item-id');
        // Ein Umbau geht per Vorgabe nicht ins Programmheft.
        await expect(page.locator(`#item-${itemId}-booklet`)).not.toBeChecked();
        expect(await fillAndLeave(page, page.locator(`#item-${itemId}-title`), CHANGEOVER.title)).toBe(200);
        expect(await fillAndLeave(page, page.locator(`#item-${itemId}-duration`), CHANGEOVER.duration)).toBe(200);
        expect(await fillAndLeave(page, page.locator(`#item-${itemId}-notes`), CHANGEOVER.notes)).toBe(200);
        await expect(programItem(page, CHANGEOVER.title)).toContainText('nicht im Programmheft');

        await moveItemUp(page, CHANGEOVER.title);
        expect(await programItemTitles(page)).toEqual([
            SHENANDOAH.title,
            'Pause',
            ABENDLIED.title,
            CHANGEOVER.title,
            GUEST_SONG.title,
        ]);
    });

    await test.step('Falsche Dauer: Feld rot, der Wert bleibt stehen', async () => {
        const item = await openItem(page, GUEST_SONG.title);
        const itemId = await item.getAttribute('data-item-id');
        const duration = page.locator(`#item-${itemId}-duration`);
        expect(await fillAndLeave(page, duration, 'abc')).toBe(422);
        await expect(duration).toHaveClass(/is-invalid/);
        await expect(duration).toHaveValue('abc');
        await expect(item.locator('[data-field-error]')).toContainText('Minuten:Sekunden');

        // Mit Prüffehler bleibt die Zeile offen - weder "Fertig" noch eine andere Zeile klappt sie zu.
        await item.locator('[data-editor-close]').click();
        await expect(item.locator('.program-item-editor')).toHaveJSProperty('open', true);
        await programItem(page, ABENDLIED.title).locator('.program-item-main').click();
        await expect(item.locator('.program-item-editor')).toHaveJSProperty('open', true);
        await expect(duration).toBeFocused();
    });

    await test.step('Fehler beim Einfügen: nichts geht verloren, nichts gilt fälschlich als erledigt', async () => {
        await page.reload();
        const count = await page.locator('.program-item[data-item-id]').count();
        const creates = [];
        page.on('request', (request) => {
            if (request.method() === 'POST' && /\/programs\/\d+\/items$/.test(new URL(request.url()).pathname)) {
                creates.push(request);
            }
        });

        // Verwerfen mit getipptem Titel legt nichts an.
        await insertFromPalette(page, { type: 'other' }, 1, { draft: true });
        await page.locator('.program-item--draft input').fill('Verworfen');
        await page.locator('[data-draft-cancel]').click();
        await expect(page.locator('.program-item--draft')).toHaveCount(0);
        await page.reload();
        await expect(page.locator('.program-item[data-item-id]')).toHaveCount(count);
        expect(creates).toHaveLength(0);

        // Ohne Verbindung bleibt der Entwurf mit seinem Titel stehen und lässt sich erneut senden.
        await page.route('**/programs/*/items', (route) => route.abort(), { times: 1 });
        await insertFromPalette(page, { type: 'other' }, 1, { draft: true });
        const draftTitle = page.locator('.program-item--draft input');
        await draftTitle.fill('Blumen für die Solistin');
        await draftTitle.press('Enter');
        await expect(page.locator('.program-item--draft')).toContainText('Nicht gespeichert');
        await expect(draftTitle).toHaveValue('Blumen für die Solistin');
        const created = page.waitForResponse((response) => response.url().endsWith(`/programs/${programId}/items`));
        await draftTitle.press('Enter');
        expect((await created).status()).toBe(201);
        await expect(programItem(page, 'Blumen für die Solistin')).toHaveCount(1);
        // Nach dem Titel geht es bei Sonstiges mit der Dauer weiter.
        const flowers = programItem(page, 'Blumen für die Solistin');
        const flowersDuration = page.locator(`#item-${await flowers.getAttribute('data-item-id')}-duration`);
        await expect(flowersDuration).toBeFocused();
        expect(await fillAndLeave(page, flowersDuration, '1')).toBe(200);

        // Eine Abweisung steht als Fehler da, nicht in der Statuszeile mit Häkchen.
        const message = 'Dieses Lied ist dem Projekt nicht zugeordnet.';
        await page.route('**/programs/*/items', (route) => route.fulfill({
            status: 422,
            contentType: 'application/json',
            body: JSON.stringify({ field: 'song_id', message }),
        }), { times: 1 });
        await insertFromPalette(page, { type: 'break' }, 1, { wait: false });
        await expect(page.locator('[data-program-error]')).toHaveText(message);
        await expect(page.locator('[data-reorder-status]')).not.toContainText(message);
    });

    await test.step('Liedlänge im Planer nachtragen, sie landet im Repertoire', async () => {
        await page.reload();
        const item = await openItem(page, SHENANDOAH.title);
        const itemId = await item.getAttribute('data-item-id');
        expect(await fillAndLeave(page, page.locator(`#item-${itemId}-duration`), SHENANDOAH_DURATION)).toBe(200);

        await page.reload();
        await expect(page.locator('[data-program-gap-note]')).toBeHidden();
        await expect(page.locator('.program-item-start.is-estimated')).toHaveCount(0);

        await page.goto(`/song-library/${songIds[1]}`);
        await expect(page.locator('#duration')).toHaveValue(SHENANDOAH_DURATION);
        await page.goto(`/programs/${programId}`);
    });

    await test.step('Programmheft: ohne Umbau, mit Gastchor; PDFs werden ausgeliefert', async () => {
        const bookletText = await page.locator('#program-booklet-text').inputValue();
        expect(bookletText).toContain(`${GUEST_SONG.title} – ${GUEST_SONG.composer}`);
        expect(bookletText).toContain(GUEST_SONG.performers);
        expect(bookletText).not.toContain(CHANGEOVER.title);
        expect(bookletText).not.toContain(CHANGEOVER.notes);

        for (const kind of ['planning', 'booklet']) {
            const response = await page.request.get(`/programs/${programId}/${kind}.pdf`);
            expect(response.status()).toBe(200);
            expect(response.headers()['content-type']).toBe('application/pdf');
        }
    });
});
