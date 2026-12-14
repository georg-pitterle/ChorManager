'use strict';

/**
 * Erstellt Screenshots der Benachrichtigungen (Einstellungen und Glocke) für die
 * How-To-Dokumentation (help/notifications/docs/).
 *
 * Nutzung:
 *   node help/notifications/scripts/screenshot.js
 *
 * Optional per Umgebungsvariable überschreibbar:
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

// Normale Seiten: volle Seite inklusive Scroll-Inhalt.
async function shot(page, name) {
    const filePath = path.join(IMAGES_DIR, `${name}.png`);
    await page.screenshot({ path: filePath, fullPage: true });
    console.log(`gespeichert: ${path.relative(process.cwd(), filePath)}`);
}

/**
 * Bei offenem Modal: genau ein Viewport-Frame. fullPage zeichnet
 * position:fixed-Elemente sonst bei jeder Scroll-Position neu ein.
 */
async function shotModal(page, name) {
    const filePath = path.join(IMAGES_DIR, `${name}.png`);
    await page.screenshot({ path: filePath, fullPage: false });
    console.log(`gespeichert: ${path.relative(process.cwd(), filePath)}`);
}

/**
 * Lange Seiten auf eine lesbare Höhe beschneiden. Die Verwaltungsseite trägt
 * alle Einstellungen der Anwendung; für die Doku zählt der Abschnitt, um den
 * es geht, nicht die restlichen zweitausend Pixel.
 */
async function shotClipped(page, name, selector, padding = 24) {
    const box = await page.locator(selector).boundingBox();
    const filePath = path.join(IMAGES_DIR, `${name}.png`);
    const x = Math.max(0, box.x - padding);

    // fullPage, damit der Ausschnitt auch unterhalb des Viewports gerendert ist -
    // ein reiner clip auf eine ungescrollte Stelle bliebe sonst weiss.
    await page.screenshot({
        path: filePath,
        fullPage: true,
        clip: {
            x,
            y: Math.max(0, box.y - padding),
            width: Math.min(VIEWPORT.width - x, box.width + padding * 2),
            height: box.height + padding * 2,
        },
    });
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

/**
 * Das gebündelte bootstrap.bundle.min.js feuert `shown.bs.tab` schon vor dem
 * Ende der Opacity-Transition - deshalb auf den Render-Zustand pollen.
 */
async function clickAndWaitForTabPane(page, triggerLocator, paneSelector) {
    await triggerLocator.click();
    await page.waitForFunction((selector) => {
        const el = document.querySelector(selector);
        if (!el) {
            return false;
        }
        return el.classList.contains('show')
            && el.classList.contains('active')
            && parseFloat(getComputedStyle(el).opacity) >= 0.99;
    }, paneSelector);
}

async function main() {
    fs.mkdirSync(IMAGES_DIR, { recursive: true });

    // Volles Chromium statt der Headless-Shell: Nur dort gilt eine erteilte
    // Benachrichtigungs-Erlaubnis. --ignore-certificate-errors: Ohne vertrautes
    // Zertifikat registriert Chromium keinen Service Worker, und ohne ihn
    // erscheint die Push-Leiste nie.
    const browser = await chromium.launch({
        channel: 'chromium',
        args: ['--ignore-certificate-errors'],
        env: { ...process.env, LANG: 'de_AT.UTF-8' },
    });
    const context = await browser.newContext({
        locale: 'de-AT',
        viewport: VIEWPORT,
        isMobile: false,
        hasTouch: false,
        deviceScaleFactor: 1,
        ignoreHTTPSErrors: true,
    });
    await prepareSidebarForScreenshots(context);
    // Headless meldet Benachrichtigungen sonst als blockiert - die Leiste bliebe aus.
    await context.grantPermissions(['notifications'], { origin: BASE_URL });
    const page = await context.newPage();

    try {
        await login(page);

        // 6. Die Push-Leiste über dem Inhalt. Sie erscheint nur, wenn die
        // Instanz VAPID-Schlüssel hat und der Browser Push kann.
        await page.goto(`${BASE_URL}/dashboard`, { waitUntil: 'networkidle' });
        const pushBanner = page.locator('[data-push-banner]');
        await pushBanner.waitFor({ state: 'visible' });
        await shotClipped(page, '06-push-banner', '[data-push-banner]');

        // Für die übrigen Bilder die Leiste ausblenden, wie nach "Nicht mehr anzeigen".
        await page.evaluate(() => localStorage.setItem('chormanager.pushBanner.dismissed', '1'));

        // 1. Profil-Reiter mit den einzelnen Anlässen
        await page.goto(`${BASE_URL}/profile`, { waitUntil: 'networkidle' });
        await clickAndWaitForTabPane(page, page.locator('#tab-notifications'), '#pane-notifications');
        await shot(page, '01-profile-notifications');

        // 2. Verwaltung: die installationsweiten Schalter
        await page.goto(`${BASE_URL}/settings`, { waitUntil: 'networkidle' });
        await page.locator('#settings-notifications').waitFor({ state: 'visible' });
        await shotClipped(page, '02-settings-notifications', '#settings-notifications');

        // 3. Das Häkchen im Termin-Formular
        await page.goto(`${BASE_URL}/events`, { waitUntil: 'networkidle' });
        await clickAndWaitForEvent(
            page,
            page.locator('[data-bs-target="#addEventModal"]'),
            '#addEventModal',
            'shown.bs.modal'
        );
        await page.locator('#notify-members-create').scrollIntoViewIfNeeded();
        await shotModal(page, '03-event-notify-checkbox');

        // 4. Die Glocke in der Kopfzeile, aufgeklappt. Die Liste lädt erst beim Öffnen.
        await page.goto(`${BASE_URL}/dashboard`, { waitUntil: 'networkidle' });
        await clickAndWaitForEvent(
            page,
            page.locator('.notification-bell-trigger'),
            '[data-notification-bell]',
            'shown.bs.dropdown'
        );
        await page.waitForFunction(() => {
            const list = document.querySelector('[data-notification-bell-list]');
            return list && !list.textContent.includes('Wird geladen');
        });
        await shotModal(page, '04-bell-dropdown');

        // 5. Die Seite mit allen Benachrichtigungen
        await page.goto(`${BASE_URL}/notifications`, { waitUntil: 'networkidle' });
        await shot(page, '05-notifications-page');

        console.log('Fertig: alle Screenshots zu den Benachrichtigungen erstellt.');
    } finally {
        await browser.close();
    }
}

main().catch((error) => {
    console.error(error);
    process.exitCode = 1;
});
