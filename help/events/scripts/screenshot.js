'use strict';

/**
 * Erstellt Screenshots aller relevanten Ansichten des Termine-Moduls
 * (Events, Anwesenheit, Anmeldungen, Termin-Typen) fuer die Hilfe-Dokumentation
 * (help/events/docs/).
 *
 * Nutzung:
 *   node help/events/scripts/screenshot.js
 *
 * Optional per Umgebungsvariable ueberschreibbar:
 *   BASE_URL   Basis-URL der Dev-Umgebung (Default: https://chormanager.ddev.site)
 *   LOGIN_EMAIL, LOGIN_PASSWORD  Seed-Anmeldedaten
 */

const path = require('path');
const fs = require('fs');
const { chromium } = require('playwright');
const { prepareSidebarForScreenshots } = require('../../screenshot-support');

const BASE_URL = process.env.BASE_URL || 'https://chormanager.ddev.site';
const LOGIN_EMAIL = process.env.LOGIN_EMAIL || 'seed.001@chor.local';
const LOGIN_PASSWORD = process.env.LOGIN_PASSWORD || 'seed';
const IMAGES_DIR = path.join(__dirname, '..', 'screenshots');

const VIEWPORT = { width: 1440, height: 900 };

async function shot(page, name, { fullPage = true } = {}) {
    const filePath = path.join(IMAGES_DIR, `${name}.png`);
    await page.screenshot({ path: filePath, fullPage });
    console.log(`gespeichert: ${path.relative(process.cwd(), filePath)}`);
}

// Lange Listen: Kopf, Werkzeugleiste und einige Zeilen genügen, der Rest wäre nur Höhe.
async function shotCapped(page, name, maxHeight = 1400) {
    const fullHeight = await page.evaluate(() => Math.ceil(document.documentElement.scrollHeight));
    const height = Math.min(fullHeight, maxHeight);
    const filePath = path.join(IMAGES_DIR, `${name}.png`);
    // clip wirkt ohne fullPage nur innerhalb des Sichtfensters; erst fullPage rendert die
    // ganze Seite, die dann auf die gewünschte Höhe zugeschnitten wird.
    await page.screenshot({ path: filePath, fullPage: true, clip: { x: 0, y: 0, width: VIEWPORT.width, height } });
    console.log(`gespeichert: ${path.relative(process.cwd(), filePath)} (${VIEWPORT.width}x${height})`);
}

async function login(page) {
    await page.goto(`${BASE_URL}/login`, { waitUntil: 'networkidle' });
    await page.locator('#emailInput').fill(LOGIN_EMAIL);
    await page.locator('#passwordInput').fill(LOGIN_PASSWORD);
    await Promise.all([
        page.waitForURL((url) => !url.pathname.startsWith('/login'), { waitUntil: 'networkidle' }),
        page.locator('form[action="/login"] button[type="submit"]').click(),
    ]);
}

/**
 * Bootstrap-Modals und -Tabs blenden per CSS-Transition ein. Der DOM-Zustand
 * ("show"-Klasse) ist sofort da, das Rendering ist es aber erst nach Ende der
 * Transition. Bootstrap feuert dafuer eigene Events (shown.bs.modal, shown.bs.tab,
 * hidden.bs.modal) - darauf warten wir, statt auf eine feste Zeit zu setzen.
 */
async function clickAndWaitForEvent(page, triggerLocator, eventTargetSelector, eventName) {
    const eventPromise = page.evaluate(
        ({ selector, name }) => new Promise((resolve) => {
            document.querySelector(selector).addEventListener(name, () => resolve(), { once: true });
        }),
        { selector: eventTargetSelector, name: eventName }
    );
    await triggerLocator.click();
    await eventPromise;
}

async function main() {
    fs.mkdirSync(IMAGES_DIR, { recursive: true });

    const browser = await chromium.launch({ args: ['--ignore-certificate-errors'], env: { ...process.env, LANG: 'de_AT.UTF-8' } });
    const context = await browser.newContext({
        locale: 'de-AT',
        viewport: VIEWPORT,
        isMobile: false,
        hasTouch: false,
        deviceScaleFactor: 1,
        ignoreHTTPSErrors: true,
    });
    await prepareSidebarForScreenshots(context);
    const page = await context.newPage();

    try {
        await login(page);

        // 1. Terminliste
        await page.goto(`${BASE_URL}/events?view=list`, { waitUntil: 'networkidle' });
        await page.locator('#eventsTable').waitFor({ state: 'visible' });
        await shotCapped(page, '01-list');

        // 2. Kalenderansicht
        await page.goto(`${BASE_URL}/events?view=calendar`, { waitUntil: 'networkidle' });
        // FullCalendar 7 vergibt nur noch generierte Klassen (fc-classic-…). Gewartet wird
        // deshalb auf die eigene Toolbar-Klasse aus public/js/event-calendar.js und das Raster.
        await page.locator('#event-calendar .event-calendar-toolbar').waitFor({ state: 'visible' });
        await page.locator('#event-calendar [role="table"]').waitFor({ state: 'visible' });
        await shot(page, '02-calendar');

        // 2a. Terminplan: nächster Termin oben, darunter Monatsgruppen
        await page.goto(`${BASE_URL}/events?view=plan`, { waitUntil: 'networkidle' });
        await page.locator('[data-event-plan]').waitFor({ state: 'visible' });
        await shotCapped(page, '14-plan');

        // 3. Modal: Neuen Termin anlegen
        await page.goto(`${BASE_URL}/events?view=list`, { waitUntil: 'networkidle' });
        await clickAndWaitForEvent(
            page,
            page.locator('[data-bs-target="#addEventModal"]'),
            '#addEventModal',
            'shown.bs.modal'
        );
        // Ohne Wiederholung: Dann stehen "Datum von/bis" und "ganztägig" oben im Bild;
        // eine angehakte Wiederholung blendet "bis" aus und scrollt das Formular.
        await shot(page, '03-new-event-modal', { fullPage: false });
        await clickAndWaitForEvent(
            page,
            page.locator('#addEventModal .btn-outline-secondary[data-bs-dismiss="modal"]'),
            '#addEventModal',
            'hidden.bs.modal'
        );

        // 4. Termin bearbeiten (Serientermin, zeigt Serien-Checkbox)
        const seriesRow = page.locator('#eventsTable tbody tr').filter({ has: page.locator('i.bi-repeat') }).first();
        const editHref = await seriesRow.locator('a', { hasText: 'Termin bearbeiten' }).first();
        await seriesRow.locator('button[data-bs-toggle="dropdown"]').click();
        await editHref.click();
        await page.waitForLoadState('networkidle');
        await page.locator('#update_series').waitFor({ state: 'visible' });
        await shot(page, '04-edit-event');

        // 5. Termin-Detail: bevorzugt ein Termin mit Bemerkungs-Abzeichen, sonst der erste.
        // Der Seed hängt Bemerkungen nur an Termine, die älter als ein Jahr sind - die zeigt
        // die Liste auch mit "Vergangene" nicht, dann bleibt es beim ersten Termin.
        await page.goto(`${BASE_URL}/events?view=list`, { waitUntil: 'networkidle' });
        const rows = page.locator('#eventsTable tbody tr');
        const rowsWithNotes = rows.filter({ has: page.locator('.event-note-badge') });
        const detailRow = (await rowsWithNotes.count()) > 0 ? rowsWithNotes.first() : rows.first();
        await detailRow.locator('a.event-title-link').click();
        await page.waitForLoadState('networkidle');
        await shot(page, '05-event-detail');

        // 6. Kalender abonnieren (iCal-Link)
        await clickAndWaitForEvent(
            page,
            page.locator('[data-bs-target="#calendarSubscriptionModal"]'),
            '#calendarSubscriptionModal',
            'shown.bs.modal'
        );
        await shot(page, '06-calendar-subscription-modal', { fullPage: false });
        await clickAndWaitForEvent(
            page,
            page.locator('#calendarSubscriptionModal .btn-outline-secondary[data-bs-dismiss="modal"]'),
            '#calendarSubscriptionModal',
            'hidden.bs.modal'
        );

        // 7. Termin-Typen verwalten
        await page.goto(`${BASE_URL}/event-types`, { waitUntil: 'networkidle' });
        await page.locator('.dashboard-shell').waitFor({ state: 'visible' });
        await shot(page, '07-event-types');

        // 7a. Neuen Termin-Typ anlegen. Bei offenem Modal kein fullPage: das
        // Scroll-Stitching zeichnet Navbar und Backdrop sonst mehrfach ins Bild.
        await clickAndWaitForEvent(
            page,
            page.locator('[data-bs-target="#createTypeModal"]'),
            '#createTypeModal',
            'shown.bs.modal'
        );
        await shot(page, '11-event-type-new-modal', { fullPage: false });
        await clickAndWaitForEvent(
            page,
            page.locator('#createTypeModal [data-bs-dismiss="modal"]').first(),
            '#createTypeModal',
            'hidden.bs.modal'
        );

        // 7b. Bestehenden Termin-Typ bearbeiten
        const editTypeTrigger = page.locator('[data-bs-target^="#editTypeModal"]').first();
        const editTypeTarget = await editTypeTrigger.getAttribute('data-bs-target');
        await clickAndWaitForEvent(page, editTypeTrigger, editTypeTarget, 'shown.bs.modal');
        await shot(page, '12-event-type-edit-modal', { fullPage: false });
        await clickAndWaitForEvent(
            page,
            page.locator(`${editTypeTarget} [data-bs-dismiss="modal"]`).first(),
            editTypeTarget,
            'hidden.bs.modal'
        );

        // 7c. Loeschabfrage mit dem Hinweis auf die betroffenen Termine
        const deleteTypeTrigger = page.locator('[data-bs-target^="#deleteTypeModal"]').first();
        const deleteTypeTarget = await deleteTypeTrigger.getAttribute('data-bs-target');
        await clickAndWaitForEvent(page, deleteTypeTrigger, deleteTypeTarget, 'shown.bs.modal');
        await shot(page, '13-event-type-delete-modal', { fullPage: false });
        await clickAndWaitForEvent(
            page,
            page.locator(`${deleteTypeTarget} [data-bs-dismiss="modal"]`).first(),
            deleteTypeTarget,
            'hidden.bs.modal'
        );

        // 8. Anwesenheitsliste
        await page.goto(`${BASE_URL}/events?view=list&show_old_events=1`, { waitUntil: 'networkidle' });
        const attendanceLink = page.locator('#eventsTable tbody tr a', { hasText: 'Anwesenheit' }).first();
        await attendanceLink.click();
        await page.waitForLoadState('networkidle');
        await page.locator('.attendance-status-group').first().waitFor({ state: 'visible' });
        await shot(page, '08-attendance-list');

        // 9. Anmeldungen-Übersicht
        await page.goto(`${BASE_URL}/registrations`, { waitUntil: 'networkidle' });
        await page.locator('[data-registration-card]').first().waitFor({ state: 'visible' });
        await shotCapped(page, '09-registrations-list');

        // 10. Anmeldung-Detail (Vertretung/Proxy-Ansicht als Admin)
        // Ein noch offener Termin, damit die Detailseite das Antwortformular zeigt.
        const registrationHref = await page.locator('[data-registration-card]')
            .filter({ has: page.locator('form.registration-self-form') })
            .first()
            .locator('a.event-plan__title')
            .getAttribute('href');
        await page.goto(`${BASE_URL}${registrationHref}`, { waitUntil: 'networkidle' });
        await shot(page, '10-registration-detail');

        console.log('Fertig: alle Termine-Screenshots erstellt.');
    } finally {
        await browser.close();
    }
}

main().catch((err) => {
    console.error(err);
    process.exitCode = 1;
});
