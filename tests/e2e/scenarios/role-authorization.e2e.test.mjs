import { test, expect } from '@playwright/test';
import {
    MATRIX_PROJECT,
    MEMBER_PASSWORD,
    MODULE_ROUTES,
    PROTECTED_ROUTES,
    ROLE_MEMBERS,
} from '../data/roleAccessMatrix.mjs';
import { createMember } from '../steps/members.mjs';
import { login } from '../steps/auth.mjs';
import { setMemberPassword, readRolePermissions } from '../steps/authz.mjs';
import { newBrowserContext } from '../steps/browser.mjs';
import { openMainNavigation, visibleNavLinkCount } from '../steps/navigation.mjs';
import { createProject, projectIdByName } from '../steps/projects.mjs';

// Die Modulrouten, deren Modul in dieser Umgebung läuft. Gefragt wird als Admin: Ist das Modul
// aus, ist die Route nicht registriert und antwortet mit 404. Übersprungene stehen im Bericht,
// damit eine leere Prüfung nicht wie eine bestandene aussieht.
async function activeModuleRoutes(page, projectId) {
    const active = [];
    for (const route of MODULE_ROUTES) {
        const path = route.path.replace('{projectId}', String(projectId));
        if ((await page.request.get(path)).status() === 404) {
            test.info().annotations.push({ type: 'Modul aus', description: `${route.module}: ${route.path}` });
            continue;
        }
        active.push({ ...route, path });
    }
    return active;
}

// Autorisierungs-Matrix: jede geseedete Rolle bekommt ein Mitglied mit GENAU dieser einen Rolle.
// Danach als dieses Mitglied anmelden und prüfen, dass es nur das sieht, wozu die Rolle laut ihren
// (aus der DB gelesenen) Rechten berechtigt ist:
//  - serverseitige Durchsetzung: geschützte Route -> 403, wenn das Recht fehlt; sonst erreichbar
//  - Navigation: kein Menü-Link in einen Bereich, für den das Recht fehlt
// Die Erwartung stammt aus den echten Rollen-Rechten (readRolePermissions), nicht aus fest
// verdrahteten Annahmen - so testet das Szenario, dass die Middleware/Session genau die
// DB-Rechte durchsetzt (fängt z. B. ein Recht, das beim Login nicht in die Session geladen wird).
test('Rollen-Autorisierung: jede Rolle sieht nur, wozu sie berechtigt ist', async ({ page, browser }) => {
    // Sechs Anmeldungen und je Rolle zwanzig Routen: allein gut eine Minute, neben anderen Szenarien
    // über zwei.
    test.setTimeout(300_000);

    // 1. Als Admin (storageState) je Rolle ein Mitglied anlegen + Login-Passwort setzen.
    for (const member of ROLE_MEMBERS) {
        await createMember(page, member);
        setMemberPassword(member.email, MEMBER_PASSWORD);
    }

    await createProject(page, MATRIX_PROJECT);
    const routes = [
        ...PROTECTED_ROUTES,
        ...await activeModuleRoutes(page, await projectIdByName(page, MATRIX_PROJECT.name)),
    ];

    // 2. Tatsächliche Rechte je Rolle als Quelle der erwarteten Matrix.
    const rolePerms = readRolePermissions();

    // 3. Pro Rolle in frischer Browser-Session anmelden und prüfen.
    for (const member of ROLE_MEMBERS) {
        const perms = rolePerms[member.role];
        expect(perms, `Rolle "${member.role}" muss in der DB existieren`).toBeTruthy();

        const context = await newBrowserContext(browser);
        // Eine frisch per browser.newContext() erzeugte Session erbt hier den Admin-storageState
        // aus der Config (use.storageState). Cookies leeren, damit wir uns wirklich als das
        // Mitglied (nicht als Admin) anmelden - sonst würde /login sofort nach /dashboard leiten.
        await context.clearCookies();
        const memberPage = await context.newPage();
        try {
            await login(memberPage, { email: member.email, password: MEMBER_PASSWORD });
            // Navigation einmal laden (rechtegefiltertes Menü).
            await memberPage.goto('/dashboard');
            // Im mobilen Lauf steckt das Menü im Burger - ohne Ausklappen wäre die
            // Sichtbarkeitsprüfung unten still wirkungslos (kein Link ist sichtbar).
            await openMainNavigation(memberPage);
            expect(
                await visibleNavLinkCount(memberPage),
                `${member.role}: die Navigation muss sichtbare Links haben, sonst prüft (b) nichts`
            ).toBeGreaterThan(0);

            for (const route of routes) {
                const allowed = route.requires.some((flag) => Number(perms[flag]) === 1);

                // (a) Serverseitige Durchsetzung über den echten Statuscode (Session-Cookie der
                //     angemeldeten Member-Session wird von page.request mitgeschickt).
                const status = (await memberPage.request.get(route.path)).status();
                if (allowed) {
                    expect(status, `${member.role} sollte ${route.path} erreichen dürfen`).not.toBe(403);
                } else {
                    expect(status, `${member.role} darf ${route.path} NICHT erreichen (erwarte 403)`).toBe(403);
                }

                // (b) Navigation: verbotener Bereich darf nicht verlinkt sein. Da das Menü
                //     serverseitig rechtegefiltert wird, ist bei fehlendem Recht KEIN Link mit
                //     diesem Pfad-Präfix sichtbar. (Erlaubte Bereiche werden nicht auf Präsenz
                //     geprüft, da das Menü u. U. eine andere Route desselben Bereichs verlinkt.)
                if (!allowed) {
                    const match = route.navExact ? '=' : '^=';
                    const navLinks = memberPage.locator(`a[href${match}"${route.path}"]:visible`);
                    expect(
                        await navLinks.count(),
                        `${member.role}: es darf kein Navigations-Link zu ${route.path} sichtbar sein`
                    ).toBe(0);
                }
            }
        } finally {
            await context.close();
        }
    }
});
