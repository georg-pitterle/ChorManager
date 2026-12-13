// Feste Termine in der Zukunft, damit sie in Liste und Plan als kommend erscheinen.
// 14.06.2030 ist ein Freitag, 22.06.2030 ein Samstag.

export const REHEARSAL_WEEKEND = {
    title: 'E2E Probenwochenende Stift Seckau',
    date: '2030-06-14',
    endDate: '2030-06-16',
    startTime: '18:00',
    endTime: '14:00',
    type: 'Probe',
    expectedTimeLabel: '18:00 Uhr – So 16.06. 14:00 Uhr',
    expectedWhenLabel: 'Fr 14.06.2030, 18:00 Uhr – So 16.06. 14:00 Uhr',
};

export const BLOCKER = {
    title: 'E2E Konzert Pfarrkirche (Uhrzeit folgt)',
    date: '2030-06-22',
    allDay: true,
    type: 'Auftritt',
    expectedTimeLabel: 'ganztägig',
    // Später bekommt der Blocker seine Uhrzeit.
    laterStartTime: '19:30',
    laterEndTime: '21:30',
    expectedLaterTimeLabel: '19:30–21:30 Uhr',
};
