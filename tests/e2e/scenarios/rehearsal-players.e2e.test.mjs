import { test, expect } from '@playwright/test';
import { ADMIN } from '../data/fixtures.mjs';
import { PLAYER_PROJECT, PLAYER_SONG, midiFile, mp3File } from '../data/rehearsalPlayers.mjs';
import { addProjectMember, createProject } from '../steps/projects.mjs';
import { createSongWithFiles, openPlayer, playerState } from '../steps/rehearsalMaterial.mjs';

// Probenmaterial: Übe-Audio und MIDI-Begleitung spielen über dieselbe Bedienleiste
// (public/js/media-player.js). Sie ersetzt html-midi-player samt @magenta/music und
// den Abspieler des Browsers.

// Ohne Service Worker: Er beantwortet Anhänge selbst (public/sw.js, answerAttachment), und
// was er lädt, sieht page.route nicht - die verzögerte und die fehlende Datei unten kämen
// nie beim Abspieler an. Mit Service Worker spielt offline-practice.e2e.test.mjs.
test.use({ serviceWorkers: 'block' });

test('Probenmaterial: MIDI und Übe-Audio abspielen, Tempo wählen, nur einer spielt', async ({ page }) => {
    test.setTimeout(120_000);

    await test.step('Projekt mit Lied, MP3 und MIDI', async () => {
        await createProject(page, PLAYER_PROJECT);
        await addProjectMember(page, PLAYER_PROJECT.name, ADMIN.lastName);
        await createSongWithFiles(page, PLAYER_SONG, PLAYER_PROJECT.name, [
            { name: 'Sopran.mp3', mimeType: 'audio/mpeg', buffer: mp3File() },
            { name: 'Begleitung.mid', mimeType: 'audio/midi', buffer: midiFile() },
        ]);
    });

    await page.goto('/downloads');

    const midi = await test.step('MIDI: "Anhören" lädt die Datei und spielt los', async () => {
        const opened = await openPlayer(page, PLAYER_PROJECT.name, 'Begleitung');
        await expect.poll(async () => (await playerState(opened.player)).time, { timeout: 15_000 })
            .toBeGreaterThan(0.5);
        const state = await playerState(opened.player);
        expect(state.playing).toBe(true);
        expect(state.duration).toBeCloseTo(19.2, 1);
        await expect(opened.player.locator('.media-player__time')).toContainText('/ 0:19');
        await expect(opened.toggle).toHaveAttribute('aria-expanded', 'true');
        return opened;
    });

    await test.step('MIDI: halbes Tempo lässt die Zeit halb so schnell laufen', async () => {
        await midi.player.locator('.media-player__rate').selectOption('0.5');
        const before = (await playerState(midi.player)).time;
        await page.waitForTimeout(2000);
        const gained = (await playerState(midi.player)).time - before;
        expect(gained).toBeGreaterThan(0.6);
        expect(gained).toBeLessThan(1.4);
    });

    await test.step('Übe-Audio startet und hält die MIDI-Begleitung an', async () => {
        const audio = await openPlayer(page, PLAYER_PROJECT.name, 'Sopran');
        await expect.poll(async () => (await playerState(audio.player)).time, { timeout: 15_000 })
            .toBeGreaterThan(0.3);
        expect((await playerState(midi.player)).playing).toBe(false);
        await expect(midi.toggle).toHaveAttribute('aria-expanded', 'false');

        // Dieselbe Bedienleiste wie beim MIDI-Player.
        for (const part of ['.media-player__play', '.media-player__seek', '.media-player__mute', '.media-player__rate']) {
            await expect(audio.player.locator(part)).toHaveCount(1);
        }

        await audio.toggle.click();
        expect((await playerState(audio.player)).playing).toBe(false);
    });

    await test.step('Übe-Audio: Pause von außen (Sperrbildschirm, Kopfhörer) stellt die Leiste um', async () => {
        const audio = await openPlayer(page, PLAYER_PROJECT.name, 'Sopran');
        await expect.poll(async () => (await playerState(audio.player)).playing).toBe(true);
        await audio.player.evaluate((element) => element.querySelector('audio').pause());
        await expect.poll(async () => (await playerState(audio.player)).playing).toBe(false);
        await expect(audio.player.locator('.media-player__play')).toHaveAttribute('aria-label', 'Abspielen');
        await audio.toggle.click();
    });

    await test.step('MIDI: kurz vor Schluss springen, am Ende stehen bleiben, dann von vorn', async () => {
        const opened = await openPlayer(page, PLAYER_PROJECT.name, 'Begleitung');
        await expect.poll(async () => (await playerState(opened.player)).playing).toBe(true);
        await opened.player.locator('.media-player__rate').selectOption('1.5');
        await opened.player.locator('.media-player__seek').evaluate((seek) => {
            seek.value = '18.6';
            seek.dispatchEvent(new Event('input', { bubbles: true }));
            seek.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await expect.poll(async () => (await playerState(opened.player)).playing, { timeout: 5_000 }).toBe(false);
        expect((await playerState(opened.player)).time).toBeCloseTo(19.2, 1);

        await opened.player.locator('.media-player__play').click();
        await expect.poll(async () => (await playerState(opened.player)).time).toBeGreaterThan(0.2);
        const restarted = await playerState(opened.player);
        expect(restarted.playing).toBe(true);
        expect(restarted.time).toBeLessThan(5);
        await opened.toggle.click();
    });

    await test.step('MIDI: "Stopp" während des Ladens verhindert das spätere Losspielen', async () => {
        await page.goto('/downloads');
        const midiSrc = await page.locator('midi-player').first().getAttribute('src');
        await page.route(`**${midiSrc}`, async (route) => {
            await new Promise((resolve) => setTimeout(resolve, 2000));
            await route.continue();
        });
        const opened = await openPlayer(page, PLAYER_PROJECT.name, 'Begleitung');
        await opened.toggle.click();
        await page.waitForTimeout(3000);
        expect((await playerState(opened.player)).playing).toBe(false);
        await page.unroute(`**${midiSrc}`);
    });

    await test.step('Fehler: Lässt sich die Datei nicht laden, steht ein Hinweis da', async () => {
        await page.goto('/downloads');
        const midiSrc = await page.locator('midi-player').first().getAttribute('src');
        await page.route(`**${midiSrc}`, (route) => route.fulfill({ status: 404, body: '' }));
        const opened = await openPlayer(page, PLAYER_PROJECT.name, 'Begleitung');
        await expect(opened.player.locator('.media-player')).toHaveClass(/is-error/);
        await expect(opened.player.locator('xpath=..').locator('.media-player-fallback')).toBeVisible();
        await page.unroute(`**${midiSrc}`);
    });
});
