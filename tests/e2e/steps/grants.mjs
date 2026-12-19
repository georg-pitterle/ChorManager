import { parseMoney, submitAndWait } from './finances.mjs';

function escapeRegExp(text) {
    return text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

// Bausteine für die Förderübersicht.
//
// Verifizierte Selektoren:
//  - templates/grants/index.twig
//      Zeitraum-Formular #grant-filter (from, to), Knopf 'Anzeigen'
//      Posten-Zeilen details.grant-item, Summe in span[data-label='Gesamtbetrag'],
//      Anteil input.grant-share-input, angerechnet span[data-label='Angerechnet'],
//      Gesamtsumme in .grant-item-total
//      'Anteile übernehmen' = Submit-Knopf mit form='grant-filter'
//  - templates/grants/items.twig
//      Gruppe -> Posten: Formular action='/grants/groups/{id}/item', Auswahl name='grant_item_id'
//  - templates/grants/projects.twig
//      Anlegen: POST /grants/projects (name, finance_group_id)
//  - templates/grants/project.twig
//      Kostenplan #grant-plan-form, je Zeile items[i][grant_item_id|planned_amount],
//      Abrechnung #grant-settlement (Zeilen: Posten, Plan, Tatsächlich, Rechnungen)
//  - templates/finances/index.twig
//      Buchungsdialog: Auswahl #grant_item_select (nur bei Ausgaben sichtbar)

/** Ist das Förderungen-Modul in dieser Umgebung registriert? Ohne FEATURE_GRANTS: 404. */
export async function grantsModuleEnabled(page) {
    return (await page.request.get('/grants')).status() !== 404;
}

/** Eine Gruppe des Kassabuchs einem Posten zuordnen (/grants/items). */
export async function mapGroupToItem(page, groupName, itemName) {
    await page.goto('/grants/items');
    const form = page.locator('form[action$="/item"]', {
        has: page.locator('label', { hasText: new RegExp(`^\\s*${escapeRegExp(groupName)}\\s*$`) }),
    });
    await form.locator('select[name="grant_item_id"]').selectOption({ label: itemName });
    await submitAndWait(page, form.locator('button[type="submit"]'));
}

/** Förderübersicht für einen Zeitraum öffnen (JJJJ-MM-TT), optional mit Anteilen je Posten-Name. */
export async function openOverview(page, from, to) {
    await page.goto(`/grants?from=${from}&to=${to}`);
}

/** Zeile eines Postens in der Übersicht als Zahlen; null, wenn der Posten fehlt. */
export async function readOverviewRow(page, itemName) {
    const row = page.locator('details.grant-item', {
        has: page.locator('.grant-item-name', { hasText: itemName }),
    });
    if (await row.count() === 0) {
        return null;
    }

    return {
        gross: parseMoney(await row.locator('[data-label="Gesamtbetrag"]').innerText()),
        share: Number.parseInt(await row.locator('input.grant-share-input').inputValue(), 10),
        credited: parseMoney(await row.locator('[data-label="Angerechnet"]').innerText()),
    };
}

/** Gesamtsumme (angerechnet) der Übersicht. */
export async function readOverviewTotal(page) {
    return parseMoney(await page.locator('.grant-item-total .fw-bold').innerText());
}

/** Anteil eines Postens setzen und mit 'Anteile übernehmen' neu anzeigen. */
export async function applyShare(page, itemName, percent) {
    const row = page.locator('details.grant-item', {
        has: page.locator('.grant-item-name', { hasText: itemName }),
    });
    await row.locator('input.grant-share-input').fill(String(percent));
    await submitAndWait(page, page.locator('button[type="submit"][form="grant-filter"]', { hasText: 'Anteile übernehmen' }));
}

/** Förderprojekt anlegen; landet auf der Projektseite. Liefert die Projekt-ID aus der Adresse. */
export async function createGrantProject(page, { name, group }) {
    await page.goto('/grants/projects');
    await page.locator('#grant-project-name').fill(name);
    await page.locator('#grant-project-group').selectOption({ label: group });
    await submitAndWait(page, page.locator('form[action="/grants/projects"] button[type="submit"]'));

    await page.waitForURL(/\/grants\/projects\/\d+$/);

    return page.url().split('/').pop();
}

/** Kostenplan speichern: plan = [{ item, amount }], füllt die ersten freien Zeilen. */
export async function savePlan(page, projectId, plan) {
    await page.goto(`/grants/projects/${projectId}`);
    for (const [index, line] of plan.entries()) {
        await page.locator(`#grant-plan-item-${index}`).selectOption({ label: line.item });
        await page.locator(`#grant-plan-amount-${index}`).fill(line.amount);
    }
    await submitAndWait(page, page.locator('#grant-plan-form button[type="submit"]'));
}

/** Abrechnung eines Projekts: Zeilen je Posten plus Summenzeile, alles als Zahlen. */
export async function readSettlement(page, projectId) {
    await page.goto(`/grants/projects/${projectId}`);
    const table = page.locator('#grant-settlement');
    await table.waitFor({ state: 'visible' });

    const rows = {};
    for (const row of await table.locator('tbody > tr:not(.grant-settlement-invoices)').all()) {
        const cells = row.locator('td');
        rows[(await cells.nth(0).innerText()).trim()] = {
            planned: parseMoney(await cells.nth(1).innerText()),
            actual: parseMoney(await cells.nth(2).innerText()),
        };
    }
    const foot = table.locator('tfoot td');

    return {
        rows,
        plannedTotal: parseMoney(await foot.nth(0).innerText()),
        actualTotal: parseMoney(await foot.nth(1).innerText()),
    };
}

/**
 * Paket fürs Förderportal herunterladen (Knopf aus templates/grants/_portal_package.twig)
 * und die Dateinamen im ZIP liefern. Gelesen wird nur das zentrale Verzeichnis – mehr
 * braucht der Test nicht, und eine ZIP-Bibliothek ist im Projekt nicht vorhanden.
 */
export async function downloadPortalPackage(page) {
    const [download] = await Promise.all([
        page.waitForEvent('download', { timeout: 60_000 }),
        page.locator('a.btn', { hasText: 'Für das Förderportal' }).click(),
    ]);
    const chunks = [];
    for await (const chunk of await download.createReadStream()) {
        chunks.push(chunk);
    }

    return { fileName: download.suggestedFilename(), entries: zipEntryNames(Buffer.concat(chunks)) };
}

function zipEntryNames(zip) {
    const end = zip.lastIndexOf(Buffer.from([0x50, 0x4b, 0x05, 0x06]));
    if (end < 0) {
        throw new Error('Kein ZIP: Endsatz des zentralen Verzeichnisses fehlt.');
    }
    const count = zip.readUInt16LE(end + 10);
    let offset = zip.readUInt32LE(end + 16);
    const names = [];
    for (let i = 0; i < count; i++) {
        const nameLength = zip.readUInt16LE(offset + 28);
        const extraLength = zip.readUInt16LE(offset + 30);
        const commentLength = zip.readUInt16LE(offset + 32);
        names.push(zip.toString('utf8', offset + 46, offset + 46 + nameLength));
        offset += 46 + nameLength + extraLength + commentLength;
    }

    return names;
}
