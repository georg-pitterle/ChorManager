// Deterministische Daten für das Newsletter-Szenario.
//
// Die E2E-DB ist bei jedem Lauf frisch, aber alle Szenarien teilen sie und laufen parallel.
// Deshalb:
//  - eigenes E-Mail-Präfix "nl." für jede Person, damit nichts mit anderen Szenarien kollidiert
//  - Empfängerzahlen werden im Szenario nur dort exakt geprüft, wo die Quelle allein aus
//    eigenen Daten besteht (eigenes Projekt, einzeln gewählte Personen). Die Quelle "Rolle"
//    umfasst auch Personen anderer Szenarien und wird deshalb nicht auf eine feste Zahl geprüft.

// Die Newsletter-Titel tragen eine Lauf-Kennung: Die Datenbank ist bei jedem Lauf frisch, der
// Mailpit-Posteingang aber nicht. Ohne die Kennung würden Mails früherer Läufe unter demselben
// Betreff gefunden und die Zustellprüfung verfälschen.
const RUN = Math.random().toString(36).slice(2, 8);

// Beide Redakteure brauchen das Recht "Newsletter verwalten". Laut Seed der Initial-Migration
// haben die Rollen "Vorstand" und "Chorleitung" can_manage_newsletters = 1; das Szenario
// verifiziert das zur Laufzeit gegen die DB, statt sich darauf zu verlassen.
export const EDITOR_PRIMARY = {
    firstName: 'Ruth',
    lastName: 'Schreiberin',
    email: 'nl.ruth.schreiberin@chor.local',
    role: 'Vorstand',
    group: 'Sopran',
    sub: 'Sopran 1',
};

export const EDITOR_SECOND = {
    firstName: 'Tobias',
    lastName: 'Mitschreiber',
    email: 'nl.tobias.mitschreiber@chor.local',
    role: 'Chorleitung',
    group: 'Tenor',
    sub: 'Tenor 1',
};

// Empfänger. PROJECT_MEMBERS landen im Testprojekt, OUTSIDER bleibt bewusst draußen und
// dient als Gegenprobe: er darf über die Projektquelle NICHT erreicht werden.
export const PROJECT_MEMBERS = [
    { firstName: 'Miriam', lastName: 'Fröhlich', email: 'nl.miriam.froehlich@chor.local', group: 'Alt', sub: 'Alt 1' },
    { firstName: 'Susanne', lastName: 'Käufer', email: 'nl.susanne.kaeufer@chor.local', group: 'Alt', sub: 'Alt 2' },
    { firstName: 'Bernd', lastName: 'Größing', email: 'nl.bernd.groessing@chor.local', group: 'Bass', sub: 'Bass 1' }, // naming:ascii - E-Mail bleibt ASCII.
];

export const OUTSIDER = {
    firstName: 'Ottilie',
    lastName: 'Draußen',
    email: 'nl.ottilie.draussen@chor.local', // naming:ascii - E-Mail bleibt ASCII.
    group: 'Sopran',
    sub: 'Sopran 2',
};

export const NEWSLETTER_PASSWORD = 'NewsletterPass1234!';

// Projektzeitraum relativ zum Lauftag: Die Zielgruppen-Auswahl bietet beendete Projekte nicht
// mehr an (AudienceDescriber). Feste Enddaten liefen deshalb ab - am 01.12.2026 fanden drei
// Tests ihr Projekt "Herbstkonzert", "Platzhalterversand" und "Vorschau" nicht mehr in der Liste.
const runDay = (offsetDays) => new Date(Date.now() + offsetDays * 24 * 60 * 60 * 1000).toISOString().slice(0, 10);
const PROJECT_PERIOD = { startDate: runDay(-30), endDate: runDay(90) };

export const NEWSLETTER_PROJECT = {
    name: 'Newsletter-Testprojekt Herbstkonzert',
    description: 'Projekt für das Newsletter-E2E-Szenario.',
    ...PROJECT_PERIOD,
};

// Vorlage, die im zweiten Newsletter geladen wird. Der Text muss eindeutig sein, damit das
// Szenario belegen kann, dass der Vorlageninhalt wirklich im Editor gelandet ist.
export const TEMPLATE = {
    name: 'E2E-Vorlage Konzertankündigung',
    description: 'Vorlage für das Newsletter-E2E-Szenario.',
    marker: 'Vorlagentext für die Konzertankündigung',
};

export const NEWSLETTER_WITHOUT_TEMPLATE = {
    title: `E2E Rundschreiben an das Projekt ${RUN}`,
    marker: 'Frei getippter Inhalt ohne Vorlage.',
};

export const NEWSLETTER_WITH_TEMPLATE = {
    title: `E2E Rundschreiben aus Vorlage ${RUN}`,
};

export const NEWSLETTER_COMBINED = {
    title: `E2E Rundschreiben an mehrere Quellen ${RUN}`,
    marker: 'Inhalt für die kombinierte Empfängerauswahl.',
};

export const NEWSLETTER_WITHOUT_RECIPIENTS = {
    title: `E2E Entwurf ohne Empfänger ${RUN}`,
    marker: 'Dieser Entwurf hat bewusst keine Empfängerquelle.',
};

export const NEWSLETTER_LOCKED = {
    title: `E2E Entwurf für den Sperrtest ${RUN}`,
    marker: 'Wird von zwei Personen gleichzeitig geöffnet.',
};

// --- Newsletter an die Zielgruppe eines Termins ----------------------------------------------
// Praxisfall: Ein Dankeschön zum Auftritt geht an die, für die der Termin galt - nicht an alle.
// Die Quelle "Veranstaltungsteilnehmer" löst seit Review-Lauf 22 die Zielgruppe des Termins auf
// (EventAudienceService::eligibleUsersQuery), nicht die Anwesenheitsliste.

// Datum relativ zum Lauftag, zwei Wochen voraus: Ein festes Datum rutschte mit der Zeit in die
// Vergangenheit, und die Terminliste blendet Vergangenes standardmäßig aus - createEvent fand
// den eben angelegten Termin dann nicht mehr. Die Regel gilt für bevorstehende Termine genauso.
const inTwoWeeks = new Date(Date.now() + 14 * 24 * 60 * 60 * 1000).toISOString().slice(0, 10);

export const CONCERT_EVENT = {
    title: 'E2E Herbstkonzert für den Nachbericht',
    date: inTwoWeeks,
    startTime: '19:00',
    endTime: '21:30',
    type: 'Auftritt',
    // Zielgruppe: genau die beiden Mitwirkenden (Nachnamen, so wie Tom Select sie findet).
    audienceUsers: ['Sängerin', 'Bühnenreif'],
};

export const CONCERT_EDITOR = {
    firstName: 'Regine',
    lastName: 'Nachbericht',
    email: 'nl.regine.nachbericht@chor.local',
    role: 'Vorstand',
    group: 'Alt',
    sub: 'Alt 1',
};

// Zwei Personen in der Zielgruppe, eine außerhalb: Die Quelle "Veranstaltungsteilnehmer" darf
// nur die beiden aus der Zielgruppe erfassen.
export const CONCERT_AUDIENCE = [
    { firstName: 'Hanna', lastName: 'Sängerin', email: 'nl.hanna.saengerin@chor.local', group: 'Sopran', sub: 'Sopran 1' },
    { firstName: 'Ulf', lastName: 'Bühnenreif', email: 'nl.ulf.buehnenreif@chor.local', group: 'Bass', sub: 'Bass 2' },
];

export const CONCERT_OUTSIDER = {
    firstName: 'Elias',
    lastName: 'Krankgemeldet',
    email: 'nl.elias.krankgemeldet@chor.local',
    group: 'Tenor',
    sub: 'Tenor 2',
};

export const NEWSLETTER_EVENT_REPORT = {
    title: `E2E Nachbericht zum Herbstkonzert ${RUN}`,
    marker: 'Danke an alle, die auf der Bühne standen.',
};

// --- Bewährtes Rundschreiben als Vorlage sichern ----------------------------------------------
// Praxisfall: Ein gelungener Newsletter wird zur Vorlage und beim nächsten Mal wiederverwendet.

export const REUSE_EDITOR = {
    firstName: 'Vera',
    lastName: 'Wiederverwenderin',
    email: 'nl.vera.wiederverwenderin@chor.local',
    role: 'Chorleitung',
    group: 'Sopran',
    sub: 'Sopran 2',
};

export const REUSE_RECIPIENT = {
    firstName: 'Nora',
    lastName: 'Leserin',
    email: 'nl.nora.leserin@chor.local',
    group: 'Alt',
    sub: 'Alt 2',
};

export const NEWSLETTER_TO_REUSE = {
    title: `E2E Monatsrundschreiben Original ${RUN}`,
    marker: 'Aufbau, der sich bewährt hat: Begrüßung, Termine, Abschluss.',
};

export const SAVED_TEMPLATE = {
    name: 'E2E-Vorlage aus dem Monatsrundschreiben',
    description: 'Aus einem bestehenden Newsletter gesichert.',
};

export const NEWSLETTER_REUSING_TEMPLATE = {
    title: `E2E Monatsrundschreiben Folgeausgabe ${RUN}`,
};

// --- Empfängerkreis wächst zwischen Speichern und Versand -------------------------------------
// Praxisfall: Der Entwurf liegt ein paar Tage; in der Zwischenzeit tritt jemand dem Projekt bei.
// Beim Versand muss die Person mitkommen, weil die Empfänger frisch aufgelöst werden.

export const LATE_PROJECT = {
    name: 'Newsletter-Testprojekt Nachzügler',
    description: 'Projekt für die späte Zuordnung im Newsletter-E2E-Szenario.',
    ...PROJECT_PERIOD,
};

export const LATE_EDITOR = {
    firstName: 'Doris',
    lastName: 'Vorbereitend',
    email: 'nl.doris.vorbereitend@chor.local',
    role: 'Vorstand',
    group: 'Alt',
    sub: 'Alt 2',
};

export const LATE_EARLY_MEMBER = {
    firstName: 'Frieda',
    lastName: 'Frühdabei',
    email: 'nl.frieda.fruehdabei@chor.local',
    group: 'Sopran',
    sub: 'Sopran 1',
};

export const LATE_JOINER = {
    firstName: 'Naomi',
    lastName: 'Spätdazu',
    email: 'nl.naomi.spaetdazu@chor.local', // naming:ascii - E-Mail bleibt ASCII.
    group: 'Tenor',
    sub: 'Tenor 1',
};

export const NEWSLETTER_LATE_JOINER = {
    title: `E2E Rundschreiben mit später Zuordnung ${RUN}`,
    marker: 'Der Empfängerkreis wächst nach dem Speichern.',
};

// --- Platzhalter werden je Empfänger ersetzt ---------------------------------------------------
// Praxisfall: Ein Rundschreiben spricht jede empfangende Person mit der eigenen Anrede an.
// Eigene Personen und ein eigenes Projekt, damit dieser Fall unabhängig vom Versand-Fall oben
// läuft: Beide Szenarien legen ihre Ausgangslage über eigene Hilfsfunktionen an, und die DB wird
// nur einmal je Testlauf zurückgesetzt (nicht je Testfall) - geteilte Personen/Projektnamen
// würden bei "Erstellen" auf bereits vorhandene Datensätze treffen.
// Der Betreff bleibt hier bewusst ohne Platzhalter (siehe deliverQueuedMails/countQueuedMails:
// beide suchen nach exaktem Betreff, ein personalisierter Betreff hätte je Empfänger einen
// anderen). Da Inhalt und Empfängernamen deterministisch sind, braucht der Titel keine
// Lauf-Kennung - jede zugestellte Mail unter diesem Betreff ist über alle Läufe hinweg gleich.
export const PLACEHOLDER_DISPATCH_EDITOR = {
    firstName: 'Klara',
    lastName: 'Anredend',
    email: 'nl.klara.anredend@chor.local',
    role: 'Vorstand',
    group: 'Sopran',
    sub: 'Sopran 1',
};

export const PLACEHOLDER_DISPATCH_PROJECT = {
    name: 'Newsletter-Testprojekt Platzhalterversand',
    description: 'Projekt für den Platzhalter-Versand im Newsletter-E2E-Szenario.',
    ...PROJECT_PERIOD,
};

export const PLACEHOLDER_DISPATCH_MEMBERS = [
    { firstName: 'Mira', lastName: 'Empfangend', email: 'nl.mira.empfangend@chor.local', group: 'Alt', sub: 'Alt 1' },
    { firstName: 'Timo', lastName: 'Angesprochen', email: 'nl.timo.angesprochen@chor.local', group: 'Bass', sub: 'Bass 1' },
];

export const NEWSLETTER_WITH_PLACEHOLDERS = {
    title: 'Platzhalter-Rundschreiben',
    project: PLACEHOLDER_DISPATCH_PROJECT.name,
    content: 'Persönlicher Gruß folgt: ',
};

// Eigene Personen und ein eigenes Projekt für die Vorschau- und Testmail-Prüfung, damit dieser
// Fall unabhängig vom Versand-Fall oben läuft (eigene Empfängerquelle, eigener Betreff).
export const PLACEHOLDER_PREVIEW_EDITOR = {
    firstName: 'Selma',
    lastName: 'Vorschauerin',
    email: 'nl.selma.vorschauerin@chor.local',
    role: 'Vorstand',
    group: 'Sopran',
    sub: 'Sopran 1',
};

export const PLACEHOLDER_PREVIEW_PROJECT = {
    name: 'Newsletter-Testprojekt Vorschau',
    description: 'Projekt für die Platzhalter-Vorschau im Newsletter-E2E-Szenario.',
    ...PROJECT_PERIOD,
};

export const PLACEHOLDER_PREVIEW_MEMBER = {
    firstName: 'Jonas',
    lastName: 'Leseprobe',
    email: 'nl.jonas.leseprobe@chor.local',
    group: 'Bass',
    sub: 'Bass 2',
};

export const NEWSLETTER_PLACEHOLDER_PREVIEW = {
    title: 'Platzhalter-Vorschau-Entwurf',
    project: PLACEHOLDER_PREVIEW_PROJECT.name,
    content: 'Persönlicher Gruß in der Vorschau: ',
};

// --- Versand nach stillem Neuaufbau der Sitzung und Aufheben einer Sperre --------------------
// Praxisfall aus der Produktion: Wer länger an einem Newsletter schreibt oder die Liste offen
// liegen lässt, verliert die Sitzung; die nächste Abfrage baut sie per "Eingeloggt bleiben"
// still neu auf. Das Versenden der offenen Seite scheiterte danach an "Ungültiger CSRF-Token".

export const RESILIENCE_EDITOR = {
    firstName: 'Paula',
    lastName: 'Ausdauernd',
    email: 'nl.paula.ausdauernd@chor.local',
    role: 'Vorstand',
    group: 'Alt',
    sub: 'Alt 1',
};

export const RESILIENCE_RECIPIENT = {
    firstName: 'Jörg',
    lastName: 'Empfängerlich',
    email: 'nl.joerg.empfaengerlich@chor.local', // naming:ascii
    group: 'Bass',
    sub: 'Bass 1',
};

export const NEWSLETTER_SENT_FROM_EDITOR = {
    title: `E2E Versand nach langer Schreibpause ${RUN}`,
    marker: 'Geschrieben, während die Sitzung im Hintergrund verfiel.',
};

export const NEWSLETTER_SENT_FROM_LIST = {
    title: `E2E Versand aus der liegengelassenen Liste ${RUN}`,
    marker: 'Versendet aus einer Liste, die lange offen lag.',
};

export const NEWSLETTER_FORCE_UNLOCKED = {
    title: `E2E Entwurf mit vergessener Sperre ${RUN}`,
    marker: 'Jemand hat den Editor offen gelassen und ist nicht erreichbar.',
};

export const NEWSLETTER_SAVED_FIRST = {
    title: `E2E Speichern als erste Anfrage ${RUN}`,
    renamedTitle: `E2E Speichern als erste Anfrage, umbenannt ${RUN}`,
    marker: 'Gespeichert, bevor irgendeine Abfrage die Sitzung erneuert hätte.',
};
