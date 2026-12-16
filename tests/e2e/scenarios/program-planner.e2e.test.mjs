import { test, expect } from '@playwright/test';
import { CHANGEOVER, GUEST_SONG, PROGRAM_EVENT, PROGRAM_PROJECT, PROGRAM_SONGS } from '../data/programs.mjs';
import { createProject } from '../steps/projects.mjs';
import { createEvent, findEventId } from '../steps/events.mjs';
import {
    addProgramItem,
    createProgramWithAllSongs,
    createSongInProject,
    moveItemUp,
    openAddItemForm,
    programItemTitles,
    programsModuleEnabled,
} from '../steps/programs.mjs';

// Programmplaner: ein Konzert mit Gastchor planen - Projektlieder übernehmen, ein Lied des
// Gastchors und einen Umbau ergänzen, umsortieren und die Ausgabe fürs Programmheft prüfen.

test('Programmplaner: Konzert mit Gastchor planen und Programmheft ausgeben', async ({ page }) => {
    test.setTimeout(180_000);
    test.skip(!(await programsModuleEnabled(page)), 'FEATURE_PROGRAMS ist in dieser Umgebung aus.');

    await test.step('Projekt mit zwei Liedern, eines ohne Dauer', async () => {
        await createProject(page, PROGRAM_PROJECT);
        for (const song of PROGRAM_SONGS) {
            await createSongInProject(page, song, PROGRAM_PROJECT.name);
        }
    });

    const eventId = await test.step('Konzerttermin anlegen', async () => {
        await createEvent(page, PROGRAM_EVENT);
        return findEventId(page, PROGRAM_EVENT.title);
    });

    const programId = await test.step('Programm mit allen Projektliedern anlegen', async () => {
        const id = await createProgramWithAllSongs(page, eventId, PROGRAM_PROJECT.name);
        expect(await programItemTitles(page)).toEqual(PROGRAM_SONGS.map((song) => song.title));
        await expect(page.locator('.program-item-start').first()).toHaveText('19:30');
        await expect(page.locator('.program-item', { hasText: PROGRAM_SONGS[1].title }))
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

        await expect(page.locator('.program-item', { hasText: CHANGEOVER.title }))
            .toContainText('nicht im Programmheft');
        await expect(page.locator('[data-program-total]')).toContainText('1 Punkt ohne Dauer');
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
