// Deterministische Daten für das Umfrage-Szenario. Eigene Mitglieder statt der
// Fixture-MEMBERS: Das Erstlauf-Szenario legt jene an, und beide laufen parallel.

export const POLL_PASSWORD = 'Umfrage-Pass-1234!';

// Der Bootstrap-Admin hält "Umfragen verwalten" nicht (die Migration vergibt das Recht an
// keine bestehende Rolle). Angelegt wird deshalb von einem Mitglied mit eigener Rolle.
export const POLL_MANAGER_ROLE = {
    name: 'Umfragen E2E',
    permissions: ['can_manage_polls'],
};

export const POLL_MANAGER = {
    firstName: 'Grete',
    lastName: 'Umfrageleitung',
    email: 'grete.umfrageleitung@chor.local',
    role: POLL_MANAGER_ROLE.name,
    group: 'Sopran',
    sub: 'Sopran 2',
};

// Stimmt ab und darf danach keine Erinnerung bekommen.
export const VOTER = {
    firstName: 'Jürgen',
    lastName: 'Strauß',
    email: 'juergen.strauss@chor.local', // naming:ascii
    group: 'Bass',
    sub: 'Bass 1',
};

// Stimmt nicht ab und wird erinnert.
export const LATECOMER = {
    firstName: 'Bärbel',
    lastName: 'Öztürk',
    email: 'baerbel.oeztuerk@chor.local', // naming:ascii
    group: 'Alt',
    sub: 'Alt 2',
};

export const REMINDER_POLL = {
    title: 'Chorfahrt im Herbst: Bus oder Bahn?',
    options: ['Bus', 'Bahn'],
    // Frist in zwei Tagen, Erinnerung drei Tage vorher: Die Umfrage liegt sofort im Fenster.
    closesInDays: 2,
    reminderDays: '3',
};

export const VALIDATION_POLL = {
    title: 'Notenmappen: Farbe für die neue Auflage?',
    options: ['Schwarz', 'Dunkelgrün'],
    closesInDays: 10,
};

/** Datum in `days` Tagen als YYYY-MM-DD in Ortszeit, wie es das Datumsfeld erwartet. */
export function isoDateInDays(days) {
    const date = new Date();
    date.setDate(date.getDate() + days);
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    return `${date.getFullYear()}-${month}-${day}`;
}
