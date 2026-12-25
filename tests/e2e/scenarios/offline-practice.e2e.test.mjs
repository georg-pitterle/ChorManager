import { test, expect } from '@playwright/test';
import {
    OFFLINE_MEMBER, OFFLINE_MEMBER_PASSWORD, OFFLINE_PROJECT, OFFLINE_SONG, pdfFile,
} from '../data/offlinePractice.mjs';
import { midiFile, mp3File } from '../data/rehearsalPlayers.mjs';
import { login } from '../steps/auth.mjs';
import { setMemberPassword } from '../steps/authz.mjs';
import { newBrowserContext } from '../steps/browser.mjs';
import { createMember } from '../steps/members.mjs';
import { offlineCaches, offlineFile, openOfflinePanel } from '../steps/offlinePractice.mjs';
import { addProjectMember, createProject } from '../steps/projects.mjs';
import { createSongWithFiles, playerState } from '../steps/rehearsalMaterial.mjs';

// "Offline üben": Probenmaterial aufs Gerät laden, ohne Netz benutzen, beim Abmelden räumen.

test('Offline üben: speichern, ohne Netz Noten und Abspieler nutzen, Abmelden räumt auf', async ({ page, browser }) => {
    test.setTimeout(180_000);

    await test.step('Mitglied, Projekt und Lied mit Noten, MP3 und MIDI', async () => {
        await createMember(page, OFFLINE_MEMBER);
        setMemberPassword(OFFLINE_MEMBER.email, OFFLINE_MEMBER_PASSWORD);
        await createProject(page, OFFLINE_PROJECT);
        await addProjectMember(page, OFFLINE_PROJECT.name, OFFLINE_MEMBER.lastName);
        await createSongWithFiles(page, OFFLINE_SONG, OFFLINE_PROJECT.name, [
            { name: 'Partitur.pdf', mimeType: 'application/pdf', buffer: pdfFile() },
            { name: 'Sopran.mp3', mimeType: 'audio/mpeg', buffer: mp3File() },
            { name: 'Begleitung.mid', mimeType: 'audio/midi', buffer: midiFile() },
        ]);
    });

    const context = await newBrowserContext(browser);
    try {
        // Der Kontext erbt die Admin-Sitzung aus der Config.
        await context.clearCookies();
        const memberPage = await context.newPage();
        await login(memberPage, { email: OFFLINE_MEMBER.email, password: OFFLINE_MEMBER_PASSWORD });

        await test.step('Auswahl zeigt die Dateiarten, Speichern lädt alles', async () => {
            const panel = await openOfflinePanel(memberPage, OFFLINE_PROJECT.name);
            await panel.getByRole('button', { name: 'Offline verfügbar machen' }).click();
            const choice = panel.locator('[data-offline-choice]');
            await expect(choice.locator('input:checked')).toHaveCount(3);
            await choice.getByRole('button', { name: 'Speichern' }).click();
            await expect(panel.locator('[data-offline-label]')).toHaveText(/^Offline · /, { timeout: 60_000 });
            await expect(panel.locator('[data-offline-label]')).toHaveAttribute('aria-live', 'polite');
        });

        await test.step('Mit Netz kommt das Dashboard weiterhin vom Server', async () => {
            await memberPage.goto('/dashboard');
            await expect(memberPage.locator('.app-topbar')).toBeVisible();
        });

        await context.setOffline(true);

        await test.step('Ohne Netz erscheint die Offline-Seite, die Noten lassen sich öffnen', async () => {
            await memberPage.goto('/dashboard');
            await expect(memberPage.getByRole('heading', { name: 'Offline üben' })).toBeVisible();
            const row = await offlineFile(memberPage, OFFLINE_PROJECT.name, 'Partitur');
            await row.getByRole('button', { name: 'Vorschau' }).click();
            await expect(memberPage.locator('.attachment-preview-pdf-page').first()).toBeVisible();
            await memberPage.locator('#attachmentPreviewModal .btn-close').click();
            await expect(memberPage.locator('#attachmentPreviewModal')).toBeHidden();
        });

        await test.step('Ohne Netz: Übe-Audio spielt und lässt sich spulen', async () => {
            const row = await offlineFile(memberPage, OFFLINE_PROJECT.name, 'Sopran');
            const toggle = row.locator('[data-player-toggle]');
            await toggle.click();
            await expect(toggle).toHaveAttribute('aria-expanded', 'true');
            const player = row.locator('audio-player');
            await expect.poll(async () => (await playerState(player)).time, { timeout: 15_000 }).toBeGreaterThan(0.2);
            await player.locator('.media-player__seek').evaluate((seek) => {
                seek.value = '6';
                seek.dispatchEvent(new Event('input', { bubbles: true }));
                seek.dispatchEvent(new Event('change', { bubbles: true }));
            });
            await expect.poll(async () => (await playerState(player)).time).toBeGreaterThan(5.9);
            await toggle.click();
        });

        await test.step('Ohne Netz: MIDI spielt', async () => {
            const row = await offlineFile(memberPage, OFFLINE_PROJECT.name, 'Begleitung');
            await row.locator('[data-player-toggle]').click();
            const player = row.locator('midi-player');
            await expect.poll(async () => (await playerState(player)).time, { timeout: 15_000 }).toBeGreaterThan(0.3);
        });

        await context.setOffline(false);

        await test.step('Wieder online: Abmelden räumt das Gerät', async () => {
            await memberPage.getByRole('link', { name: 'Erneut verbinden' }).click();
            await expect(memberPage.locator('.app-topbar')).toBeVisible();
            expect(await offlineCaches(memberPage)).not.toEqual([]);
            await memberPage.locator('form[action="/logout"]').evaluate((form) => form.requestSubmit());
            await memberPage.waitForURL(/\/login/);
            await expect.poll(() => offlineCaches(memberPage)).toEqual([]);

            await memberPage.goto('/offline');
            await expect(memberPage.locator('[data-offline-empty]')).toBeVisible();
        });
    } finally {
        await context.close();
    }
});
