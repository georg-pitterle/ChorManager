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
    addProgramItem,
    createProgramWithAllSongs,
    createSongInProject,
    moveItemUp,
    openAddItemForm,
    programItem,
    programItemTitles,
    programsModuleEnabled,
} from '../steps/programs.mjs';

// Programmplaner: ein Konzert mit Gastchor planen - Projektlieder übernehmen, ein Lied des
// Gastchors und einen Umbau ergänzen, umsortieren und die Ausgabe fürs Programmheft prüfen.

test('Programmplaner: Konzert mit Gastchor planen und Programmheft ausgeben', async ({ page }) => {
    test.setTimeout(180_000);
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
        expect(await programItemTitles(page)).toEqual(PROGRAM_SONGS.map((song) => song.title));
        await expect(page.locator('.program-item-start').first()).toHaveText('19:30');
        await expect(programItem(page, PROGRAM_SONGS[1].title))
            .toContainText('Dauer fehlt');
        return id;
    });

    await test.step('Lied des Gastchors und Umbau ergänzen', async () => {
        await addProgramItem(page, { typeLabel: 'Lied (extern)', ...GUEST_SONG });
        // Ein Umbau geht per Vorgabe nicht ins Programmheft.
        await openAddItemForm(page);
        await page.locator('#new-item-type').selectOption({ label: 'Umbau' });
        await expect(page.locator('#new-item-booklet')).not.toBeChecked();
        await addProgramItem(page, { typeLabel: 'Umbau', ...CHANGEOVER });

        await expect(programItem(page, CHANGEOVER.title))
            .toContainText('nicht im Programmheft');
        await expect(page.locator('[data-program-total]')).toContainText('1 Punkt ohne Dauer');
        // Hinter dem Lied ohne Dauer sind die Uhrzeiten nur geschätzt.
        await expect(programItem(page, GUEST_SONG.title).locator('.program-item-start'))
            .toHaveText('≈ 19:34');
    });

    await test.step('Umbau vor das Gastchor-Lied schieben', async () => {
        await moveItemUp(page, CHANGEOVER.title);
        expect(await programItemTitles(page)).toEqual([
            PROGRAM_SONGS[0].title,
            PROGRAM_SONGS[1].title,
            CHANGEOVER.title,
            GUEST_SONG.title,
        ]);
    });

    await test.step('Liedlänge im Planer nachtragen, sie landet im Repertoire', async () => {
        const item = programItem(page, PROGRAM_SONGS[1].title);
        const itemId = await item.getAttribute('data-item-id');
        await item.locator('[data-edit-toggle]').click();
        const duration = page.locator(`#item-${itemId}-duration`);
        await expect(duration).toBeVisible();
        await duration.fill(SHENANDOAH_DURATION);
        await item.locator('button[type="submit"]', { hasText: 'Speichern' }).click();
        await page.waitForURL(`**/programs/${programId}`);

        await expect(page.locator('[data-program-total]')).not.toContainText('ohne Dauer');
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
