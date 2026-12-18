// Deterministische Daten für das Programmplaner-Szenario.

export const PROGRAM_PROJECT = {
    name: 'E2E Frühjahrskonzert',
    description: 'Projekt für den Programmplaner',
    startDate: '2030-02-01',
    endDate: '2030-06-30',
};

export const PROGRAM_EVENT = {
    title: 'E2E Konzert mit Gastchor',
    date: '2030-05-18',
    startTime: '19:30',
    endTime: '21:30',
    type: 'Auftritt',
};

// Zwei Projektlieder: eines mit Dauer, eines ohne ("Dauer fehlt").
export const PROGRAM_SONGS = [
    { title: 'E2E Abendlied', composer: 'J. Rheinberger', duration: '3:30' },
    { title: 'E2E Shenandoah', composer: 'Traditional', duration: '' },
];

// Diese Länge wird im Planer nachgetragen und muss danach im Repertoire stehen.
export const SHENANDOAH_DURATION = '2:30';

export const GUEST_SONG = {
    title: 'E2E Northern Lights',
    composer: 'Ola Gjeilo',
    performers: 'Gastchor Vokalwerk',
    duration: '4:30',
};

export const CHANGEOVER = {
    title: 'E2E Umbau für den Gastchor',
    notes: 'Podest raus, zwei Standmikros nach vorne.',
    duration: '2',
};
