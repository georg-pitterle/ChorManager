import { test, expect } from '@playwright/test';
import {
    LATECOMER,
    POLL_MANAGER,
    POLL_MANAGER_ROLE,
    POLL_PASSWORD,
    REMINDER_POLL,
    VALIDATION_POLL,
    VOTER,
    isoDateInDays,
} from '../data/polls.mjs';
import {
    backdatePollStart,
    createPoll,
    pollsModuleEnabled,
    runNotificationReminders,
    submitNewPoll,
    voteFor,
} from '../steps/polls.mjs';
import { createRole } from '../steps/roles.mjs';
import { createMemberWithForeignRole } from '../steps/members.mjs';
import { login } from '../steps/auth.mjs';
import { setMemberPassword } from '../steps/authz.mjs';
import { newBrowserContext } from '../steps/browser.mjs';

// Erinnerung vor Umfrageende: Die Vorlaufzeit steht im Umfrage-Formular, und die
// stündliche Routine erinnert nur, wer bis dahin nicht teilgenommen hat.

/** Eigene Sitzung als Mitglied; der Kontext erbt sonst den Admin-storageState. */
async function asMember(browser, member, action) {
    const context = await newBrowserContext(browser);
    await context.clearCookies();
    const page = await context.newPage();
    try {
        await login(page, { email: member.email, password: POLL_PASSWORD });
        return await action(page);
    } finally {
        await context.close();
    }
}

test('Umfrage-Erinnerung: Vorlaufzeit im Formular, Erinnerung nur an wer noch fehlt', async ({ page, browser }) => {
    test.setTimeout(180_000);
    test.skip(!(await pollsModuleEnabled(page)), 'FEATURE_POLLS ist in dieser Umgebung aus.');

    await test.step('Als Admin: Rolle mit "Umfragen verwalten" und drei Mitglieder', async () => {
        await createRole(page, POLL_MANAGER_ROLE);
        for (const member of [POLL_MANAGER, VOTER, LATECOMER]) {
            await createMemberWithForeignRole(page, member);
            setMemberPassword(member.email, POLL_PASSWORD);
        }
    });

    const pollId = await asMember(browser, POLL_MANAGER, async (managerPage) => {
        await test.step('Vorlaufzeit: Vorgabe 3, 31 abgewiesen, 0 gespeichert', async () => {
            await managerPage.goto('/polls/create');
            await expect(managerPage.locator('#poll_reminder_days_before')).toHaveValue('3');

            const poll = { ...VALIDATION_POLL, closesOn: isoDateInDays(VALIDATION_POLL.closesInDays) };
            await submitNewPoll(managerPage, { ...poll, reminderDays: '31' });
            await expect(managerPage.locator('.alert-danger[role="alert"]'))
                .toHaveText('Die Erinnerung braucht eine ganze Zahl von 0 bis 30 Tagen.');

            const quietPollId = await createPoll(managerPage, { ...poll, reminderDays: '0' });
            await managerPage.goto(`/polls/${quietPollId}/edit`);
            await expect(managerPage.locator('#poll_reminder_days_before')).toHaveValue('0');
        });

        return test.step('Umfrage mit Frist in zwei Tagen, Erinnerung drei Tage vorher', () => createPoll(managerPage, {
            ...REMINDER_POLL,
            closesOn: isoDateInDays(REMINDER_POLL.closesInDays),
        }));
    });

    await test.step('Ein Mitglied stimmt ab, das andere nicht', async () => {
        await asMember(browser, VOTER, (memberPage) => voteFor(memberPage, pollId, REMINDER_POLL.options[1]));
    });

    await test.step('Erinnerungs-Routine läuft am Tag nach dem Start', () => {
        backdatePollStart(pollId);
        runNotificationReminders();
    });

    const reminder = `Umfrage endet bald: ${REMINDER_POLL.title}`;
    await test.step('Wer noch fehlt, findet die Erinnerung', async () => {
        await asMember(browser, LATECOMER, async (memberPage) => {
            await memberPage.goto('/notifications');
            await expect(memberPage.locator('.notification-item', { hasText: reminder })).toHaveCount(1);
        });
    });

    await test.step('Wer abgestimmt hat, bekommt keine', async () => {
        await asMember(browser, VOTER, async (memberPage) => {
            await memberPage.goto('/notifications');
            // Die Startmeldung ist da - die Erinnerung nicht.
            await expect(memberPage.locator('.notification-item', { hasText: `Neue Umfrage: ${REMINDER_POLL.title}` }))
                .toHaveCount(1);
            await expect(memberPage.locator('.notification-item', { hasText: reminder })).toHaveCount(0);
        });
    });
});
