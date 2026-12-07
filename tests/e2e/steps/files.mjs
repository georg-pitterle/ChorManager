import { expect } from '@playwright/test';

// Bausteine der Dateiablage. Verifizierte Selektoren:
//  - templates/files/index.twig: Knopf [data-bs-target="#filesCreateRootModal"], Modal
//    #filesCreateRootModal mit Feld #filesRootName, Formular POST /files/roots. Danach leitet
//    FileFolderController::createRoot auf den neuen Ordner /files/folders/{id} weiter.
//  - templates/files/folder.twig: Knopf [data-bs-target="#filesNewFolderModal"] (Neuer Ordner),
//    Aktionsmenü .dropdown-toggle "Ordner" mit Eintrag [data-bs-target="#filesSharesModal"] (Freigaben).
//  - templates/files/partials/folder_modals.twig: #filesNewFolderModal mit #filesNewFolderName,
//    #filesSharesModal mit den Zielgruppen-Zeilen aus partials/audience/filter_rows.twig.
//  - templates/partials/audience/filter_row.twig: [data-audience-add] legt eine aufgeklappte
//    Zeile an; Stufe über select[name$="[level]"], Mitglied über das von Tom Select ersetzte
//    select[data-audience-condition="user"] (Suchfeld "<select-id>-ts-control").

/**
 * Legt einen Teamordner an und gibt seine Kennung zurück.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string} name
 * @returns {Promise<number>}
 */
export async function createTeamFolder(page, name) {
    await page.goto('/files');
    await page.click('[data-bs-target="#filesCreateRootModal"]');
    const modal = page.locator('#filesCreateRootModal');
    await modal.waitFor({ state: 'visible' });
    await modal.locator('#filesRootName').fill(name);
    await modal.locator('button[type="submit"]').click();
    await page.waitForURL(/\/files\/folders\/\d+$/);

    return folderIdFromUrl(page.url());
}

/**
 * Legt im Ordner `parentId` einen Unterordner an und gibt dessen Kennung zurück.
 *
 * @param {import('@playwright/test').Page} page
 * @param {number} parentId
 * @param {string} name
 * @returns {Promise<number>}
 */
export async function createSubfolder(page, parentId, name) {
    await page.goto(`/files/folders/${parentId}`);
    await page.click('[data-bs-target="#filesNewFolderModal"]');
    const modal = page.locator('#filesNewFolderModal');
    await modal.waitFor({ state: 'visible' });
    await modal.locator('#filesNewFolderName').fill(name);
    await modal.locator('button[type="submit"]').click();
    await page.waitForURL(`**/files/folders/${parentId}`);

    const link = page.locator('a[href^="/files/folders/"]', { hasText: name }).first();
    return folderIdFromUrl(await link.getAttribute('href'));
}

/**
 * Gibt einen Ordner an ein einzelnes Mitglied frei.
 *
 * @param {import('@playwright/test').Page} page
 * @param {number} folderId
 * @param {{ memberLabel: string, levelLabel: string }} share
 *        `memberLabel` ist ein Teilstring des angezeigten Namens (z. B. der Nachname),
 *        `levelLabel` die Stufe wie im Auswahlfeld ("Lesen", "Hochladen", ...).
 */
export async function shareFolderWithMember(page, folderId, { memberLabel, levelLabel }) {
    await page.goto(`/files/folders/${folderId}`);
    await page.locator('.dropdown-toggle', { hasText: 'Ordner' }).click();
    await page.click('[data-bs-target="#filesSharesModal"]');
    const modal = page.locator('#filesSharesModal');
    await modal.waitFor({ state: 'visible' });

    await modal.locator('[data-audience-add]').click();
    const row = modal.locator('[data-audience-row]').last();
    await row.locator('select[name$="[level]"]').selectOption({ label: levelLabel });

    const selectId = await row.locator('select[data-audience-condition="user"]').getAttribute('id');
    const search = modal.locator(`#${selectId}-ts-control`);
    await search.click();
    await search.pressSequentially(memberLabel);
    await modal.locator(`#${selectId}-ts-dropdown .option`, { hasText: memberLabel }).first().click();
    await expect(row.locator('.ts-control .item', { hasText: memberLabel })).toBeVisible();
    // Liste über einen Klick auf den Titel schließen - Escape würde das ganze Modal schließen.
    await modal.locator('.modal-title').first().click();

    await modal.locator('button[type="submit"]', { hasText: 'Speichern' }).click();
    await page.waitForURL(`**/files/folders/${folderId}`);
}

function folderIdFromUrl(url) {
    const match = /\/files\/folders\/(\d+)/.exec(url ?? '');
    if (!match) {
        throw new Error(`Keine Ordner-Kennung in "${url}" gefunden.`);
    }
    return Number(match[1]);
}
