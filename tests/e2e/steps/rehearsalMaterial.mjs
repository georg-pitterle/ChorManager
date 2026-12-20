// Probenmaterial: Lied mit Dateien anlegen und die Abspieler auf /downloads bedienen.
//
// Verifizierte Selektoren:
//  - templates/songs/create.twig: #title, #composer, #duration, #attachments (name="attachments[]"),
//    Absenden "Lied anlegen"
//  - templates/songs/detail.twig: form[action="/song-library/assignments"] mit select[name="project_id"]
//  - templates/partials/downloads_project.twig: Knopf [data-player-toggle] mit aria-controls auf den
//    Abspieler-Container; darin <audio-player> bzw. <midi-player> (public/js/media-player.js)

/** Legt ein Lied mit Dateien an, ordnet es dem Projekt zu und liefert die Lied-ID. */
export async function createSongWithFiles(page, song, projectName, files) {
    await page.goto('/song-library/create');
    await page.locator('#title').fill(song.title);
    await page.locator('#composer').fill(song.composer);
    await page.locator('#duration').fill(song.duration);
    await page.locator('#attachments').setInputFiles(files);
    await page.locator('form button[type="submit"]', { hasText: 'Lied anlegen' }).click();
    await page.waitForURL(/\/song-library\/\d+$/);
    const songId = Number(page.url().split('/').pop());

    const assign = page.locator('form[action="/song-library/assignments"]');
    await assign.locator('select[name="project_id"]').selectOption({ label: projectName });
    await assign.locator('button[type="submit"]').click();
    await page.waitForURL(`**/song-library/${songId}`);

    return songId;
}

/**
 * Klappt Projekt und Dateigruppe auf und drückt "Anhören" an der Datei. Liefert
 * den Knopf und den Abspieler.
 */
export async function openPlayer(page, projectName, fileLabel) {
    const project = page.locator('.downloads-project', { hasText: projectName });
    const header = project.locator('.accordion-button');
    if ((await header.getAttribute('aria-expanded')) !== 'true') {
        await header.click();
    }

    const row = project.locator('.downloads-file', { hasText: fileLabel });
    // `has` sucht relativ zur Gruppe, darf also nicht wieder beim Projekt ansetzen.
    const group = project.locator('details.downloads-group', {
        has: page.locator('.downloads-file', { hasText: fileLabel }),
    });
    if ((await group.getAttribute('open')) === null) {
        await group.locator('summary').click();
    }

    const toggle = row.locator('[data-player-toggle]');
    await toggle.click();
    const player = row.locator('audio-player, midi-player');
    await player.waitFor({ state: 'visible' });

    return { toggle, player };
}

/** Zustand eines Abspielers: läuft er, Position in Sekunden, Dauer. */
export async function playerState(player) {
    return player.evaluate((element) => ({
        playing: element.playing,
        time: element.currentTime,
        duration: element.duration,
    }));
}
