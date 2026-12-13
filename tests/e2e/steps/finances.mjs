import { expect } from '@playwright/test';

// Bausteine für die Finanzverwaltung.
//
// Verifizierte Selektoren:
//  - templates/finances/index.twig
//      Buchungs-Modal #financeModal, Formular POST /finances/save
//      Felder: invoice_date, payment_date (mit heute vorbelegt), payment_open
//      (Checkbox "Noch nicht bezahlt"), description, group_names[] (Mehrfachauswahl
//      #group_select mit Tom Select, Eingabe #group_select-ts-control, neue Gruppen
//      per Enter), type (Umschalter: label[for=type_income]
//      bzw. label[for=type_expense]), finance_account_id, amount
//      Menü "Mehr" in der Kopfzeile: [data-finance-more-menu]; darin Import und
//      Einstellungen
//      Einstellungs-Modal #settingsModal, Formular POST /finances/settings,
//      Felder fiscal_year_start + closed_until
//      Import-Modal #financeImportModal, Formular POST /finances/import/preview,
//      Datei-Feld name="statement"
//      Buchungszeilen: tr[data-sort-running_number], Zellen mit data-label,
//      Gruppen als Badges in td[data-label="Gruppe"]
//      Stapelbearbeitung: Haken input[data-finance-select] je Zeile, Leiste
//      #financeSelectionBar (POST /finances/bulk-groups), Gruppenfeld
//      #financeBulkGroup (Tom Select, Eingabe #financeBulkGroup-ts-control),
//      Knöpfe button[name="mode"][value="add"|"remove"]
//      Storno: form[action$="/reverse"] im Aktionen-Dropdown der Zeile
//  - public/js/table-column-filters.js (Spaltenfilter an th[data-filter])
//      je Filter .table-multi-filter mit button[aria-label="<Spalte> filtern"];
//      Auswahl: label.table-multi-filter__option; Bereich: zwei Eingabefelder im
//      Menü, bei Betrag zusätzlich label "Alle" / "Einnahmen" / "Ausgaben";
//      "Auswahl aufheben" je Filter; am Telefon hinter [data-table-filter-toggle]
//  - templates/finances/accounts.twig
//      Konto-Modal #financeAccountModal, Formular POST /finances/accounts/save
//      Felder: name, type, iban, opening_balance, opening_date, sort_order, is_active
//  - templates/finances/import.twig
//      Vorschau-Formular POST /finances/import/confirm, Kontoauswahl
//      finance_account_id, Zeilenauswahl selected[], Gruppen group_names[<index>][]
//  - templates/finances/report.twig
//      Kassabericht je Konto in der ersten Tabelle unter "Kassabericht je Konto"
//  - templates/roles/index.twig
//      Rollen-Modal #addRoleModal, Felder name, hierarchy_level, can_*-Checkboxen

/** "1.234,56 €" -> 1234.56 (auch mit Minus und ohne Währungszeichen). */
export function parseMoney(text) {
    // Der Kassabericht setzt vor Ausgaben das typografische Minuszeichen U+2212,
    // nicht den ASCII-Bindestrich - ohne Normalisierung liefert parseFloat NaN.
    const cleaned = String(text)
        .replace(/−/g, '-')
        .replace(/\s| |€|\+/g, '')
        .replace(/\./g, '')
        .replace(',', '.');

    return Number.parseFloat(cleaned);
}

/**
 * Ist das Finanzmodul in dieser Umgebung überhaupt registriert?
 * Ohne FEATURE_FINANCE=true liefert /finances 404 - das Szenario wird dann
 * übersprungen statt fälschlich rot zu werden.
 */
export async function financeModuleEnabled(page) {
    return (await page.request.get('/finances')).status() !== 404;
}

/**
 * Das aktuell im Kassabuch geöffnete Geschäftsjahr, aus der Kopfzeile gelesen
 * ("Geschäftsjahr: 01.10.2025 – 30.09.2026").
 *
 * Bewusst nicht nachgerechnet: Der Beginn steckt im Setting fiscal_year_start
 * (Migration seedet 01.10.), und der Kassier kann ihn jederzeit ändern. Ein im
 * Test hartkodiertes Fenster wäre ab der nächsten Aenderung falsch - und die
 * Buchungen lägen dann unbemerkt außerhalb des geprüften Jahres.
 */
export async function readFiscalWindow(page) {
    await page.goto('/finances');
    const label = await page.locator('.page-header p strong').first().innerText();
    const [start, end] = label.split('–').map((part) => part.trim());

    return { start: parseGermanDate(start), end: parseGermanDate(end) };
}

/** "01.10.2025" -> Date (UTC, damit die Tagesarithmetik zeitzonenfrei bleibt). */
export function parseGermanDate(text) {
    const [day, month, year] = text.trim().split('.').map(Number);

    return new Date(Date.UTC(year, month - 1, day));
}

/** Tag innerhalb des Geschäftsjahres als ISO-Datum (Formularformat). */
export function fiscalDay(fiscalWindow, offsetDays) {
    const date = new Date(fiscalWindow.start.getTime());
    date.setUTCDate(date.getUTCDate() + offsetDays);

    return date.toISOString().slice(0, 10);
}

/** Derselbe Tag im deutschen Format, wie ihn Bank-Exporte liefern (TT.MM.JJJJ). */
export function fiscalDayGerman(fiscalWindow, offsetDays) {
    const [year, month, day] = fiscalDay(fiscalWindow, offsetDays).split('-');

    return `${day}.${month}.${year}`;
}

/**
 * Formular abschicken und die daraus folgende Navigation abwarten.
 *
 * Bewusst weder `waitForURL('**\/finances**')` noch `waitForLoadState`: Das
 * URL-Muster passt auch auf die Ausgangsseite und kehrt sofort zurück, und der
 * Ladezustand gilt zu dem Zeitpunkt noch für das ALTE Dokument. Beides lässt die
 * anschließende Prüfung gegen die Seite vor dem POST laufen - Flash-Meldungen
 * fehlen dann scheinbar. Das load-Event feuert dagegen genau für das Dokument
 * nach dem Redirect, auch wenn Quell- und Zielpfad identisch sind.
 */
export async function submitAndWait(page, submitLocator) {
    const navigated = page.waitForEvent('load', { timeout: 30_000 });
    await submitLocator.click();
    await navigated;
}

export async function createAccount(page, account) {
    await page.goto('/finances/accounts');
    await page.click('.page-actions [data-bs-target="#financeAccountModal"]');
    const modal = page.locator('#financeAccountModal');
    await modal.waitFor({ state: 'visible' });

    await modal.locator('input[name="name"]').fill(account.name);
    await modal.locator('select[name="type"]').selectOption(account.type);
    await modal.locator('input[name="iban"]').fill(account.iban ?? '');
    await modal.locator('input[name="opening_balance"]').fill(account.openingBalance);
    await modal.locator('input[name="opening_date"]').fill(account.openingDate);
    await modal.locator('input[name="sort_order"]').fill(String(account.sortOrder ?? 0));

    await submitAndWait(page, modal.locator('button[type="submit"]'));
}

/** Zeile der Kontenliste als Zahlen: Anfangsbestand, aktueller Bestand, Buchungsanzahl. */
export async function readAccount(page, name) {
    await page.goto('/finances/accounts');
    const row = page.locator('tr', { has: page.getByText(name, { exact: true }) }).first();
    await row.waitFor({ state: 'visible' });

    return {
        opening: parseMoney(await row.locator('td[data-label="Anfangsbestand"]').innerText()),
        balance: parseMoney(await row.locator('td[data-label="Aktueller Bestand"]').innerText()),
        bookings: Number.parseInt(await row.locator('td[data-label="Buchungen"]').innerText(), 10),
    };
}

/**
 * Eintrag aus dem Menü "Mehr" der Kopfzeile öffnen. Import und Einstellungen
 * stehen dort, weil sie selten gebraucht werden.
 */
export async function openFromMoreMenu(page, modalSelector) {
    await page.click('.page-actions [data-finance-more-menu]');
    await page.click(`.page-actions [data-bs-target="${modalSelector}"]`);
}

/**
 * Buchung über das Kassabuch-Modal erfassen.
 * booking: { invoiceDate, paymentDate?, description, type, accountName, amount, group?, groups? }
 * `group` ist eine einzelne Gruppe, `groups` eine Liste; beide dürfen neu sein.
 * Ohne paymentDate entsteht ein offener Posten.
 */
export async function createBooking(page, booking) {
    await page.goto('/finances');
    await page.click('.page-actions [data-bs-target="#financeModal"]');
    const modal = page.locator('#financeModal');
    await modal.waitFor({ state: 'visible' });

    await modal.locator('input[name="invoice_date"]').fill(booking.invoiceDate);
    // Das Zahldatum ist mit heute vorbelegt; ein offener Posten wird angehakt.
    if (booking.paymentDate) {
        await modal.locator('input[name="payment_date"]').fill(booking.paymentDate);
    } else {
        await modal.locator('#payment_open').check();
    }
    await modal.locator('input[name="description"]').fill(booking.description);
    // Die Radios selbst sind als Umschalter versteckt (btn-check); geklickt wird das Label.
    await modal.locator(`label[for="type_${booking.type}"]`).click();
    // Die Option trägt "<Name> (Bank|Bar)" samt Umbruch/Einrückung aus dem Template;
    // selectOption akzeptiert nur exakte Labels, daher über den Text die value lesen.
    const accountSelect = modal.locator('select[name="finance_account_id"]');
    const accountValue = await accountSelect
        .locator('option', { hasText: booking.accountName })
        .first()
        .getAttribute('value');
    await accountSelect.selectOption(accountValue);
    await modal.locator('input[name="amount"]').fill(booking.amount);

    const groups = booking.groups ?? (booking.group ? [booking.group] : []);
    for (const group of groups) {
        await chooseTomSelectEntry(page, '#group_select', group);
    }

    await submitAndWait(page, modal.locator('[data-finance-save]'));
}

/**
 * Eintrag in einem Tom-Select-Feld wählen oder neu anlegen: tippen, warten, bis
 * die Trefferliste den Text zeigt, dann Enter. Ohne das Warten nimmt Enter die
 * noch alte Trefferliste - und damit womöglich eine andere Gruppe.
 */
export async function chooseTomSelectEntry(page, selectSelector, text) {
    const input = page.locator(`${selectSelector}-ts-control`);
    await input.click();
    await input.fill(text);
    const dropdown = page.locator(`${selectSelector}-ts-dropdown`);
    await expect(dropdown.locator('.option.active, .create.active').first()).toContainText(text, { timeout: 5_000 });
    await input.press('Enter');
    // Fokus weg statt Escape: Escape schlösse im Buchungsdialog das ganze Modal.
    await input.evaluate((element) => element.blur());
}

/** Gruppen einer Buchung, wie sie die Liste als Badges zeigt (alphabetisch). */
export async function bookingGroups(page, runningNumber) {
    await page.goto('/finances');
    const row = bookingRow(page, runningNumber);
    await row.waitFor({ state: 'visible' });

    return (await row.locator('td[data-label="Gruppe"] .badge').allInnerTexts()).map((text) => text.trim());
}

/**
 * Stapelbearbeitung: die Buchungen anhaken, Gruppe wählen, hinzufügen oder
 * entfernen. Liefert die Erfolgsmeldung zurück.
 */
export async function bulkChangeGroup(page, { runningNumbers, group, mode }) {
    await page.goto('/finances');
    for (const runningNumber of runningNumbers) {
        await bookingRow(page, runningNumber).locator('input[data-finance-select]').check();
    }
    const bar = page.locator('#financeSelectionBar');
    await expect(bar).toBeVisible();

    await chooseTomSelectEntry(page, '#financeBulkGroup', group);
    await submitAndWait(page, bar.locator(`button[name="mode"][value="${mode}"]`));

    return (await page.locator('.alert-success').first().innerText()).trim();
}

/** Zeile der Buchungsliste anhand ihrer laufenden Nummer. */
export function bookingRow(page, runningNumber) {
    return page.locator(`tr[data-sort-running_number="${runningNumber}"]`);
}

/** Laufende Nummer der Buchung mit dieser Beschreibung (aus der Buchungsliste). */
export async function runningNumberOf(page, description) {
    const row = page.locator('#financesTable tbody tr', { hasText: description }).first();
    await row.waitFor({ state: 'visible' });

    return Number.parseInt(await row.locator('td[data-label="Lfd. Nr."]').innerText(), 10);
}

/** Beschreibungen der offenen Posten (Buchungen ohne Zahldatum). */
export async function openItemDescriptions(page) {
    await page.goto('/finances');
    const section = page.locator('section[aria-labelledby="finances-open-title"]');
    if (await section.count() === 0) {
        return [];
    }

    // Nur der Text, ohne den Belegknopf an der Beschreibung.
    return (await section.locator('td[data-label="Beschreibung"] .finance-description > span:first-child').allInnerTexts())
        .map((text) => text.trim());
}

/**
 * Buchung stornieren. Das Aktionen-Dropdown muss vorher geöffnet werden, und das
 * Formular hängt an einem data-confirm (natives confirm() aus public/js/common.js) -
 * Playwright würde den Dialog sonst automatisch abweisen und der POST bliebe aus.
 */
export async function reverseBooking(page, runningNumber) {
    await page.goto('/finances');
    const row = bookingRow(page, runningNumber);
    await row.waitFor({ state: 'visible' });

    await row.locator('button.dropdown-toggle-split').click();
    const form = row.locator('form[action$="/reverse"]');
    await form.waitFor({ state: 'visible' });

    page.once('dialog', (dialog) => dialog.accept());
    await submitAndWait(page, form.locator('button[type="submit"]'));
}

/** Ist für diese Zeile überhaupt noch ein Storno möglich? */
export async function canReverse(page, runningNumber) {
    await page.goto('/finances');
    const row = bookingRow(page, runningNumber);
    await row.waitFor({ state: 'visible' });
    await row.locator('button.dropdown-toggle-split').click();

    return (await row.locator('form[action$="/reverse"]').count()) > 0;
}

/** Buchungen bis zu diesem Tag abschließen; leerer String hebt die Sperre auf. */
export async function setClosedUntil(page, isoDate) {
    await page.goto('/finances');
    await openFromMoreMenu(page, '#settingsModal');
    const modal = page.locator('#settingsModal');
    await modal.waitFor({ state: 'visible' });

    await modal.locator('input[name="closed_until"]').fill(isoDate);
    await submitAndWait(page, modal.locator('button[type="submit"]'));
}

/**
 * Kontoauszug hochladen. Liefert die Vorschau-Seite zurück, ohne zu übernehmen.
 * Rückgabe: { rows, importable, duplicates, suggestedAccount }
 */
export async function uploadStatement(page, filePath) {
    await page.goto('/finances');
    await openFromMoreMenu(page, '#financeImportModal');
    const modal = page.locator('#financeImportModal');
    await modal.waitFor({ state: 'visible' });

    await modal.locator('input[name="statement"]').setInputFiles(filePath);
    await submitAndWait(page, modal.locator('button[type="submit"]'));
    await page.waitForURL('**/finances/import/preview');

    const table = page.locator('.finance-import-table');
    await table.waitFor({ state: 'visible' });

    // Die Tabellen-Engine hängt eine versteckte Zeile "keine Treffer" an; sie ist kein Auszug-Eintrag.
    const rows = await table.locator('tbody tr:not(.table-no-results)').count();
    const importable = await table.locator('input[name="selected[]"]:not([disabled])').count();
    const duplicates = await page.getByText('bereits importiert').count();
    const suggestedAccount = await page.locator('select[name="finance_account_id"]')
        .locator('option:checked')
        .innerText();

    return { rows, importable, duplicates, suggestedAccount: suggestedAccount.trim() };
}

/** Vorschau bestätigen (übernimmt die angehakten Zeilen). */
export async function confirmImport(page) {
    await submitAndWait(page, page.locator('#finance-import-submit'));
}

/** Vorschau verwerfen. */
export async function cancelImport(page) {
    await submitAndWait(page, page.locator('form[action="/finances/import/cancel"] button[type="submit"]'));
}

/** Kassabericht der Auswertung: je Konto Anfangsbestand, Einnahmen, Ausgaben, Endbestand. */
export async function readAccountStatement(page, accountName) {
    await page.goto('/finances/report');
    const row = page.locator('.finance-statement-table tbody tr', { hasText: accountName }).first();
    await row.waitFor({ state: 'visible' });

    // Einnahmen/Ausgaben sind Spaltensummen und werden mit führendem +/- nur zur
    // besseren Lesbarkeit angezeigt - als Betrag ohne Vorzeichen zurückgeben.
    // Anfangs- und Endbestand behalten ihr Vorzeichen, ein Konto kann im Minus sein.
    return {
        opening: parseMoney(await row.locator('td[data-label="Anfangsbestand"]').innerText()),
        income: Math.abs(parseMoney(await row.locator('td[data-label="Einnahmen"]').innerText())),
        expense: Math.abs(parseMoney(await row.locator('td[data-label="Ausgaben"]').innerText())),
        closing: parseMoney(await row.locator('td[data-label="Endbestand"]').innerText()),
    };
}

/**
 * Bestand eines Kontos nach allen Buchungen des laufenden Geschäftsjahres.
 *
 * Bewusst nicht der "Aktuelle Bestand" der Kontenliste: Der rechnet bis heute
 * (FinanceAccountService::balanceAt mit dem Tagesdatum). Die Szenarien buchen
 * relativ zum Beginn des Geschäftsjahres; in den ersten Wochen danach liegen diese
 * Tage noch in der Zukunft und fehlten im aktuellen Bestand - die Szenarien waren
 * dann jedes Jahr ab dem Stichtag gut zwei Wochen lang rot. Der Endbestand im
 * Kassabericht rechnet bis zum Jahresende und hängt nicht vom Kalender ab.
 */
export async function readYearEndBalance(page, accountName) {
    return (await readAccountStatement(page, accountName)).closing;
}

/** Rolle mit genau den übergebenen Rechten anlegen (Rechte = Namen der can_*-Felder). */
export async function createRole(page, { name, level = 10, permissions = [] }) {
    await page.goto('/roles');
    await page.click('[data-bs-target="#addRoleModal"]');
    const modal = page.locator('#addRoleModal');
    await modal.waitFor({ state: 'visible' });

    await modal.locator('input[name="name"]').fill(name);
    await modal.locator('input[name="hierarchy_level"]').fill(String(level));
    for (const permission of permissions) {
        await modal.locator(`input[name="${permission}"]`).check();
    }

    await submitAndWait(page, modal.locator('button[type="submit"]'));
}

/** Öffnet einen Spaltenfilter der Buchungsliste und gibt sein Menü zurück. */
async function openColumnFilter(page, column) {
    const shell = page.locator('[data-table-id="finances.index"]');
    const toggle = shell.locator('[data-table-filter-toggle]');
    if (await toggle.isVisible() && !(await shell.locator('[data-table-plugin-slot]').evaluate(
        (slot) => slot.classList.contains('is-open')
    ))) {
        await toggle.click();
    }
    const button = shell.locator(`button[aria-label="${column} filtern"]`);
    await button.click();

    return shell.locator('.table-multi-filter', { has: page.locator(`button[aria-label="${column} filtern"]`) })
        .locator('.dropdown-menu');
}

/** Hakt in einem Auswahlfilter (Gruppe, Konto) genau eine Option an. */
export async function filterBookingsByChoice(page, column, optionText) {
    const menu = await openColumnFilter(page, column);
    await menu.getByRole('button', { name: 'Auswahl aufheben' }).click({ force: true });
    await menu.locator('.table-multi-filter__option', { hasText: optionText }).first().locator('input').check();
    await page.keyboard.press('Escape');
}

/**
 * Setzt einen Bereichsfilter (Rechnungsdatum, Zahldatum, Betrag). Datum als
 * JJJJ-MM-TT, Betrag wie getippt ("100,5"); kind nur beim Betrag.
 */
export async function filterBookingsByRange(page, column, { from = '', to = '', kind = null }) {
    const menu = await openColumnFilter(page, column);
    if (kind) {
        await menu.locator('label', { hasText: kind }).click();
    }
    const inputs = menu.locator('input.form-control');
    await inputs.nth(0).fill(from);
    await inputs.nth(1).fill(to);
    await page.keyboard.press('Escape');
}

/** Nimmt einen Spaltenfilter zurück. */
export async function clearBookingFilter(page, column) {
    const menu = await openColumnFilter(page, column);
    await menu.getByRole('button', { name: 'Auswahl aufheben' }).click({ force: true });
    await page.keyboard.press('Escape');
}

/** Beschreibungen der sichtbaren Buchungen in der Liste. */
export async function visibleBookingDescriptions(page) {
    return (await page.locator('#financesTable tbody tr[data-sort-running_number]:visible')
        .locator('td[data-label="Beschreibung"] .finance-description > span:first-child')
        .allInnerTexts())
        .map((text) => text.trim());
}
