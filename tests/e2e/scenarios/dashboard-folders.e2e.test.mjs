import { test, expect } from '@playwright/test';
import {
    FOLDER_MEMBER,
    FOLDER_MEMBER_PASSWORD,
    SHARED_ROOT,
    CLOSED_ROOT,
    SHARED_SUBFOLDER,
} from '../data/dashboardFolders.mjs';
import { createMember } from '../steps/members.mjs';
import { login } from '../steps/auth.mjs';
import { setMemberPassword } from '../steps/authz.mjs';
import { newBrowserContext } from '../steps/browser.mjs';
import { createTeamFolder, createSubfolder, shareFolderWithMember } from '../steps/files.mjs';

// "Deine Ordner" auf der Startseite: Der Admin legt Ordner an und gibt sie über die echte
// Freigabe-Oberfläche an ein Mitglied frei. Das Mitglied sieht auf der Startseite genau diese
// Ordner - den Teamordner mit "Lesen" und den tiefer liegenden Ordner mit Ort und "Hochladen",
// nicht aber den verschlossenen Teamordner darüber - und kommt per Klick in den Ordner.
test('Startseite: Mitglied sieht die für es freigegebenen Ordner', async ({ page, browser }) => {
    test.setTimeout(120_000);

    const filesEnabled = (await page.request.get('/files')).status() !== 404;
    test.skip(!filesEnabled, 'Datei-Modul (FEATURE_FILES) ist in dieser Umgebung aus.');

    // 1. Als Admin: Mitglied, Ordner und Freigaben anlegen.
    await createMember(page, FOLDER_MEMBER);
    setMemberPassword(FOLDER_MEMBER.email, FOLDER_MEMBER_PASSWORD);

    const sharedRootId = await createTeamFolder(page, SHARED_ROOT);
    await shareFolderWithMember(page, sharedRootId, { memberLabel: FOLDER_MEMBER.lastName, levelLabel: 'Lesen' });

    const closedRootId = await createTeamFolder(page, CLOSED_ROOT);
    const subfolderId = await createSubfolder(page, closedRootId, SHARED_SUBFOLDER);
    await shareFolderWithMember(page, subfolderId, { memberLabel: FOLDER_MEMBER.lastName, levelLabel: 'Hochladen' });

    // 2. Als Mitglied die Startseite prüfen.
    const context = await newBrowserContext(browser);
    // Der neue Kontext erbt den Admin-storageState - Cookies leeren, sonst bliebe es der Admin.
    await context.clearCookies();
    const memberPage = await context.newPage();
    try {
        await login(memberPage, { email: FOLDER_MEMBER.email, password: FOLDER_MEMBER_PASSWORD });
        await memberPage.goto('/dashboard');

        const section = memberPage.locator('[aria-labelledby="dashboard-folders-title"]');
        await expect(section.getByRole('heading', { name: 'Deine Ordner' })).toBeVisible();

        const rootRow = section.locator(`a[href="/files/folders/${sharedRootId}"]`);
        await expect(rootRow).toContainText(SHARED_ROOT);
        await expect(rootRow).toContainText('Teamordner · Lesen');

        const subfolderRow = section.locator(`a[href="/files/folders/${subfolderId}"]`);
        await expect(subfolderRow).toContainText(SHARED_SUBFOLDER);
        await expect(subfolderRow).toContainText(`In ${CLOSED_ROOT} · Hochladen`);

        await expect(section.locator(`a[href="/files/folders/${closedRootId}"]`)).toHaveCount(0);
        await expect(section.locator('a[href^="/files/folders/"]')).toHaveCount(2);

        // Die Zeile führt in den Ordner.
        await subfolderRow.click();
        await memberPage.waitForURL(`**/files/folders/${subfolderId}`);
        await expect(memberPage.locator('h1')).toContainText(SHARED_SUBFOLDER);
    } finally {
        await context.close();
    }
});
