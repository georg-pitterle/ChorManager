// Deterministische Testdaten für das Förderungen-Szenario.
//
// Die 17 Startposten legt die Migration an; das Szenario verwendet nur "Notenkauf",
// "Raummiete Konzert" und "Werbung" davon. Gruppennamen bekommen je Lauf ein
// Suffix, damit sich wiederholte Läufe mit E2E_KEEP_DB=1 nicht ins Gehege kommen.

const RUN = Date.now().toString(36);

export const GRANT_ITEMS = {
    sheetMusic: 'Notenkauf',
    venue: 'Raummiete Konzert',
    advertising: 'Werbung',
};

export const RUNNING_COSTS = {
    group: `Notenmaterial ${RUN}`,
    description: 'Noten Adventkonzert',
    amount: '123,45',
    // 12345 * 50 / 100 = 6172,5 Cent -> kaufmännisch gerundet 61,73
    gross: 123.45,
    creditedAtHalf: 61.73,
};

export const GRANT_PROJECT = {
    name: `Chorkonzert Förderung ${RUN}`,
    group: `Förderprojekt ${RUN}`,
    plan: [
        { item: GRANT_ITEMS.venue, amount: '800,00' },
        { item: GRANT_ITEMS.advertising, amount: '250,50' },
    ],
    expense: {
        description: 'Plakate Konzert',
        item: GRANT_ITEMS.advertising,
        amount: '99,90',
        actual: 99.9,
    },
};

/**
 * Eigenes Konto je Szenario-Test mit Stichtag zum Geschäftsjahresbeginn: Die Standardkonten
 * haben als Stichtag den Tag der Einrichtung, Zahlungen davor lehnt das Kassabuch ab.
 */
export function grantAccount(fiscalWindow, suffix) {
    return {
        name: `Konto Förderungen ${suffix} ${RUN}`,
        type: 'bank',
        iban: '',
        openingBalance: '1.000,00',
        openingDate: fiscalWindow.start.toISOString().slice(0, 10),
        sortOrder: 20,
    };
}
