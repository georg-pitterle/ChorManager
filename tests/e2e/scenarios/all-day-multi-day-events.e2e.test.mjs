import { test, expect } from '@playwright/test';
import { REHEARSAL_WEEKEND, BLOCKER } from '../data/allDayEvents.mjs';
import { createEvent, findEventId } from '../steps/events.mjs';

// Ganz- und mehrtägige Termine über das echte Formular: Anlegen, Anzeige in Liste und
// Detail, Bearbeiten ohne vorausgewählte Benachrichtigung, Blocker später mit Uhrzeit.
test.describe.configure({ mode: 'serial' });

test('Termine: mehrtägiger Termin zeigt Ende mit Wochentag', async ({ page }) => {
    await createEvent(page, REHEARSAL_WEEKEND);

    await page.goto('/events?view=list');
    const row = page.locator('tr', { hasText: REHEARSAL_WEEKEND.title });
    await expect(row).toContainText(REHEARSAL_WEEKEND.expectedTimeLabel);

    const id = await findEventId(page, REHEARSAL_WEEKEND.title);
    await page.goto(`/events/${id}`);
    await expect(page.locator('main')).toContainText(REHEARSAL_WEEKEND.expectedWhenLabel);
});

test('Termine: ganztägiger Blocker zeigt „ganztägig“', async ({ page }) => {
    await createEvent(page, BLOCKER);

    await page.goto('/events?view=list');
    const row = page.locator('tr', { hasText: BLOCKER.title });
    await expect(row).toContainText(BLOCKER.expectedTimeLabel);
});

test('Termine: Bearbeiten wählt die Benachrichtigung nicht vor, Blocker bekommt Uhrzeit', async ({ page }) => {
    const id = await findEventId(page, BLOCKER.title);
    await page.goto(`/events/${id}/edit`);

    await expect(page.locator('input[name="notify_members"]')).not.toBeChecked();
    await expect(page.locator('input[name="is_all_day"]')).toBeChecked();
    await expect(page.locator('[data-event-time-fields]')).toBeHidden();

    await page.locator('input[name="is_all_day"]').uncheck();
    await expect(page.locator('[data-event-time-fields]')).toBeVisible();
    await page.locator('input[name="start_time"]').fill(BLOCKER.laterStartTime);
    await page.locator('input[name="end_time"]').fill(BLOCKER.laterEndTime);
    await page.locator('button[type="submit"]', { hasText: 'Änderungen speichern' }).click();
    await page.waitForURL(/\/events(\/\d+)?$/);

    await page.goto('/events?view=list');
    const row = page.locator('tr', { hasText: BLOCKER.title });
    await expect(row).toContainText(BLOCKER.expectedLaterTimeLabel);
    await expect(row).not.toContainText('ganztägig');
});
