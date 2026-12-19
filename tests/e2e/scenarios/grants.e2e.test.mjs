import { test, expect } from '@playwright/test';
import { GRANT_ITEMS, GRANT_PROJECT, RUNNING_COSTS, grantAccount } from '../data/grants.mjs';
import { createAccount, createBooking, financeModuleEnabled, fiscalDay, readFiscalWindow } from '../steps/finances.mjs';
import {
    applyShare,
    createGrantProject,
    downloadPortalPackage,
    grantsModuleEnabled,
    mapGroupToItem,
    openOverview,
    readOverviewRow,
    readOverviewTotal,
    readSettlement,
    savePlan,
} from '../steps/grants.mjs';

// Förderübersicht: laufende Kosten über Gruppe -> Posten, Anteil, und ein Förderprojekt
// mit Plan und Abrechnung. Läuft nur, wenn Finanz- und Förderungen-Modul aktiv sind.
//
// "default" statt parallel: Alle Tests teilen über den Admin-storageState dieselbe
// PHP-Session (Flash-Meldungen), siehe finance-management.e2e.test.mjs.
test.describe.configure({ mode: 'default' });

let fiscal;

test.beforeEach(async ({ page }) => {
    test.skip(!(await financeModuleEnabled(page)), 'FEATURE_FINANCE ist in dieser Umgebung aus.');
    test.skip(!(await grantsModuleEnabled(page)), 'FEATURE_GRANTS ist in dieser Umgebung aus.');
    fiscal = await readFiscalWindow(page);
});

test('Laufende Kosten: Gruppe zu Posten, Ausgabe erscheint, Anteil 50 % halbiert', async ({ page }) => {
    const day = fiscalDay(fiscal, 3);
    const account = grantAccount(fiscal, 'Laufend');
    await createAccount(page, account);
    await createBooking(page, {
        invoiceDate: day,
        paymentDate: day,
        description: RUNNING_COSTS.description,
        type: 'expense',
        accountName: account.name,
        amount: RUNNING_COSTS.amount,
        group: RUNNING_COSTS.group,
    });

    // Ohne Zuordnung hat die Gruppe keinen Posten: die Übersicht kennt die Ausgabe noch nicht.
    await openOverview(page, day, day);
    expect(await readOverviewRow(page, GRANT_ITEMS.sheetMusic)).toBeNull();

    await mapGroupToItem(page, RUNNING_COSTS.group, GRANT_ITEMS.sheetMusic);
    await openOverview(page, day, day);
    const full = await readOverviewRow(page, GRANT_ITEMS.sheetMusic);
    expect(full).toEqual({ gross: RUNNING_COSTS.gross, share: 100, credited: RUNNING_COSTS.gross });
    expect(await readOverviewTotal(page)).toBe(RUNNING_COSTS.gross);

    await applyShare(page, GRANT_ITEMS.sheetMusic, 50);
    const half = await readOverviewRow(page, GRANT_ITEMS.sheetMusic);
    expect(half).toEqual({ gross: RUNNING_COSTS.gross, share: 50, credited: RUNNING_COSTS.creditedAtHalf });
    expect(await readOverviewTotal(page)).toBe(RUNNING_COSTS.creditedAtHalf);

    // Paket fürs Förderportal: Aufstellung samt Belegen als ein PDF im ZIP.
    const overviewPackage = await downloadPortalPackage(page);
    expect(overviewPackage.fileName).toMatch(/^Förderportal .+\.zip$/);
    expect(overviewPackage.entries).toContain('Rechnungen.pdf');

    // Ein Zeitraum ohne diese Rechnung zeigt den Posten nicht.
    await openOverview(page, fiscalDay(fiscal, 10), fiscalDay(fiscal, 11));
    expect(await readOverviewRow(page, GRANT_ITEMS.sheetMusic)).toBeNull();
});

test('Förderprojekt: Plan und Ausgabe der Projektgruppe stehen in der Abrechnung', async ({ page }) => {
    const day = fiscalDay(fiscal, 5);
    const account = grantAccount(fiscal, 'Projekt');
    await createAccount(page, account);
    // Die Gruppe entsteht über eine erste Buchung; erst dann ist sie im Projekt wählbar.
    await createBooking(page, {
        invoiceDate: day,
        paymentDate: day,
        description: 'Plakate Konzert',
        type: 'expense',
        accountName: account.name,
        amount: GRANT_PROJECT.expense.amount,
        group: GRANT_PROJECT.group,
    });

    const projectId = await createGrantProject(page, GRANT_PROJECT);
    await savePlan(page, projectId, GRANT_PROJECT.plan);

    // Projektgruppen haben keinen Posten aus der Gruppe: ohne eigenen Posten zählt die Ausgabe nicht.
    let settlement = await readSettlement(page, projectId);
    expect(settlement.actualTotal).toBe(0);

    // Posten an der Buchung über die Stapelleiste des Kassabuchs setzen.
    await page.goto('/finances');
    const row = page.locator('#financesTable tbody tr', { hasText: GRANT_PROJECT.expense.description }).first();
    await row.locator('input[data-finance-select]').check();
    await page.locator('#financeBulkGrantItem').selectOption({ label: GRANT_PROJECT.expense.item });
    const navigated = page.waitForEvent('load', { timeout: 30_000 });
    await page.locator('[data-finance-bulk-grant="set"]').click();
    await navigated;

    settlement = await readSettlement(page, projectId);
    const planned = GRANT_PROJECT.plan.map((line) => Number.parseFloat(line.amount.replace(',', '.')));
    expect(settlement.rows[GRANT_PROJECT.expense.item]).toEqual({
        planned: planned[1],
        actual: GRANT_PROJECT.expense.actual,
    });
    expect(settlement.rows[GRANT_PROJECT.plan[0].item]).toEqual({ planned: planned[0], actual: 0 });
    expect(settlement.plannedTotal).toBeCloseTo(planned[0] + planned[1], 2);
    expect(settlement.actualTotal).toBe(GRANT_PROJECT.expense.actual);

    // Auch die Abrechnung des Projekts geht als Paket ans Förderportal.
    const projectPackage = await downloadPortalPackage(page);
    expect(projectPackage.fileName).toBe(`Förderportal ${GRANT_PROJECT.name}.zip`);
    expect(projectPackage.entries).toContain('Rechnungen.pdf');
});
