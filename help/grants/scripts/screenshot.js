'use strict';

/**
 * Erstellt Screenshots für das Hilfethema "Förderungen" (help/grants/docs/).
 *
 * Nutzung (im ddev-Container, nach reset-and-seed):
 *   ddev exec node help/grants/scripts/screenshot.js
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
const PERIOD = 'from=2025-09-01&to=2026-08-31';

const VIEWPORT = { width: 1440, height: 900 };

async function shot(page, name) {
    const filePath = path.join(IMAGES_DIR, `${name}.png`);
    await page.screenshot({ path: filePath, fullPage: true });
    console.log(`gespeichert: ${path.relative(process.cwd(), filePath)}`);
}

// Bei offenem Modal: ein einzelnes Viewport-Bild, kein Scroll-Stitching.
async function shotModal(page, name) {
    const filePath = path.join(IMAGES_DIR, `${name}.png`);
    await page.screenshot({ path: filePath, fullPage: false });
    console.log(`gespeichert: ${path.relative(process.cwd(), filePath)}`);
}

async function shotCapped(page, name, maxHeight = 1400) {
    const fullHeight = await page.evaluate(() => Math.ceil(document.documentElement.scrollHeight));
    const height = Math.min(fullHeight, maxHeight);
    const filePath = path.join(IMAGES_DIR, `${name}.png`);
    await page.screenshot({ path: filePath, fullPage: true, clip: { x: 0, y: 0, width: VIEWPORT.width, height } });
    console.log(`gespeichert: ${path.relative(process.cwd(), filePath)} (${VIEWPORT.width}x${height})`);
}

// Ein Abschnitt aus einer Ganzseitenaufnahme (feste Kopfleiste verdeckt sonst den Rand).
async function shotElement(locator, name) {
    const filePath = path.join(IMAGES_DIR, `${name}.png`);
    const box = await locator.evaluate((el) => {
        const rect = el.getBoundingClientRect();
        return {
            x: Math.floor(rect.left + window.scrollX),
            y: Math.floor(rect.top + window.scrollY),
            width: Math.ceil(rect.width),
            height: Math.ceil(rect.height),
        };
    });
    await locator.page().screenshot({ path: filePath, fullPage: true, clip: box });
    console.log(`gespeichert: ${path.relative(process.cwd(), filePath)} (${box.width}x${box.height})`);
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
    await context.addInitScript(() => {
        const style = document.createElement('style');
        style.textContent = '[data-install-banner] { display: none !important; }';
        document.addEventListener('DOMContentLoaded', () => document.head.appendChild(style));
    });
    const page = await context.newPage();

    try {
        await login(page);

        // 01. Übersicht der laufenden Kosten: Zeitraum, Downloads, Postenzeilen (zugeklappt)
        await page.goto(`${BASE_URL}/grants?${PERIOD}`, { waitUntil: 'networkidle' });
        await page.locator('.grant-items').waitFor({ state: 'visible' });
        await shotCapped(page, '01-running-costs', 1300);

        // 02. Ein Posten aufgeklappt: Rechnungen samt Beleg-Links
        const firstItem = page.locator('details.grant-item').first();
        await firstItem.locator('summary').click();
        await page.waitForFunction(() => document.querySelector('details.grant-item').open);
        await shotElement(page.locator('.grant-items'), '02-item-expanded');
        await firstItem.locator('summary').click();

        // 03. Downloads mit aufgeklappter Vorab-Prüfung
        const check = page.locator('details.grant-portal-check').first();
        await check.evaluate((el) => { el.open = true; });
        await shotElement(page.locator('.grant-downloads').first(), '03-portal-check');

        // 04. Hinweis: Ausgaben ohne Posten bzw. mit mehreren möglichen Posten (aufgeklappt)
        const hint = page.locator('.grant-hint');
        if (await hint.count() > 0) {
            await hint.locator('details').evaluateAll((els) => els.forEach((el) => { el.open = true; }));
            await shotElement(hint.first(), '04-hint-without-item');
        } else {
            console.log('Hinweis: kein Hinweis-Block im Zeitraum vorhanden, 04 übersprungen.');
        }

        // 05. Posten verwalten
        await page.goto(`${BASE_URL}/grants/items`, { waitUntil: 'networkidle' });
        await page.locator('.grant-item-list').waitFor({ state: 'visible' });
        await shotCapped(page, '05-items', 1500);

        // 06. Gruppe zu Posten
        await shotElement(
            page.locator('section[aria-labelledby="grant-groups-title"]'),
            '06-group-to-item'
        );

        // 07. Posten bearbeiten (Modal)
        const editButton = page.locator('button[data-bs-target^="#grantItemEditModal"]').first();
        const modalSelector = await editButton.getAttribute('data-bs-target');
        await clickAndWaitForEvent(page, editButton, modalSelector, 'shown.bs.modal');
        await shotModal(page, '07-item-edit-modal');
        await clickAndWaitForEvent(
            page,
            page.locator(`${modalSelector} .btn-outline-secondary[data-bs-dismiss="modal"]`),
            modalSelector,
            'hidden.bs.modal'
        );

        // 08. Tab "Projekte" der Förderübersicht
        await page.goto(`${BASE_URL}/grants?${PERIOD}`, { waitUntil: 'networkidle' });
        await page.locator('#tab-projects').click();
        await page.waitForFunction(() => {
            const pane = document.querySelector('#pane-projects');
            return pane.classList.contains('show') && getComputedStyle(pane).opacity === '1';
        });
        await shotCapped(page, '08-tab-projects', 420);

        // 09. Förderprojekte: Liste und Neues Projekt
        await page.goto(`${BASE_URL}/grants/projects`, { waitUntil: 'networkidle' });
        await page.locator('#grant-project-list').waitFor({ state: 'visible' });
        await shotCapped(page, '09-projects', 1300);

        // 10. Projekt: Abrechnung (mit aufgeklappten Rechnungen des ersten Postens)
        await page.locator('#grant-project-list a').first().click();
        await page.locator('#grant-settlement').waitFor({ state: 'visible' });
        await page.locator('#grant-settlement .grant-settlement-invoices details').first().evaluate((el) => {
            el.open = true;
        });
        await shotElement(
            page.locator('section[aria-labelledby="grant-settlement-title"]'),
            '10-project-settlement'
        );

        // 11. Projekt: Kostenplan
        await shotElement(
            page.locator('section[aria-labelledby="grant-plan-title"]'),
            '11-project-plan'
        );

        // 12. Projekt: Stammdaten und Kostenvoranschläge
        await shotElement(
            page.locator('section[aria-labelledby="grant-project-data-title"]'),
            '12-project-data'
        );

        // 13. Kassabuch: Buchungsdialog mit dem Feld "Posten für Förderungen"
        await page.goto(`${BASE_URL}/finances`, { waitUntil: 'networkidle' });
        await page.locator('#financesTable').waitFor({ state: 'visible' });
        const expenseRow = page.locator('#financesTable tr[data-finance-id]').filter({
            has: page.locator('[data-action="edit-finance"]'),
        }).filter({ hasNot: page.locator('.text-success') }).first();
        await clickAndWaitForEvent(
            page,
            expenseRow.locator('[data-action="edit-finance"]'),
            '#financeModal',
            'shown.bs.modal'
        );
        await page.locator('#grant_item_select').scrollIntoViewIfNeeded();
        await shotModal(page, '13-booking-dialog');
        await clickAndWaitForEvent(
            page,
            page.locator('#financeModal .btn-outline-secondary[data-bs-dismiss="modal"]'),
            '#financeModal',
            'hidden.bs.modal'
        );

        // 14. Kassabuch: Stapelleiste mit Posten setzen
        await page.goto(`${BASE_URL}/finances`, { waitUntil: 'networkidle' });
        // Nur Ausgaben zeigen (Filter „Betrag“ → „Ausgaben“), damit die drei Haken untereinander stehen.
        const amountFilter = page.locator('button[aria-label="Betrag filtern"]:visible').first();
        await amountFilter.click();
        await page.locator('.table-range-filter__kind label:visible', { hasText: 'Ausgaben' }).click();
        await page.keyboard.press('Escape');
        const boxes = page.locator('#financesTable tr[data-finance-amount^="-"]:visible input[data-finance-select]');
        for (let i = 0; i < 3; i++) {
            await boxes.nth(i).check();
        }
        await page.locator('#financeSelectionBar').waitFor({ state: 'visible' });
        await page.locator('#financesTable').evaluate((el) => {
            window.scrollTo({ top: el.getBoundingClientRect().top + window.scrollY - 220, behavior: 'instant' });
        });
        await shotModal(page, '14-bulk-grant-item');

        console.log('Fertig: alle Förder-Screenshots erstellt.');
    } finally {
        await browser.close();
    }
}

main().catch((error) => {
    console.error(error);
    process.exit(1);
});
