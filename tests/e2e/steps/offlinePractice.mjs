// "Offline üben": Projekt unter Probenmaterial speichern und die Offline-Seite bedienen.
//
// Verifizierte Selektoren:
//  - templates/partials/downloads_offline_panel.twig: [data-offline-panel] mit Knöpfen
//    [data-offline-action], Auswahl [data-offline-choice], Zustand [data-offline-label]
//  - public/js/offline-page.js: .offline-project mit .downloads-file je Datei

/** Öffnet Probenmaterial, klappt das Projekt auf und liefert seinen Offline-Bereich. */
export async function openOfflinePanel(page, projectName) {
    await page.goto('/downloads');
    // Erst mit aktivem Service Worker gibt es später ohne Netz eine Seite.
    await page.evaluate(() => Promise.race([
        navigator.serviceWorker.ready.then(() => true),
        new Promise((resolve, reject) => {
            setTimeout(() => reject(new Error('Service Worker wurde nicht aktiv (Zertifikat?)')), 15_000);
        }),
    ]));
    const project = page.locator('.downloads-project', { hasText: projectName });
    const header = project.locator('.accordion-button');
    if ((await header.getAttribute('aria-expanded')) !== 'true') {
        await header.click();
    }
    const panel = project.locator('[data-offline-panel]');
    await panel.waitFor({ state: 'visible' });

    return panel;
}

/** Zeile einer Datei auf der Offline-Seite, mit aufgeklappter Gruppe. */
export async function offlineFile(page, projectName, fileLabel) {
    const project = page.locator('.offline-project', { hasText: projectName });
    await project.waitFor({ state: 'visible' });
    await project.locator('details').evaluateAll((groups) => {
        groups.forEach((group) => {
            group.open = true;
        });
    });

    return project.locator('.downloads-file', { hasText: fileLabel });
}

/** Namen der Speicher von "Offline üben", die auf dem Gerät liegen. */
export async function offlineCaches(page) {
    return page.evaluate(async () => (await caches.keys()).filter((name) => name.startsWith('chor-offline-')));
}
