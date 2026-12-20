'use strict';

/**
 * Erstellt Screenshots des Programmplaners (Übersicht, Anlegen, Planer, Punkt
 * hinzufügen/bearbeiten, Ausgabe) für die Hilfe (help/programs/docs/).
 *
 * Nutzung:
 *   node help/programs/scripts/screenshot.js
 *
 * Optional per Umgebungsvariable überschreibbar:
 *   BASE_URL   Basis-URL der Dev-Umgebung (Default: https://chormanager.ddev.site)
 *   LOGIN_EMAIL, LOGIN_PASSWORD  Seed-Anmeldedaten
 *
 * Es werden keine Daten angelegt oder geändert: Formulare werden nur geöffnet.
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

/** Lange Seiten auf eine brauchbare Höhe beschneiden. */
async function shotCapped(page, name, maxHeight = 1400) {
    const fullHeight = await page.evaluate(() => Math.ceil(document.documentElement.scrollHeight));
    const height = Math.min(fullHeight, maxHeight);
    const filePath = path.join(IMAGES_DIR, `${name}.png`);
    await page.screenshot({ path: filePath, fullPage: true, clip: { x: 0, y: 0, width: VIEWPORT.width, height } });
    console.log(`gespeichert: ${path.relative(process.cwd(), filePath)} (${VIEWPORT.width}x${height})`);
}

/** Ein einzelnes Element; die feste Leiste oben wird dafür ausgeblendet. */
async function shotElement(page, name, locator) {
    await locator.scrollIntoViewIfNeeded();
    const styleHandle = await page.addStyleTag({
        content: '.app-topbar { display: none !important; }',
    });
    const filePath = path.join(IMAGES_DIR, `${name}.png`);
    await locator.screenshot({ path: filePath });
    await styleHandle.evaluate((node) => node.remove());
    console.log(`gespeichert: ${path.relative(process.cwd(), filePath)}`);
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

/** Sucht einen Termin ohne Programm: nur dort zeigt /programs/create das Formular. */
async function findEventWithoutProgram(page) {
    for (let id = 1; id <= 80; id += 1) {
        const response = await page.goto(`${BASE_URL}/programs/create?event_id=${id}`, { waitUntil: 'networkidle' });
        if (response && response.status() === 200 && new URL(page.url()).pathname === '/programs/create') {
            return id;
        }
    }
    throw new Error('Kein Termin ohne Programm gefunden.');
}

async function main() {
    fs.mkdirSync(IMAGES_DIR, { recursive: true });

    const browser = await chromium.launch({ env: { ...process.env, LANG: 'de_AT.UTF-8' } });
    const context = await browser.newContext({
        locale: 'de-AT',
        viewport: VIEWPORT,
        isMobile: false,
        hasTouch: false,
        deviceScaleFactor: 1,
        ignoreHTTPSErrors: true,
    });
    await prepareSidebarForScreenshots(context);
    // Die Leiste "Als Web-App installieren" gehört nicht auf die Bilder.
    await context.addInitScript(() => {
        const style = document.createElement('style');
        style.textContent = '[data-install-banner] { display: none !important; }';
        document.addEventListener('DOMContentLoaded', () => document.head.appendChild(style));
    });
    const page = await context.newPage();

    try {
        await login(page);

        // 1. Übersicht (kommende Termine; gibt es keine, die vergangenen)
        await page.goto(`${BASE_URL}/programs`, { waitUntil: 'networkidle' });
        if (await page.locator('table').count() === 0) {
            await page.goto(`${BASE_URL}/programs?past=1`, { waitUntil: 'networkidle' });
        }
        await page.locator('table').waitFor({ state: 'visible' });
        await shotCapped(page, '01-list', 700);
        const programHref = await page.locator('table tbody a[href^="/programs/"]').first().getAttribute('href');

        // 2. Anlegen
        const eventId = await findEventWithoutProgram(page);
        await page.goto(`${BASE_URL}/programs/create?event_id=${eventId}`, { waitUntil: 'networkidle' });
        await page.locator('#program-project').waitFor({ state: 'visible' });
        await shotCapped(page, '02-create', VIEWPORT.height);

        // 3. Planer
        await page.goto(`${BASE_URL}${programHref}`, { waitUntil: 'networkidle' });
        await page.locator('[data-program-items]').waitFor({ state: 'visible' });
        await shotCapped(page, '03-planner', 1500);

        // 4. Punkt bearbeiten: erster Liedpunkt, Zeile per Klick aufgeklappt
        const songRow = page.locator('.program-item[data-type="song"]').first();
        await songRow.locator('.program-item-main').click();
        await songRow.locator('.program-item-editor-actions').waitFor({ state: 'visible' });
        await shotElement(page, '04-edit-item', songRow);
        await songRow.locator('[data-editor-close]').click();

        // 5. Einfügen: Pause in der Palette gewählt, Einfügestellen im Ablauf sichtbar.
        // Nur angesehen, nicht eingefügt: Abbrechen per Escape.
        await page.locator('[data-palette-type="break"]').click();
        await page.locator('[data-slot]').first().waitFor({ state: 'visible' });
        await page.mouse.move(0, 0);
        await shotCapped(page, '05-insert', 1100);
        await page.keyboard.press('Escape');

        // 6. Ausgabe samt Programmheft-Text
        const output = page.locator('section.program-export');
        await output.locator('summary').click();
        await output.locator('textarea').waitFor({ state: 'visible' });
        await shotElement(page, '06-output', output);

        console.log('Fertig: alle Programm-Screenshots erstellt.');
    } finally {
        await browser.close();
    }
}

main().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
